<?php

declare(strict_types=1);

namespace App\Modules\Director\Domain;

use App\Modules\Approvals\Domain\ApprovalDecision;
use App\Modules\Workflows\Domain\StructuredOutputSchema;
use InvalidArgumentException;

/**
 * The Director card schema (docs/PROTOCOLS.md section 10), JSON Schema 2020-12. Every card Laravel
 * stores on a turn or broadcasts is validated against it first; the agent service's Zod schema
 * mirrors it. No extra keys anywhere, bounded strings and lists.
 */
final class DirectorCardSchema
{
    public const TYPES = ['status', 'run', 'approval', 'sources', 'alerts', 'system'];

    public const SYSTEM_CODES = ['director_not_connected', 'agent_unreachable', 'agent_busy', 'turn_failed', 'interrupted', 'deadline_passed', 'ai_paused', 'agency_budget', 'billing_disabled'];

    /** @param array<string, mixed> $card */
    public static function assertValid(array $card): void
    {
        $errors = self::validate($card);
        if ($errors !== []) {
            throw new InvalidArgumentException('Director card does not match its schema: '.json_encode($errors));
        }
    }

    /**
     * @param  array<string, mixed>  $card
     * @return array<string, list<string>>
     */
    public static function validate(array $card): array
    {
        $type = $card['type'] ?? null;
        if (! is_string($type) || ! in_array($type, self::TYPES, true)) {
            return ['/type' => ['type must be one of '.implode(', ', self::TYPES)]];
        }
        $data = json_decode(json_encode($card, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), false, 512, JSON_THROW_ON_ERROR);

        return StructuredOutputSchema::validate($data, self::schema($type));
    }

    /** @return array<string, mixed> the schema of one card type */
    public static function schema(string $type): array
    {
        $body = match ($type) {
            'status' => [
                'roles' => self::list(self::object([
                    'key' => self::key(),
                    'name' => self::text(200),
                    'department' => self::text(200),
                    'state' => ['enum' => ['idle', 'queued', 'working', 'blocked', 'failed']],
                    'active_steps' => self::count(),
                ]), 20),
                'runs_active' => self::count(),
                'approvals_waiting' => self::count(),
                'ai_paused' => ['type' => 'boolean'],
                'last_seq' => self::count(),
            ],
            'run' => [
                'action' => ['enum' => ['read', 'created', 'stopped']],
                'run' => self::object([
                    'id' => self::uuid(),
                    'client_id' => self::nullable(self::uuid()),
                    'client_name' => self::nullable(self::text(200)),
                    'definition_key' => self::key(),
                    'status' => ['enum' => ['queued', 'running', 'blocked', 'awaiting_approval', 'completed', 'cancelled']],
                    'outcome' => ['enum' => ['approved', 'rejected', null]],
                    'created_at' => self::nullable(self::timestamp()),
                    'steps' => self::list(self::object([
                        'id' => self::uuid(),
                        'key' => self::key(),
                        'role_key' => self::key(),
                        'status' => ['enum' => ['pending', 'queued', 'running', 'blocked', 'completed', 'failed', 'interrupted', 'cancelled']],
                        'attempt' => ['type' => 'integer', 'minimum' => 1],
                        'awaiting_approval_kind' => self::nullable(self::key()),
                    ]), 50),
                ]),
            ],
            'approval' => [
                'approval' => self::object([
                    'id' => self::uuid(),
                    'kind' => self::key(),
                    'status' => ['enum' => ['pending', 'approved', 'rejected', 'revise_requested', 'cancelled']],
                    'run_id' => self::uuid(),
                    'step_id' => self::uuid(),
                    'step_key' => self::key(),
                    'role_key' => self::key(),
                    'client_id' => self::nullable(self::uuid()),
                    'client_name' => self::nullable(self::text(200)),
                    'round' => self::count(),
                    'summary' => self::nullable(self::text(500)),
                    'created_at' => self::nullable(self::timestamp()),
                ]),
                'actions' => ['type' => 'array', 'maxItems' => 3, 'uniqueItems' => true, 'items' => ['enum' => ['approve', 'reject', 'revise']]],
                'reason_codes' => ['type' => 'array', 'maxItems' => 20, 'items' => ['enum' => ApprovalDecision::REASON_CODES]],
                // Concept approvals only (p2.creative_roles): the concepts and what the platform measured; null for other kinds.
                'concepts' => self::nullable(self::object([
                    'artifact_id' => self::uuid(),
                    'version' => ['type' => 'integer', 'minimum' => 1],
                    'items' => self::list(self::object([
                        'id' => self::text(40),
                        'title' => self::text(200),
                        'hook' => self::nullable(self::text(300)),
                        'similarity' => ['type' => ['number', 'null'], 'minimum' => -1, 'maximum' => 1],
                        'flagged' => ['type' => 'boolean'],
                    ]), 5),
                    'originality' => self::object([
                        'status' => ['enum' => ['scored', 'not_available']],
                        'reason' => self::nullable(self::text(300)),
                        'window_days' => self::count(),
                        'compared_against' => self::count(),
                    ]),
                ])),
                // Graphic approvals only (p3.studio_ui): the design preview; null for other kinds.
                'design' => self::nullable(self::object([
                    'artifact_id' => self::uuid(),
                    'kind' => ['enum' => ['graphic', 'carousel']],
                    'version' => ['type' => 'integer', 'minimum' => 1],
                    'title' => self::text(200),
                    'caption' => self::nullable(self::text(500)),
                    'slides' => self::list(self::object([
                        'artifact_id' => self::uuid(),
                        'title' => self::text(200),
                        'version' => ['type' => 'integer', 'minimum' => 1],
                        'template_key' => self::text(100),
                        'locales' => self::list(['enum' => ['ckb', 'ar', 'en']], 3),
                        'qa' => self::object([
                            'status' => ['enum' => ['pass', 'fail', 'not_run']],
                            'failed' => self::list(self::key(), 7),
                        ]),
                        'sizes' => self::list(self::object([
                            'locale' => ['enum' => ['ckb', 'ar', 'en']],
                            'size' => self::text(20),
                            'asset_id' => self::uuid(),
                            'width_px' => ['type' => 'integer', 'minimum' => 1],
                            'height_px' => ['type' => 'integer', 'minimum' => 1],
                        ]), 24),
                    ]), 12),
                ])),
            ],
            'sources' => [
                'refs' => self::list(self::object([
                    'kind' => ['enum' => ['client_profile', 'fact', 'source', 'run', 'step', 'approval', 'event', 'url']],
                    'ref' => self::text(500),
                    'label' => self::text(200),
                    'fetched_at' => self::nullable(self::timestamp()),
                ]), 20),
                'stub' => ['type' => 'boolean'],
                'note' => self::nullable(self::text(500)),
            ],
            'alerts' => [
                'alerts' => self::list(self::object([
                    'kind' => ['const' => 'blocker'],
                    'id' => self::uuid(),
                    'reason_code' => self::key(),
                    'run_id' => self::uuid(),
                    'step_id' => self::uuid(),
                    'role_key' => self::key(),
                    'client_id' => self::nullable(self::uuid()),
                    'summary' => self::text(500),
                    'created_at' => self::nullable(self::timestamp()),
                ]), 50),
                'note' => self::nullable(self::text(500)),
            ],
            'system' => [
                'code' => ['enum' => self::SYSTEM_CODES],
                'message' => self::text(500),
                'test_mode' => ['type' => 'boolean'],
            ],
            default => throw new InvalidArgumentException("Unknown card type {$type}."),
        };

        return ['$schema' => 'https://json-schema.org/draft/2020-12/schema'] + self::object([
            'card_id' => self::uuid(),
            'type' => ['const' => $type],
            'turn_id' => self::uuid(),
            'created_at' => self::timestamp(),
            'source' => self::object(['tool' => self::text(64)]),
        ] + $body);
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @return array<string, mixed>
     */
    private static function object(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    /**
     * @param  array<string, mixed>  $items
     * @return array<string, mixed>
     */
    private static function list(array $items, int $max): array
    {
        return ['type' => 'array', 'maxItems' => $max, 'items' => $items];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function nullable(array $schema): array
    {
        return ['anyOf' => [$schema, ['type' => 'null']]];
    }

    /** @return array<string, mixed> */
    private static function uuid(): array
    {
        return ['type' => 'string', 'pattern' => '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'];
    }

    /** @return array<string, mixed> */
    private static function key(): array
    {
        return ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,63}$'];
    }

    /** @return array<string, mixed> */
    private static function text(int $max): array
    {
        return ['type' => 'string', 'minLength' => 1, 'maxLength' => $max];
    }

    /** @return array<string, mixed> */
    private static function count(): array
    {
        return ['type' => 'integer', 'minimum' => 0];
    }

    /** @return array<string, mixed> */
    private static function timestamp(): array
    {
        return ['type' => 'string', 'minLength' => 20, 'maxLength' => 40, 'pattern' => '^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$'];
    }
}
