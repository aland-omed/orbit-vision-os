<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Events\Domain\EventType;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Production\Domain\AssignmentRefused;
use App\Modules\Production\Infrastructure\AssignmentMessage;
use App\Modules\Production\Infrastructure\ProductionAssignment;
use App\Modules\Production\Infrastructure\RevisionRequest;
use App\Modules\Workflows\Application\StartWorkflowRun;
use Illuminate\Support\Str;

/**
 * A revision request from production is recorded, routed to the Producer, and opens the bounded
 * `script_revision` run (producer triage, then a writer step capped at 1.00 USD). The request text goes
 * into the run trigger, so models see it as untrusted data. Affected assignments (those whose brief
 * rests on the script) get a note. Call inside a transaction with owner scope (MemoryWrites).
 */
final readonly class RouteRevisionRequest
{
    public function __construct(private StartWorkflowRun $start, private ProductionEvents $events) {}

    /** @throws AssignmentRefused */
    public function handle(User $by, ProductionAssignment $from, string $scriptArtifactId, ?string $sceneRef, string $message, string $key): RevisionRequest
    {
        $script = Artifact::query()->where('client_id', $from->client_id)->find($scriptArtifactId);
        if (! $script instanceof Artifact || $script->kind !== 'script') {
            throw new AssignmentRefused('invalid_input', 'subject_artifact_id must be a script artifact of this client.');
        }
        $client = Client::query()->findOrFail($from->client_id);
        $request = RevisionRequest::query()->create([
            'id' => (string) Str::uuid7(), 'client_id' => $from->client_id, 'from_user_id' => $by->id, 'target_role' => 'producer', 'subject_type' => 'artifact',
            'subject_id' => $script->id, 'scene_ref' => $sceneRef, 'message' => $message, 'status' => 'open', 'idempotency_key' => $key,
        ]);
        $run = $this->start->handle('script_revision', $client, [
            'kind' => 'revision', 'revision_request_id' => $request->id, 'script_artifact_id' => $script->id, 'scene_ref' => $sceneRef,
            'message' => $message, 'from_role' => $by->role_rbac->value, 'assignment_id' => $from->id,
        ], 'revision:'.$request->id, 'user:'.$by->id, $by->id);
        $request->update(['status' => 'routed', 'run_id' => $run->id]);
        $this->events->record(EventType::RevisionRequested, 'user:'.$by->id, 'Script revision requested'.($sceneRef === null ? '' : " ({$sceneRef})"), $from->client_id,
            ['revision_request_id' => $request->id, 'run_id' => $run->id, 'subject_artifact_id' => $script->id, 'scene_ref' => $sceneRef], $run->id, null, null, "revision:{$request->id}");

        foreach (ProductionAssignment::query()->where('client_id', $from->client_id)->whereNotNull('brief_artifact_id')->where('status', '<>', 'cancelled')->get() as $other) {
            $brief = Artifact::query()->find($other->brief_artifact_id);
            if ($brief instanceof Artifact && ($brief->content['script_artifact_id'] ?? null) === $script->id) {
                AssignmentMessage::query()->create([
                    'id' => (string) Str::uuid7(), 'client_id' => $other->client_id, 'assignment_id' => $other->id, 'author_user_id' => null, 'author_role' => 'system',
                    'kind' => 'note', 'body' => 'A change to the script'.($sceneRef === null ? '' : " (scene {$sceneRef})")." was requested; a new script version may follow. Request {$request->id}.", 'grounded_on' => [],
                ]);
            }
        }

        return $request->refresh();
    }
}
