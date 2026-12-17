<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * What a step session reads with `context_read` (docs/API-CONTRACTS.md section B). One per step.
 *
 * @property string $id
 * @property string $step_id
 * @property string $run_id
 * @property string|null $client_id
 * @property int $version
 * @property list<array{kind: string, id: string}> $included_refs
 * @property int $token_estimate
 * @property array<string, mixed> $content
 */
#[Fillable(['step_id', 'run_id', 'client_id', 'version', 'included_refs', 'token_estimate', 'content'])]
final class ContextPack extends Model
{
    use BelongsToClient, HasUuids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['included_refs' => 'array', 'content' => 'array', 'version' => 'integer', 'token_estimate' => 'integer'];
    }
}
