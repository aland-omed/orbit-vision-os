<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http;

use App\Modules\Clients\Application\ContractLedger;
use App\Modules\Clients\Domain\PeriodCalendar;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Clients\Infrastructure\ClientContact;
use App\Modules\Clients\Infrastructure\Contract;
use App\Modules\Clients\Infrastructure\ContractDeliverable;
use App\Modules\Clients\Infrastructure\LedgerEntry;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Shared\Domain\Money;
use App\Modules\Shared\Http\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Owner-only contacts, contracts, deliverables and the append-only deliverable ledger (docs/API-CONTRACTS.md,
 * p2.clients). Writes go through MemoryWrites for idempotency; every id is resolved inside the client.
 */
final readonly class ContractController
{
    private const KIND = '/^[a-z][a-z0-9_]{0,39}$/';

    public function __construct(private MemoryWrites $writes, private ContractLedger $ledger) {}

    public function contacts(string $client): JsonResponse
    {
        $this->authorize($client);

        return ApiResponse::ok(['contacts' => ClientContact::query()->where('client_id', $client)->orderByDesc('is_primary')->orderBy('name')->get()->map($this->contact(...))->all()]);
    }

    public function storeContact(Request $request, string $client): JsonResponse
    {
        $this->authorize($client, true);
        $data = $this->contactInput($request, false);

        return $this->write($request, $client, 'contact:create', $data, fn (): array => ['contact' => $this->contact($this->saveContact(null, $client, $request, $data))]);
    }

    public function updateContact(Request $request, string $client, string $contact): JsonResponse
    {
        $this->authorize($client, true);
        $data = $this->contactInput($request, true);

        return $this->write($request, $client, 'contact:update:'.$contact, $data, fn (): array => ['contact' => $this->contact($this->saveContact($contact, $client, $request, $data))]);
    }

    public function contracts(string $client): JsonResponse
    {
        $this->authorize($client);
        $deliverables = ContractDeliverable::query()->where('client_id', $client)->orderBy('kind')->get()->groupBy('contract_id');

        return ApiResponse::ok(['contracts' => Contract::query()->where('client_id', $client)->orderByDesc('starts_on')->get()
            ->map(fn (Contract $c): array => $this->contract($c, $deliverables->get($c->id, collect())->all()))->all()]);
    }

    public function storeContract(Request $request, string $client): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['title', 'starts_on', 'ends_on', 'period_unit', 'value', 'status', 'notes']);
        $data = $request->validate([
            'title' => ['required', 'string', 'min:1', 'max:200'], 'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'], 'period_unit' => ['required', Rule::in(['month'])],
            'status' => ['sometimes', Rule::in(['draft', 'active'])], 'notes' => ['nullable', 'string', 'max:4000'],
            ...$this->moneyRules(),
        ]);
        $money = $this->money($data['value']);

        return $this->write($request, $client, 'contract:create', $data, function () use ($client, $request, $data, $money): array {
            $contract = Contract::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $client, 'title' => $data['title'], 'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'] ?? null, 'period_unit' => 'month', 'value_minor' => $money->minor, 'currency' => $money->currency,
                'status' => $data['status'] ?? 'draft', 'notes' => $data['notes'] ?? null, 'created_by' => $this->actor($request)])->refresh();

            return ['contract' => $this->contract($contract, [])];
        });
    }

    public function updateContract(Request $request, string $client, string $contract): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['title', 'notes', 'status', 'value', 'ends_on', 'starts_on']);
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'min:1', 'max:200'], 'notes' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'status' => ['sometimes', Rule::in(['draft', 'active', 'ended', 'cancelled'])], 'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'starts_on' => ['sometimes', 'date_format:Y-m-d'], 'value' => ['sometimes', 'array:amount,currency'],
            'value.amount' => ['required_with:value', 'string'], 'value.currency' => ['required_with:value', Rule::in(Money::currencies())],
        ]);

        return $this->write($request, $client, 'contract:update:'.$contract, $data, function () use ($client, $contract, $data): array {
            $row = $this->contractRow($client, $contract, true);
            $hasEntries = LedgerEntry::query()->where('contract_id', $row->id)->exists();
            $starts = $data['starts_on'] ?? (string) $row->getRawOriginal('starts_on');
            $ends = array_key_exists('ends_on', $data) ? $data['ends_on'] : $row->getRawOriginal('ends_on');
            if (isset($data['starts_on']) && $data['starts_on'] !== (string) $row->getRawOriginal('starts_on') && $hasEntries) {
                throw new ConflictHttpException('The start date cannot change once ledger entries exist.');
            }
            if ($ends !== null && $ends < $starts) {
                throw ValidationException::withMessages(['ends_on' => 'The end date cannot precede the start.']);
            }
            if ($ends !== null) {
                $latest = DB::table('deliverable_ledger')->where('contract_id', $row->id)->max('period_start');
                if ($latest !== null && (new PeriodCalendar((string) $starts, (string) $ends))->indexFor((string) $latest) === null) {
                    throw new ConflictHttpException('The end date cannot precede the latest ledger period.');
                }
            }
            $fill = array_intersect_key($data, array_flip(['title', 'notes', 'status', 'ends_on', 'starts_on']));
            if (isset($data['value'])) {
                $money = $this->money($data['value']);
                $fill += ['value_minor' => $money->minor, 'currency' => $money->currency];
            }
            $row->fill($fill)->save();

            return ['contract' => $this->contract($row->refresh(), ContractDeliverable::query()->where('contract_id', $row->id)->orderBy('kind')->get()->all())];
        });
    }

    public function storeDeliverable(Request $request, string $client, string $contract): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['kind', 'quantity_per_period']);
        $data = $request->validate(['kind' => ['required', 'string', 'regex:'.self::KIND], 'quantity_per_period' => ['required', 'integer', 'between:1,10000']]);

        return $this->write($request, $client, 'deliverable:create:'.$contract, $data, function () use ($client, $contract, $data): array {
            $row = $this->contractRow($client, $contract, true);
            if (ContractDeliverable::query()->where('contract_id', $row->id)->where('kind', $data['kind'])->exists()) {
                throw ValidationException::withMessages(['kind' => 'This contract already has that deliverable kind.']);
            }
            $d = ContractDeliverable::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $client, 'contract_id' => $row->id, 'kind' => $data['kind'], 'quantity_per_period' => $data['quantity_per_period']]);

            return ['deliverable' => $this->deliverable($d->refresh())];
        });
    }

    public function updateDeliverable(Request $request, string $client, string $contract, string $deliverable): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['quantity_per_period']);
        $data = $request->validate(['quantity_per_period' => ['required', 'integer', 'between:1,10000']]);

        return $this->write($request, $client, 'deliverable:update:'.$deliverable, $data, function () use ($client, $contract, $deliverable, $data): array {
            $row = $this->contractRow($client, $contract, true);
            $d = ContractDeliverable::query()->where('contract_id', $row->id)->lockForUpdate()->findOrFail($deliverable);
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['ledger:'.$row->id]);
            if (LedgerEntry::query()->where('deliverable_id', $d->id)->exists()) {
                throw new ConflictHttpException('This deliverable has ledger entries; record an adjusted entry instead of changing its quantity.');
            }
            $d->update(['quantity_per_period' => $data['quantity_per_period']]);

            return ['deliverable' => $this->deliverable($d->refresh())];
        });
    }

    public function storeEntry(Request $request, string $client, string $contract): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['deliverable_id', 'on', 'entry_type', 'quantity', 'reason']);
        $data = $request->validate([
            'deliverable_id' => ['required', 'uuid'], 'on' => ['required', 'date_format:Y-m-d'],
            'entry_type' => ['required', Rule::in(['planned', 'delivered', 'approved', 'carried_over', 'adjusted'])],
            'quantity' => ['required', 'integer', 'between:-100000,100000', 'not_in:0'], 'reason' => ['required', 'string', 'min:1', 'max:500'],
        ]);
        if ($data['entry_type'] !== 'adjusted' && $data['quantity'] < 0) {
            throw ValidationException::withMessages(['quantity' => 'Only adjustments can be negative.']);
        }
        $data['deliverable_id'] = strtolower($data['deliverable_id']);
        $actor = $this->actor($request);
        $operation = 'ledger:create:'.$contract;
        $key = (string) $request->header('Idempotency-Key');
        // Same identity formula as MemoryWrites, so a key can never be recorded twice even if its replay row were lost.
        $identity = hash('sha256', $actor.':'.$client.':'.$operation.':'.$key);
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return $this->write($request, $client, $operation, $data, function () use ($client, $contract, $data, $actor, $identity, $hash): array {
            $row = $this->contractRow($client, $contract, true);
            $d = ContractDeliverable::query()->where('contract_id', $row->id)->find($data['deliverable_id']);
            if ($d === null) {
                throw ValidationException::withMessages(['deliverable_id' => 'Unknown deliverable for this contract.']);
            }
            $clientRow = Client::query()->findOrFail($client);
            $entry = $this->ledger->record($row, $d, $actor, $data['on'], $data['entry_type'], (int) $data['quantity'], $data['reason'], $identity, $hash, $this->ledger->today((string) $clientRow->timezone));

            return ['entry' => $this->entry($entry)];
        });
    }

    public function entries(Request $request, string $client, string $contract): JsonResponse
    {
        $this->authorize($client);
        $input = $request->validate(['period_start' => ['nullable', 'date_format:Y-m-d']]);
        $row = $this->contractRow($client, $contract);
        $query = LedgerEntry::query()->where('contract_id', $row->id);
        if (isset($input['period_start'])) {
            $query->where('period_start', $input['period_start']);
        }

        return ApiResponse::ok(['entries' => $query->orderByDesc('created_at')->orderByDesc('id')->limit(500)->get()->map($this->entry(...))->all()]);
    }

    public function rollup(string $client, string $contract): JsonResponse
    {
        $this->authorize($client);
        $row = $this->contractRow($client, $contract);
        $today = $this->ledger->today((string) Client::query()->findOrFail($client)->timezone);

        return ApiResponse::ok(['contract_id' => $row->id, 'as_of' => $today, 'periods' => $this->ledger->rollup($row, $today)]);
    }

    private function authorize(string $client, bool $write = false): void
    {
        Gate::authorize('view', Client::query()->findOrFail($client));
        Gate::authorize('control-ai');
        if ($write) {
            Gate::authorize('manage-clients');
        }
    }

    private function contractRow(string $client, string $id, bool $lock = false): Contract
    {
        $query = Contract::query()->where('client_id', $client);

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function moneyRules(): array
    {
        return ['value' => ['required', 'array:amount,currency'], 'value.amount' => ['required', 'string'], 'value.currency' => ['required', Rule::in(Money::currencies())]];
    }

    /** @param array<string, mixed> $value */
    private function money(array $value): Money
    {
        try {
            return Money::fromDecimal((string) $value['amount'], (string) $value['currency']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['value.amount' => $e->getMessage()]);
        }
    }

    /** @return array<string, mixed> */
    private function contactInput(Request $request, bool $patch): array
    {
        $this->known($request, ['name', 'role', 'email', 'phone', 'preferred_language', 'is_primary']);
        $req = $patch ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$req, 'string', 'min:1', 'max:200'], 'role' => ['nullable', 'string', 'max:120'], 'email' => ['nullable', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:40'], 'preferred_language' => ['nullable', Rule::in(['en', 'ckb', 'ar'])], 'is_primary' => ['sometimes', 'boolean'],
        ]);
    }

    /** @param array<string, mixed> $data */
    private function saveContact(?string $id, string $client, Request $request, array $data): ClientContact
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['contact-primary:'.$client]);
        $contact = $id === null ? new ClientContact(['id' => (string) Str::uuid7(), 'client_id' => $client, 'created_by' => $this->actor($request)])
            : ClientContact::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id);
        if (($data['is_primary'] ?? false) === true) {
            ClientContact::query()->where('client_id', $client)->where('is_primary', true)->update(['is_primary' => false]);
        }
        $contact->fill($data)->save();

        return $contact->refresh();
    }

    /** @return array<string, mixed> */
    private function contact(ClientContact $c): array
    {
        return ['id' => $c->id, 'name' => $c->name, 'role' => $c->role, 'email' => $c->email, 'phone' => $c->phone, 'preferred_language' => $c->preferred_language, 'is_primary' => (bool) $c->is_primary, 'updated_at' => $c->updated_at?->toIso8601ZuluString('microsecond')];
    }

    /**
     * @param  array<ContractDeliverable>  $deliverables
     * @return array<string, mixed>
     */
    private function contract(Contract $c, array $deliverables): array
    {
        return ['id' => $c->id, 'title' => $c->title, 'starts_on' => (string) $c->getRawOriginal('starts_on'), 'ends_on' => $c->getRawOriginal('ends_on'), 'period_unit' => $c->period_unit,
            'value' => Money::ofMinor((int) $c->value_minor, (string) $c->currency)->toArray(), 'status' => $c->status, 'notes' => $c->notes,
            'deliverables' => array_values(array_map($this->deliverable(...), $deliverables)), 'updated_at' => $c->updated_at?->toIso8601ZuluString('microsecond')];
    }

    /** @return array<string, mixed> */
    private function deliverable(ContractDeliverable $d): array
    {
        return ['id' => $d->id, 'contract_id' => $d->contract_id, 'kind' => $d->kind, 'quantity_per_period' => (int) $d->quantity_per_period];
    }

    /** @return array<string, mixed> */
    private function entry(LedgerEntry $e): array
    {
        return ['id' => $e->id, 'contract_id' => $e->contract_id, 'deliverable_id' => $e->deliverable_id, 'period_start' => (string) $e->getRawOriginal('period_start'),
            'occurred_on' => (string) $e->getRawOriginal('occurred_on'), 'entry_type' => $e->entry_type, 'quantity' => (int) $e->quantity, 'reason' => $e->reason,
            'created_by' => $e->created_by, 'created_at' => $e->created_at?->toIso8601ZuluString('microsecond')];
    }

    private function actor(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  Closure(): array<string, mixed>  $work
     */
    private function write(Request $request, string $client, string $operation, array $input, Closure $work): JsonResponse
    {
        try {
            $result = $this->writes->run(strtolower($client), $this->actor($request), $operation, (string) $request->header('Idempotency-Key'), $input, $work);
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        }

        return ApiResponse::ok($result['data'], $result['created'] && ! str_contains($operation, ':update') ? 201 : 200);
    }

    /** @param list<string> $fields */
    private function known(Request $request, array $fields): void
    {
        if (array_diff(array_keys($request->all()), $fields) !== []) {
            throw ValidationException::withMessages(['input' => 'Unsupported fields.']);
        }
    }
}
