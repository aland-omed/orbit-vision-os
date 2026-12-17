<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use Illuminate\Support\Str;
use JsonException;

/**
 * One entry of the Director stream `orbit:director:{user_id}` (docs/PROTOCOLS.md section 10),
 * written by the agent service. Parsing checks the shape only; the consumer decides what to trust.
 */
final readonly class DirectorDeltaPayload
{
    private const NAME = 'director_delta';

    public const TYPES = ['text', 'card', 'done', 'error'];

    public const STOP_REASONS = ['end_turn', 'max_turns', 'max_budget', 'interrupted', 'deadline'];

    /**
     * @param  array{num_turns: int, total_cost_usd_estimate: float, model: string|null, stop_reason: string}|null  $result
     * @param  array{code: string, message: string}|null  $error
     */
    public function __construct(
        public string $id,
        public string $turnId,
        public int $seq,
        public string $type,
        public ?string $text = null,
        public ?string $cardId = null,
        public ?array $result = null,
        public ?array $error = null,
        public bool $spendKnown = true,
    ) {}

    /** @throws ContractViolation */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ContractViolation(self::NAME.': not JSON');
        }
        if (! is_array($data) || array_is_list($data)) {
            throw new ContractViolation(self::NAME.': must be an object');
        }

        return self::fromArray($data);
    }

    /**
     * @param  array<mixed>  $d
     *
     * @throws ContractViolation
     */
    public static function fromArray(array $d): self
    {
        $type = $d['type'] ?? null;
        if (! is_string($type) || ! in_array($type, self::TYPES, true)) {
            throw ContractViolation::field(self::NAME, 'type', 'one of '.implode(', ', self::TYPES));
        }
        $allowed = ['id', 'turn_id', 'seq', 'type', ...match ($type) {
            'text' => ['text'], 'card' => ['card_id'], 'done' => ['result', 'spend_known'], 'error' => ['error', 'result'],
        }];
        foreach (array_keys($d) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw ContractViolation::field(self::NAME, (string) $key, 'absent for a '.$type.' delta');
            }
        }
        foreach (['id', 'turn_id'] as $field) {
            if (! is_string($d[$field] ?? null) || ! Str::isUuid($d[$field])) {
                throw ContractViolation::field(self::NAME, $field, 'a UUID');
            }
        }
        $seq = $d['seq'] ?? null;
        if (! is_int($seq) || $seq < 1) {
            throw ContractViolation::field(self::NAME, 'seq', 'a positive integer');
        }

        $text = $cardId = $result = $error = null;
        if ($type === 'text') {
            $text = $d['text'] ?? null;
            if (! is_string($text) || $text === '' || mb_strlen($text) > 4000) {
                throw ContractViolation::field(self::NAME, 'text', 'a string of 1 to 4000 characters');
            }
        }
        if ($type === 'card') {
            $cardId = $d['card_id'] ?? null;
            if (! is_string($cardId) || ! Str::isUuid($cardId)) {
                throw ContractViolation::field(self::NAME, 'card_id', 'a UUID');
            }
        }
        $spendKnown = true;
        if (array_key_exists('spend_known', $d)) {
            if ($type !== 'done' || $d['spend_known'] !== false || array_key_exists('result', $d)) {
                throw ContractViolation::field(self::NAME, 'spend_known', 'false on a done delta without result');
            }
            $spendKnown = false;
        }
        if (($type === 'done' && $spendKnown) || ($type === 'error' && array_key_exists('result', $d))) {
            $result = self::result($d['result'] ?? null);
        }
        if ($type === 'error') {
            $e = $d['error'] ?? null;
            if (! is_array($e) || array_diff(array_keys($e), ['code', 'message']) !== []
                || ! is_string($e['code'] ?? null) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $e['code']) !== 1
                || ! is_string($e['message'] ?? null) || mb_strlen($e['message']) > 500) {
                throw ContractViolation::field(self::NAME, 'error', 'an object {code: snake_case, message: ≤ 500 chars}');
            }
            $error = ['code' => $e['code'], 'message' => $e['message']];
        }

        return new self(strtolower($d['id']), strtolower($d['turn_id']), $seq, $type, $text, $cardId === null ? null : strtolower($cardId), $result, $error, $spendKnown);
    }

    /**
     * The spend report of a `done` delta, or the optional spend so far on an `error` (security review M3).
     *
     * @return array{num_turns: int, total_cost_usd_estimate: float, model: string|null, stop_reason: string}
     */
    private static function result(mixed $r): array
    {
        if (! is_array($r) || array_diff(array_keys($r), ['num_turns', 'total_cost_usd_estimate', 'model', 'stop_reason']) !== []) {
            throw ContractViolation::field(self::NAME, 'result', 'an object with num_turns, total_cost_usd_estimate, model, stop_reason');
        }
        $cost = $r['total_cost_usd_estimate'] ?? null;
        $turns = $r['num_turns'] ?? null;
        $model = $r['model'] ?? null;
        $stop = $r['stop_reason'] ?? null;
        if (! is_int($turns) || $turns < 0
            || ! (is_int($cost) || is_float($cost)) || $cost < 0 || $cost > 1000
            || ! ($model === null || (is_string($model) && preg_match('/^[a-z0-9.-]{1,64}$/', $model) === 1))
            || ! is_string($stop) || ! in_array($stop, self::STOP_REASONS, true)) {
            throw ContractViolation::field(self::NAME, 'result', 'num_turns ≥ 0, total_cost_usd_estimate 0..1000, model or null, stop_reason from the list');
        }

        return ['num_turns' => $turns, 'total_cost_usd_estimate' => (float) $cost, 'model' => $model, 'stop_reason' => $stop];
    }
}
