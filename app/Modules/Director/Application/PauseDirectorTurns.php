<?php

declare(strict_types=1);

namespace App\Modules\Director\Application;

use App\Modules\Director\Domain\DirectorBroadcaster;
use App\Modules\Director\Domain\TurnStatus;
use App\Modules\Director\Infrastructure\DirectorTurn;
use App\Modules\Director\Infrastructure\InterruptDirectorAgentTurn;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The emergency stop reaches the Director (security review M1): every open turn of every user who
 * may use the Director is ended as `interrupted` (`ai_paused`), its token revoked, its status
 * broadcast and its session interrupted. Turns are read under each user's own scope (RLS on
 * user_id). Safe to run twice: an ended turn is left as it is.
 */
final readonly class PauseDirectorTurns
{
    public const ERROR = ['code' => 'ai_paused', 'message' => 'All AI work was paused by the owner.'];

    public function __construct(private DatabaseScope $scope, private DirectorBroadcaster $broadcaster) {}

    /** @return list<string> ids of the turns ended */
    public function handle(): array
    {
        $ended = [];
        $users = User::query()->whereIn('role_rbac', [Role::Owner->value, Role::Producer->value])->pluck('id');
        foreach ($users as $userId) {
            $userId = (string) $userId;
            $turns = $this->scope->runAsUser($userId, fn (): array => DB::transaction(function (): array {
                $open = DirectorTurn::query()->whereIn('status', TurnStatus::open())->lockForUpdate()->get();
                foreach ($open as $turn) {
                    $turn->update(['status' => TurnStatus::Interrupted->value, 'finished_at' => CarbonImmutable::now(), 'error' => self::ERROR]);
                    StartDirectorTurn::revokeTokens($turn->id);
                }

                return array_values($open->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());
            }));
            foreach ($turns as $turnId) {
                $this->broadcaster->send($userId, DirectorDeltas::status($turnId, TurnStatus::Interrupted->value, self::ERROR));
                InterruptDirectorAgentTurn::dispatch($userId, $turnId);
                $ended[] = $turnId;
            }
        }

        return $ended;
    }
}
