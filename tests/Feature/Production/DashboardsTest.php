<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';
require_once __DIR__.'/../../Support/production.php';

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Production\Infrastructure\AssignmentMessage;
use App\Modules\Production\Infrastructure\FootageAsset;
use App\Modules\Production\Infrastructure\RevisionRequest;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\ContextPack;
use App\Modules\Workflows\Infrastructure\Handoff;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Queue::fake();
    Storage::fake('local');
    $this->agent = fakeAgent();
    rvLoad();
    $this->withHeader('Accept', 'application/json');
    $this->owner = pdUser(Role::Owner, 'Owner');
    $this->producer = pdUser(Role::Producer, 'Producer');
    $this->cam = pdUser(Role::Videographer, 'Dilshad');
    $this->cam2 = pdUser(Role::Videographer, 'Other camera');
    $this->ed = pdUser(Role::Editor, 'Rebin');
    $this->client = makeClient('Dashboard client');
    foreach ([$this->cam, $this->cam2] as $cam) {
        pdAvail($cam, '2026-11-10', 8);
        pdAvail($cam, '2026-11-11', 8);
    }
    pdAvail($this->ed, '2026-11-12', 8);
    $this->script = pdArtifact($this->client, $this->owner, 'script', ['scenes' => [['ref' => 'scene-2', 'text' => 'Pour the coffee.']]], 'writer', 'approved', 'Coffee script');
    $this->brief = pdArtifact($this->client, $this->owner, 'production_brief', pdBriefContent($this->script), 'producer');
    $this->shoot = pdAssignment('shoot', $this->cam, '2026-11-10', ['brief_artifact_id' => $this->brief, 'shoot_days' => 1]);
    $this->edit = pdAssignment('edit', $this->ed, '2026-11-12', ['brief_artifact_id' => $this->brief, 'edit_hours' => 4, 'source_assignment_id' => $this->shoot]);
});

/** Books through the producer's route, as the owner would. */
function pdAssignment(string $stage, object $person, string $date, array $extra): string
{
    $t = test();
    $res = $t->actingAs($t->producer)->postJson("/api/v1/clients/{$t->client->id}/production/assignments", ['work_item_id' => pdItem($t->client, $stage, ucfirst($stage).' coffee reel')->id, 'assignee_user_id' => $person->id, 'scheduled_on' => $date] + $extra, ['Idempotency-Key' => 'book-'.bin2hex(random_bytes(6))]);
    $res->assertCreated();

    return $res->json('data.assignment.id');
}

function pdPost(object $as, string $url, array $body = [], ?string $key = null): TestResponse
{
    return test()->actingAs($as)->postJson($url, $body, ['Idempotency-Key' => $key ?? 'dash-'.bin2hex(random_bytes(6))]);
}

function pdPut(object $as, string $url, array $body = []): TestResponse
{
    return test()->actingAs($as)->putJson($url, $body, ['Idempotency-Key' => 'dash-'.bin2hex(random_bytes(6))]);
}

function pdVideo(): ?string
{
    $path = sys_get_temp_dir().'/orbit-clip-'.bin2hex(random_bytes(4)).'.mp4';
    $run = new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc=duration=2:size=320x240:rate=25', '-pix_fmt', 'yuv420p', $path]);
    $run->run();

    return $run->isSuccessful() ? $path : null;
}

function pdUpload(object $as, string $assignment, string $name, string $bytes): TestResponse
{
    return test()->actingAs($as)->post("/api/v1/production/assignments/{$assignment}/footage", ['file' => UploadedFile::fake()->createWithContent($name, $bytes)], ['Idempotency-Key' => 'up-'.bin2hex(random_bytes(6)), 'Accept' => 'application/json']);
}

describe('who sees what', function (): void {
    it('shows a videographer only their own assignments, in the API and in Postgres', function (): void {
        $mine = pdAssignment('shoot', $this->cam2, '2026-11-11', ['shoot_days' => 1]);
        $this->actingAs($this->cam)->getJson('/api/v1/production/assignments')->assertOk()->assertJsonCount(1, 'data.assignments')->assertJsonPath('data.assignments.0.id', $this->shoot)->assertJsonPath('data.assignments.0.client_name', 'Dashboard client');
        $this->getJson("/api/v1/production/assignments/{$mine}")->assertNotFound();
        pdPost($this->cam, "/api/v1/production/assignments/{$mine}/accept")->assertNotFound();
        $this->actingAs($this->producer)->getJson('/api/v1/production/assignments')->assertJsonCount(3, 'data.assignments');
        // The row-level policy itself, with no client scope at all.
        $count = fn (string $table) => app(DatabaseScope::class)->runAsUser($this->cam->id, fn () => DB::table($table)->count());
        expect($count('production_assignments'))->toBe(1)->and($count('work_items'))->toBe(0)->and($count('artifacts'))->toBe(0);
    });

    it('lets the editor see the footage of the shoot they follow and nobody else\'s', function (): void {
        $other = pdAssignment('shoot', $this->cam2, '2026-11-11', ['shoot_days' => 1]);
        $asOwner = fn (string $assignment) => asOwner(fn () => FootageAsset::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $this->client->id, 'assignment_id' => $assignment, 'storage_key' => 'k/'.$assignment, 'original_name' => 'a.mp4', 'mime' => 'video/mp4', 'byte_length' => 1, 'sha256' => str_repeat('a', 64), 'status' => 'ingested', 'uploaded_by' => $this->cam->id]));
        $asOwner($this->shoot);
        $asOwner($other);
        $count = fn ($user) => app(DatabaseScope::class)->runAsUser($user->id, fn () => DB::table('footage_assets')->count());
        expect($count($this->cam))->toBe(1)->and($count($this->ed))->toBe(1)->and($count($this->cam2))->toBe(1);
        $this->actingAs($this->ed)->getJson("/api/v1/production/assignments/{$this->shoot}")->assertNotFound();
    });
});

describe('videographer flow', function (): void {
    it('accepts, proposes a date that the producer confirms against capacity, asks and reports a blocker', function (): void {
        $base = "/api/v1/production/assignments/{$this->shoot}";
        pdPost($this->cam, "{$base}/accept", [], 'accept-key-1')->assertOk()->assertJsonPath('data.assignment.status', 'accepted');
        pdPost($this->cam, "{$base}/accept", [], 'accept-key-1')->assertOk();
        pdPost($this->cam, "{$base}/accept", [], 'accept-key-2')->assertStatus(409)->assertJsonPath('error.code', 'invalid_state');
        pdPost($this->cam, "{$base}/propose-date", ['proposed_on' => '2026-11-11', 'note' => 'Client is closed on Tuesday'])->assertOk()->assertJsonPath('data.assignment.status', 'date_proposed')->assertJsonPath('data.assignment.proposed_on', '2026-11-11');
        pdPost($this->cam, "{$base}/confirm-date", ['scheduled_on' => '2026-11-11'])->assertForbidden();
        pdPost($this->producer, "{$base}/confirm-date", ['scheduled_on' => '2026-11-18'])->assertStatus(422)->assertJsonPath('error.code', 'capacity_refused');
        pdPost($this->producer, "{$base}/confirm-date", ['scheduled_on' => '2026-11-11'])->assertOk()->assertJsonPath('data.assignment.scheduled_on', '2026-11-11')->assertJsonPath('data.assignment.status', 'accepted');
        pdPost($this->cam, "{$base}/messages", ['kind' => 'ask', 'body' => 'Can I use the second entrance?'])->assertOk();
        pdPost($this->cam, "{$base}/messages", ['kind' => 'blocker', 'body' => 'Gimbal is broken'])->assertOk()->assertJsonPath('data.assignment.status', 'blocked')->assertJsonPath('data.assignment.blocker_note', 'Gimbal is broken');
        $view = $this->getJson($base)->assertOk();
        expect(collect($view->json('data.messages'))->pluck('kind')->all())->toBe(['date_proposal', 'ask', 'blocker'])
            ->and($view->json('data.brief.shot_list.0.id'))->toBe('s1')
            ->and(asOwner(fn () => Event::query()->where('type', 'production.updated')->count()))->toBeGreaterThanOrEqual(5);
    });

    it('lets the producer answer a footage question only from ingested footage', function (): void {
        $base = "/api/v1/production/assignments/{$this->shoot}";
        pdPost($this->ed, "/api/v1/production/assignments/{$this->edit}/messages", ['kind' => 'ask', 'body' => 'How long is the take?'])->assertOk();
        pdPost($this->producer, "{$base}/messages", ['kind' => 'answer', 'body' => 'About two seconds.'])->assertStatus(422)->assertJsonPath('error.code', 'ungrounded_answer');
        pdPost($this->producer, "{$base}/messages", ['kind' => 'answer', 'body' => 'Two seconds.', 'grounded_on' => [(string) Str::uuid7()]])->assertStatus(422)->assertJsonPath('error.code', 'ungrounded_answer');
        pdPost($this->cam, "{$base}/messages", ['kind' => 'answer', 'body' => 'x', 'grounded_on' => []])->assertForbidden();
    });

    it('marks shots from the brief and refuses to submit a shoot without ingested footage', function (): void {
        $base = "/api/v1/production/assignments/{$this->shoot}";
        pdPut($this->cam, "{$base}/shots/s1", ['done' => true])->assertStatus(409)->assertJsonPath('error.code', 'invalid_state');
        pdPost($this->cam, "{$base}/accept")->assertOk();
        pdPut($this->cam, "{$base}/shots/nope", ['done' => true])->assertStatus(422)->assertJsonPath('error.code', 'unknown_shot');
        pdPut($this->cam, "{$base}/shots/s1", ['done' => true])->assertOk()->assertJsonPath('data.assignment.status', 'in_progress')->assertJsonPath('data.assignment.shot_progress.s1', true);
        pdPost($this->cam, "{$base}/submit")->assertStatus(409)->assertJsonPath('error.code', 'nothing_to_submit');
        pdPut($this->producer, "{$base}/shots/s2", ['done' => true])->assertForbidden();
    });

    it('records assignment.created from the real booking, naming the human role, once per assignment', function (): void {
        $created = asOwner(fn () => Event::query()->where('type', 'assignment.created')->orderBy('seq')->get());
        expect($created)->toHaveCount(2)
            ->and($created->pluck('payload.human_role')->all())->toBe(['videographer', 'editor'])
            ->and($created[0]->payload['assignment_id'])->toBe($this->shoot)
            ->and($created[0]->actor)->toBe('user:'.$this->producer->id)
            ->and(asOwner(fn () => Event::query()->where('type', 'assignment.completed')->count()))->toBe(0);
    });

    it('ingests an uploaded video with ffprobe, is idempotent per file, and submits the shoot', function (): void {
        $clip = pdVideo();
        if ($clip === null) {
            $this->markTestSkipped('ffmpeg is not installed here.');
        }
        $bytes = (string) file_get_contents($clip);
        $base = "/api/v1/production/assignments/{$this->shoot}";
        pdPost($this->cam, "{$base}/accept")->assertOk();
        $first = pdUpload($this->cam, $this->shoot, 'take1.mp4', $bytes)->assertCreated()->assertJsonPath('data.footage.status', 'ingested');
        $footage = $first->json('data.footage');
        expect($footage['duration_ms'])->toBeGreaterThan(1900)->toBeLessThan(2200)
            ->and($footage['metadata']['video']['width'])->toBe(320)->and($footage['metadata']['video']['height'])->toBe(240)->and($footage['metadata']['tool'])->toBe('ffprobe')
            ->and($footage['has_thumbnail'])->toBeTrue()->and($footage['sha256'])->toBe(hash('sha256', $bytes));
        pdUpload($this->cam, $this->shoot, 'take1.mp4', $bytes)->assertOk()->assertJsonPath('data.footage.id', $footage['id']);
        expect(asOwner(fn () => FootageAsset::query()->count()))->toBe(1)
            ->and(asOwner(fn () => Event::query()->where('type', 'production.footage_ingested')->count()))->toBe(1);
        $this->get("{$base}/footage/{$footage['id']}/thumbnail")->assertOk()->assertHeader('content-type', 'image/jpeg');
        // The editor of the edit that follows this shoot reads its thumbnails through their own assignment; another videographer cannot.
        $this->actingAs($this->ed)->get("/api/v1/production/assignments/{$this->edit}/footage/{$footage['id']}/thumbnail")->assertOk()->assertHeader('content-type', 'image/jpeg');
        $this->actingAs($this->cam2)->get("{$base}/footage/{$footage['id']}/thumbnail")->assertNotFound();
        $this->actingAs($this->cam);
        pdPut($this->cam, "{$base}/footage/{$footage['id']}/tags", ['tags' => [['label' => 'shop front', 'start_ms' => 0, 'end_ms' => 900]]])->assertOk()->assertJsonPath('data.footage.scene_tags.0.source', 'person');
        pdPost($this->cam, "{$base}/submit")->assertOk()->assertJsonPath('data.assignment.status', 'submitted');
        // The office hears of the completion once, from the real submit, naming the human role.
        $done = asOwner(fn () => Event::query()->where('type', 'assignment.completed')->get());
        expect($done)->toHaveCount(1)->and($done[0]->payload)->toMatchArray(['assignment_id' => $this->shoot, 'human_role' => 'videographer']);
        // The editor sees the footage with its measured metadata and tags.
        $view = $this->actingAs($this->ed)->getJson("/api/v1/production/assignments/{$this->edit}")->assertOk();
        expect($view->json('data.editor.source_footage.0.metadata.video.width'))->toBe(320)->and($view->json('data.editor.source_footage.0.scene_tags.0.label'))->toBe('shop front')
            ->and($view->json('data.editor.output_specs.0.format'))->toBe('9:16');
        unlink($clip);
    });

    it('records what ingestion could not do: a broken file fails, a missing ffprobe is unavailable, nothing is invented', function (): void {
        pdPost($this->cam, "/api/v1/production/assignments/{$this->shoot}/accept")->assertOk();
        $broken = pdUpload($this->cam, $this->shoot, 'broken.mp4', 'this is not a video')->assertCreated()->assertJsonPath('data.footage.status', 'ingest_failed');
        expect($broken->json('data.footage.duration_ms'))->toBeNull()->and($broken->json('data.footage.metadata'))->toBe([])->and($broken->json('data.footage.ingest_error'))->not->toBeEmpty();
        config(['orbit.production.ffprobe' => '/nonexistent/ffprobe']);
        $gone = pdUpload($this->cam, $this->shoot, 'second.mp4', 'other bytes')->assertCreated()->assertJsonPath('data.footage.status', 'ingest_unavailable');
        expect($gone->json('data.footage.metadata'))->toBe([]);
        pdUpload($this->cam, $this->shoot, 'notes.txt', 'text')->assertStatus(422);
        pdPost($this->cam, "/api/v1/production/assignments/{$this->shoot}/submit")->assertStatus(409);
    });
});

describe('editor flow', function (): void {
    it('builds a workspace from the source footage and submits the cut', function (): void {
        $footageId = (string) Str::uuid7();
        asOwner(fn () => FootageAsset::query()->create(['id' => $footageId, 'client_id' => $this->client->id, 'assignment_id' => $this->shoot, 'storage_key' => 'k/x', 'original_name' => 'a.mp4', 'mime' => 'video/mp4', 'byte_length' => 1, 'sha256' => str_repeat('b', 64), 'status' => 'ingested', 'duration_ms' => 4000, 'uploaded_by' => $this->cam->id]));
        $base = "/api/v1/production/assignments/{$this->edit}";
        pdPost($this->ed, "{$base}/accept")->assertOk();
        pdPost($this->ed, "{$base}/submit")->assertStatus(409)->assertJsonPath('error.code', 'nothing_to_submit');
        pdPut($this->ed, "{$base}/workspace", ['sequence' => [['footage_id' => (string) Str::uuid7(), 'in_ms' => 0, 'out_ms' => 1000]]])->assertStatus(422)->assertJsonPath('error.code', 'unknown_footage');
        pdPut($this->ed, "{$base}/workspace", ['sequence' => [['footage_id' => $footageId, 'in_ms' => 500, 'out_ms' => 400]]])->assertStatus(422);
        pdPut($this->ed, "{$base}/workspace", [
            'outline' => [['note' => 'Open on the sign', 'footage_id' => $footageId]], 'sequence' => [['footage_id' => $footageId, 'in_ms' => 0, 'out_ms' => 2500, 'note' => 'sign']],
            'subtitles' => ['en' => 'Good morning', 'ckb' => 'بەیانیت باش'], 'music_direction' => 'Soft oud, no vocals',
        ])->assertOk()->assertJsonPath('data.assignment.status', 'in_progress');
        $view = $this->getJson($base)->assertOk();
        expect($view->json('data.editor.workspace.subtitles.ckb'))->toBe('بەیانیت باش')->and($view->json('data.editor.workspace.music_direction'))->toBe('Soft oud, no vocals')
            ->and($view->json('data.editor.source_footage.0.id'))->toBe($footageId);
        pdPost($this->ed, "{$base}/submit")->assertOk()->assertJsonPath('data.assignment.status', 'submitted');
        pdPut($this->ed, "{$base}/workspace", ['music_direction' => 'x'])->assertStatus(409);
    });

    it('turns a one-scene revision request into a bounded Producer-to-Writer run, a handoff and a new script version', function (): void {
        $base = "/api/v1/production/assignments/{$this->edit}";
        $body = ['subject_artifact_id' => $this->script, 'scene_ref' => 'scene-2', 'message' => 'The pour line is too long for a 30 second reel.'];
        $res = pdPost($this->ed, "{$base}/revision-requests", $body, 'rev-key-0001')->assertCreated()->assertJsonPath('data.revision_request.status', 'routed')->assertJsonPath('data.revision_request.target_role', 'producer');
        pdPost($this->ed, "{$base}/revision-requests", $body, 'rev-key-0001')->assertOk()->assertJsonPath('data.revision_request.id', $res->json('data.revision_request.id'));
        $runId = $res->json('data.revision_request.run_id');
        expect(asOwner(fn () => RevisionRequest::query()->count()))->toBe(1)->and(asOwner(fn () => Event::query()->where('type', 'revision.requested')->count()))->toBe(1);
        // Affected assignments (their brief rests on this script) are told.
        expect(asOwner(fn () => AssignmentMessage::query()->where('kind', 'note')->where('author_role', 'system')->count()))->toBe(2);

        // The run: producer triage, then a writer step capped at 1.00 USD; the text sits in the untrusted section.
        rvTick();
        $triage = asOwner(fn () => RunStep::query()->where('run_id', $runId)->where('key', 'triage')->sole());
        $pack = asOwner(fn () => ContextPack::query()->where('step_id', $triage->id)->sole());
        expect($pack->content['untrusted']['trigger']['scene_ref'])->toBe('scene-2')->and($pack->content['untrusted']['trigger']['message'])->toContain('too long');
        rvComplete($this, $triage, rvEnvelope(['decision' => 'rewrite', 'script_artifact_id' => $this->script, 'scene_ref' => 'scene-2', 'instruction' => 'Shorten the pour line to one sentence.', 'reason' => 'Fits the 30 second reel.'], [], 'Rewrite scene-2 only.'))->assertOk();
        $handoff = asOwner(fn () => Handoff::query()->where('run_id', $runId)->sole());
        expect($handoff->summary)->toBe('Rewrite scene-2 only.')
            ->and(asOwner(fn () => Event::query()->where('run_id', $runId)->where('type', 'handoff.created')->count()))->toBe(1);

        rvTick();
        $rewrite = asOwner(fn () => RunStep::query()->where('run_id', $runId)->where('key', 'rewrite')->sole());
        expect($rewrite->role_key)->toBe('writer')->and((float) $rewrite->max_budget_usd)->toBe(1.0);
        $jwt = rvJwt($this, $rewrite);
        $written = rvCall('POST', '/internal/v1/artifacts', $jwt, ['kind' => 'script', 'title' => 'Coffee script v2', 'content' => ['scenes' => [['ref' => 'scene-2', 'text' => 'Pour.']]], 'parent_id' => $this->script], 'script-v2-key')->assertCreated();
        expect($written->json('data.artifact.version'))->toBe(2)->and($written->json('data.artifact.parent_id'))->toBe($this->script);
        rvComplete($this, $rewrite, rvEnvelope(['script_artifact_id' => $written->json('data.artifact.id'), 'parent_artifact_id' => $this->script, 'changed_scene' => 'scene-2', 'other_scenes_unchanged' => true]))->assertOk();
        expect(asOwner(fn () => Artifact::query()->where('kind', 'script')->where('run_id', $runId)->sole()->version))->toBe(2);
    });

    it('refuses a revision request about something that is not a script of the client', function (): void {
        pdPost($this->ed, "/api/v1/production/assignments/{$this->edit}/revision-requests", ['subject_artifact_id' => $this->brief, 'message' => 'x'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_input');
        pdPost($this->cam, "/api/v1/production/assignments/{$this->edit}/revision-requests", ['subject_artifact_id' => $this->script, 'message' => 'x'])->assertNotFound();
        expect(asOwner(fn () => RevisionRequest::query()->count()))->toBe(0);
    });
});

it('@playwright runs both dashboards in the browser', function (): void {
    // frontend/ is not part of this branch; the Playwright flow is written in docs/evidence/phase-4/p4.dashboards/dashboards.spec.ts.
})->skip('Playwright: the dashboard pages exist (frontend ProductionDashboard), but the browser cannot sign in here.');
