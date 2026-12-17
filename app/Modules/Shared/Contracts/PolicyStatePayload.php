<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * Body of `GET /internal/v1/policy/state` (docs/API-CONTRACTS.md section C.1), shared with
 * `services/agent/src/contracts/policyState.ts` through `contracts/fixtures/policy_state.json`.
 * Laravel builds it and checks its own answer with `fromArray` before sending it.
 */
final readonly class PolicyStatePayload
{
    private const NAME = 'policy_state';

    public const MAX_DOMAINS = 500;

    /** A lowercased host name without scheme, port or path. */
    private const HOST = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';

    /** @param list<string> $webDomains */
    public function __construct(public bool $aiPaused, public bool $clientPaused, public array $webDomains) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        foreach (array_keys($data) as $key) {
            if (! in_array($key, ['ai_paused', 'client_paused', 'web_domains'], true)) {
                throw ContractViolation::field(self::NAME, (string) $key, 'absent');
            }
        }
        foreach (['ai_paused', 'client_paused'] as $flag) {
            if (! is_bool($data[$flag] ?? null)) {
                throw ContractViolation::field(self::NAME, $flag, 'a boolean');
            }
        }
        $domains = $data['web_domains'] ?? null;
        if (! is_array($domains) || ! array_is_list($domains) || count($domains) > self::MAX_DOMAINS) {
            throw ContractViolation::field(self::NAME, 'web_domains', 'a list of at most '.self::MAX_DOMAINS.' host names');
        }
        $list = [];
        foreach ($domains as $domain) {
            if (! is_string($domain) || preg_match(self::HOST, $domain) !== 1) {
                throw ContractViolation::field(self::NAME, 'web_domains', 'lowercased host names without scheme');
            }
            $list[] = $domain;
        }

        return new self((bool) $data['ai_paused'], (bool) $data['client_paused'], $list);
    }

    /** @return array{ai_paused: bool, client_paused: bool, web_domains: list<string>} */
    public function toArray(): array
    {
        return ['ai_paused' => $this->aiPaused, 'client_paused' => $this->clientPaused, 'web_domains' => $this->webDomains];
    }
}
