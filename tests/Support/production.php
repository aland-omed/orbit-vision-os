<?php

declare(strict_types=1);

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Production\Infrastructure\Availability;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Shared helpers for the p4.producer, p4.dashboards and p4.client_approvals tests. Required once by each file.
 */

function pdUser(Role $role, string $name): User
{
    return asOwner(fn () => User::factory()->role($role)->create(['name' => $name]));
}

function pdItem(Client $client, string $stage, string $title = 'Item', string $kind = 'reel'): WorkItem
{
    return asOwner(fn () => WorkItem::query()->create(['client_id' => $client->id, 'kind' => $kind, 'stage' => $stage, 'title' => $title, 'status' => 'unscheduled', 'created_by' => 'test']));
}

function pdAvail(User $user, string $date, float $hours): void
{
    asOwner(fn () => Availability::query()->create(['id' => (string) Str::uuid7(), 'user_id' => $user->id, 'date' => $date, 'hours' => $hours]));
}

/** @return array<string, mixed> */
function pdBriefContent(?string $scriptId = null): array
{
    return [
        'script_artifact_id' => $scriptId ?? (string) Str::uuid7(),
        'shot_list' => [['id' => 's1', 'description' => 'Wide of the shop front', 'duration_s' => 4], ['id' => 's2', 'description' => 'Close-up of the pour']],
        'storyboard' => [['frame' => 1, 'description' => 'Open on the sign'], ['frame' => 2, 'description' => 'Pour']],
        'mood_board' => [['note' => 'Warm morning light']],
        'lighting_notes' => 'Window light, no flash', 'camera_notes' => '4K, 25 fps, gimbal', 'location' => 'The shop, Garden Street',
        'props' => ['Cups'], 'schedule' => ['date' => '2026-11-10', 'call_time' => '08:00'],
        'deliverables' => [['kind' => 'reel', 'format' => '9:16', 'duration_s' => 30]], 'upload_target' => 'Orbit dashboard, shoot assignment',
    ];
}

/** An artifact of the client that passed its internal gate (approved), written directly. */
function pdArtifact(Client $client, User $owner, string $kind, array $content, string $role = 'writer', string $status = 'approved', ?string $title = null, ?string $parent = null, int $version = 1, ?string $lineage = null): string
{
    $run = makeRun($client);
    $step = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'work', 'role_key' => $role, 'status' => 'completed']));

    return asOwner(function () use ($client, $owner, $kind, $content, $role, $status, $title, $run, $step, $parent, $version, $lineage): string {
        $approvalId = null;
        if ($status !== 'draft') {
            $approvalId = Approval::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $client->id, 'run_id' => $run->id, 'step_id' => $step->id, 'step_key' => $step->key, 'subject_type' => 'step_output', 'subject_id' => $step->id,
                'kind' => 'script', 'round' => 0, 'status' => 'approved', 'decided_by' => $owner->id, 'decided_at' => now()])->id;
        }
        $id = (string) Str::uuid7();
        $json = json_encode($content, JSON_THROW_ON_ERROR);
        DB::table('artifacts')->insert(['id' => $id, 'client_id' => $client->id, 'run_id' => $run->id, 'step_id' => $step->id, 'role_key' => $role, 'kind' => $kind, 'title' => $title ?? ucfirst($kind),
            'status' => $status, 'content' => $json, 'content_hash' => hash('sha256', $json), 'version' => $version, 'lineage_id' => $lineage ?? (string) Str::uuid7(), 'parent_id' => $parent,
            'approval_id' => $approvalId, 'decided_at' => $status === 'draft' ? null : now(),
            'idempotency_key' => substr(hash('sha256', $id), 0, 64), 'request_hash' => hash('sha256', $id), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    });
}
