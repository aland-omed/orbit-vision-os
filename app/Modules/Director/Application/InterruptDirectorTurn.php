<?php

declare(strict_types=1);

namespace App\Modules\Director\Application;

use App\Modules\Director\Domain\DirectorBroadcaster;
use App\Modules\Director\Domain\TurnRefused;
use App\Modules\Director\Domain\TurnStatus;
use App\Modules\Director\Infrastructure\DirectorTurn;
use App\Modules\Director\Infrastructure\InterruptDirectorAgentTurn;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * `POST /api/v1/director/interrupt`: ends the user's open turn (the named one, else the current
 * one) as `interrupted`, revokes its token, broadcasts the status and, after commit, tells the
 * agent service to abort. Idempotent: an ended turn is left as it is (`changed: false`).
 */
final readonly class InterruptDirectorTurn
{
    public function __construct(private DatabaseScope $scope, private DirectorBroadcaster $broadcaster) {}

    /**
     * @return array{turn_id: string|null, status: string|null, changed: bool}
     *
     * @throws TurnRefused
     */
    public function handle(User $user, ?string $turnId): array
    {
        $result = $this->scope->runAsUser($user->id, fn (): array => DB::transaction(function () use ($user, $turnId): array {
            $query = DirectorTurn::query()->where('user_id', $user->id)->lockForUpdate();
            $turn = $turnId === null
                ? $query->whereIn('status', TurnStatus::open())->latest('created_at')->first()
                : $query->find(strtolower($turnId));
            if ($turn === null) {
                if ($turnId !== null) {
                    throw new TurnRefused('not_found', 404, 'Not found.');
                }

                return ['turn_id' => null, 'status' => null, 'changed' => false];
            }
            if (! $turn->turnStatus()->isOpen()) {
                return ['turn_id' => $turn->id, 'status' => $turn->status, 'changed' => false];
            }
            $turn->update(['status' => TurnStatus::Interrupted->value, 'finished_at' => CarbonImmutable::now(), 'error' => ['code' => 'interrupted', 'message' => 'Interrupted by the user.']]);
            StartDirectorTurn::revokeTokens($turn->id);

            return ['turn_id' => $turn->id, 'status' => $turn->status, 'changed' => true];
        }));

        if ($result['changed']) {
            $this->broadcaster->send($user->id, DirectorDeltas::status($result['turn_id'], TurnStatus::Interrupted->value, ['code' => 'interrupted', 'message' => 'Interrupted by the user.']));
            InterruptDirectorAgentTurn::dispatch($user->id, $result['turn_id']);
        }

        return $result;
    }
}
