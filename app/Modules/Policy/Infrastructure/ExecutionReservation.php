<?php

declare(strict_types=1);

namespace App\Modules\Policy\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Accounting metadata only; never holds prompts, credentials or client facts. */
final class ExecutionReservation extends Model
{
    use BelongsToClient, HasUuids;

    public $timestamps = false;

    protected $guarded = [];
}
