<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Infrastructure;

use App\Modules\Approvals\Application\DecideApproval;
use App\Modules\Approvals\Domain\ApprovalRefused;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ApproveInternalDraft implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $uniqueFor = 180;

    public int $timeout = 45;

    public function __construct(public readonly string $approvalId) {}

    public function uniqueId(): string
    {
        return $this->approvalId;
    }

    public function handle(DecideApproval $decide): void
    {
        try {
            $decide->approveAsDirector($this->approvalId);
        } catch (ApprovalRefused) {
            // A person's decision remains pending; never auto-reject or fake a passing review.
        }
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Director approval deferred', ['approval_id' => $this->approvalId, 'error_class' => $e::class]);
    }
}
