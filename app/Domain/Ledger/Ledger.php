<?php

namespace App\Domain\Ledger;

use App\Domain\Workspace\Access;
use App\Models\Company;
use App\Models\User;
use Closure;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use LogicException;

final class Ledger
{
    private const ACCOUNTS = [
        'ar' => 'Accounts receivable',
        'ap' => 'Accounts payable',
        'revenue' => 'Sales revenue',
        'expense' => 'Purchases and expenses',
        'equity' => 'Opening equity',
        'customer_advance' => 'Customer advances',
        'supplier_advance' => 'Supplier advances',
    ];

    /** @param list<array{description:string,quantity:string,unit_price:string,discount?:string}> $items */
    public function draft(Company $company, User $actor, int $partyId, string $direction, string $kind, string $date, string $due, ?string $amount = null, array $items = [], ?string $description = null, ?string $reference = null): int
    {
        [$total, $lines] = $this->prepareDocument($kind, $direction, $date, $due, $amount, $items);

        return DB::transaction(function () use ($company, $actor, $partyId, $direction, $kind, $date, $due, $total, $lines, $description, $reference): int {
            $c = $this->lockCompany($company, $actor, Access::DRAFT)->id;
            $this->party($c, $partyId, $direction);
            $id = $this->insert('obligations', $c, [
                'party_id' => $partyId, 'direction' => $direction, 'kind' => $kind,
                'business_date' => $date, 'due_date' => $due, 'amount' => $total,
                'description' => $description, 'reference' => $reference, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->writeItems($c, $id, $lines);

            return $id;
        }, 3);
    }

    public function editDraft(Company $company, User $actor, int $id, int $expectedRevision, int $partyId, string $date, string $due, ?string $amount, array $items, ?string $description, ?string $reference): void
    {
        DB::transaction(function () use ($company, $actor, $id, $expectedRevision, $partyId, $date, $due, $amount, $items, $description, $reference): void {
            $c = $this->lockCompany($company, $actor, Access::DRAFT)->id;
            $doc = $this->row('obligations', $c, $id);
            if ($doc->kind === 'opening') {
                throw new LedgerConflict('Opening balances require their own workflow.');
            }
            $this->requireDraft($doc, $expectedRevision);
            $this->party($c, $partyId, $doc->direction);
            [$total, $lines] = $this->prepareDocument($doc->kind, $doc->direction, $date, $due, $amount, $items);
            $this->scoped('obligations', $c)->where('id', $id)->update([
                'party_id' => $partyId, 'business_date' => $date, 'due_date' => $due, 'amount' => $total,
                'description' => $description, 'reference' => $reference, 'revision' => $doc->revision + 1,
                'updated_at' => now(),
            ]);
            $this->scoped('obligation_items', $c)->where('obligation_id', $id)->delete();
            $this->writeItems($c, $id, $lines);
        }, 3);
    }

    private function prepareDocument(string $kind, string $direction, string $date, string $due, ?string $amount, array $items): array
    {
        $this->date($date);
        $this->date($due);
        if ($due < $date || ! in_array($direction, ['ar', 'ap'], true)
            || ! in_array($kind, ['invoice', 'bill', 'manual', 'opening'], true)
            || ($kind === 'invoice' && $direction !== 'ar') || ($kind === 'bill' && $direction !== 'ap')) {
            throw new InvalidArgumentException('Invalid obligation direction, type or dates.');
        }
        $lineDocument = in_array($kind, ['invoice', 'bill'], true);
        if (($lineDocument && ($items === [] || $amount !== null)) || (! $lineDocument && ($items !== [] || $amount === null))) {
            throw new InvalidArgumentException('Use itemized amounts for invoices and bills; use a single amount otherwise.');
        }
        $lines = [];
        $total = Money::ZERO;
        foreach ($items as $item) {
            $line = [
                'description' => $item['description'], 'quantity' => $item['quantity'], 'unit_price' => $item['unit_price'],
                'discount' => $item['discount'] ?? '0',
                'amount' => Money::line($item['quantity'], $item['unit_price'], $item['discount'] ?? '0'),
            ];
            $lines[] = $line;
            $total = bcadd($total, $line['amount'], 2);
        }

        return [Money::positive($amount ?? $total), $lines];
    }

    private function writeItems(int $company, int $id, array $lines): void
    {
        foreach ($lines as $line) {
            $this->insert('obligation_items', $company, ['obligation_id' => $id] + $line);
        }
    }

    private function requireDraft(object $doc, ?int $expectedRevision): void
    {
        if ($doc->status !== 'draft') {
            throw new LedgerConflict('Only drafts can be changed.');
        }
        if ($expectedRevision !== null && (int) $doc->revision !== $expectedRevision) {
            throw new LedgerConflict('This draft changed. Reload it before continuing.');
        }
    }

    public function voidDraft(Company $company, User $actor, int $id, ?int $expectedRevision = null): void
    {
        DB::transaction(function () use ($company, $actor, $id, $expectedRevision): void {
            $c = $this->lockCompany($company, $actor, Access::DRAFT)->id;
            $doc = $this->row('obligations', $c, $id);
            $this->requireDraft($doc, $expectedRevision);
            $this->scoped('obligations', $c)->where('id', $id)->update(['status' => 'void', 'updated_at' => now()]);
        }, 3);
    }

    public function post(Company $company, User $actor, string $key, int $id, ?int $expectedRevision = null): int
    {
        return $this->change($company, $actor, $key, 'post', $expectedRevision === null ? [$id] : [$id, $expectedRevision], function (int $c, int $a, object $settings) use ($id, $expectedRevision): int {
            $doc = $this->row('obligations', $c, $id);
            $this->requireDraft($doc, $expectedRevision);
            $this->party($c, $doc->party_id, $doc->direction);
            if ($doc->kind === 'opening' && $this->scoped('obligations', $c)->where('party_id', $doc->party_id)
                ->where('direction', $doc->direction)->where('kind', 'opening')->where('status', 'posted')->exists()) {
                throw new LedgerConflict('An opening entry already exists for this party and direction.');
            }
            $offset = $doc->kind === 'opening' ? 'equity' : ($doc->direction === 'ar' ? 'revenue' : 'expense');
            $ar = $doc->direction === 'ar';
            $prefix = match ($doc->kind) {
                'invoice' => strtoupper($settings->invoice_prefix),
                'bill' => 'BILL',
                'opening' => 'OPEN',
                default => 'ADJ',
            };
            $entry = $this->journal($c, $a, $doc->business_date, 'post', $prefix, [
                $this->line($this->control($c, $doc->direction), $ar, (string) $doc->amount, $doc->party_id),
                $this->line($this->control($c, $offset), ! $ar, (string) $doc->amount, $doc->party_id),
            ], 'obligation', $id);
            $snapshot = $doc->kind === 'opening' ? [] : $this->issueSnapshot($c, $settings, $doc);
            $this->scoped('obligations', $c)->where('id', $id)->update(['status' => 'posted', 'journal_entry_id' => $entry, 'updated_at' => now()] + $snapshot);

            return $entry;
        });
    }

    /** Freeze the visual identity when issuing, including logo bytes rather than a mutable path. */
    private function issueSnapshot(int $company, object $settings, object $doc): array
    {
        $party = $this->row('parties', $company, $doc->party_id);
        $identity = [
            'issuer' => ['name' => $settings->display_name, 'legal_name' => $settings->legal_name, 'address' => $settings->address, 'phone' => $settings->phone],
            'party' => ['name' => $party->name, 'address' => $party->address, 'email' => $party->email, 'phone' => $party->phone],
            'currency' => $settings->currency,
        ];
        $logo = null;
        if ($settings->logo_path !== null) {
            $bytes = Storage::disk('local')->get($settings->logo_path);
            if (! is_string($bytes) || strlen($bytes) > 2097152) {
                throw new LedgerConflict('The company logo is unavailable. Check company settings before posting.');
            }
            $image = getimagesizefromstring($bytes);
            if (! $image || ! in_array($image['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
                throw new LedgerConflict('The company logo is invalid.');
            }
            $logo = 'data:'.$image['mime'].';base64,'.base64_encode($bytes);
        }

        return ['issued_party_name' => $party->name, 'issued_identity' => json_encode($identity, JSON_THROW_ON_ERROR), 'issued_logo' => $logo];
    }

    public function openingCash(Company $company, User $actor, string $key, int $account, string $date, string $amount): int
    {
        $amount = Money::positive($amount);

        return $this->change($company, $actor, $key, 'opening_cash', [$account, $date, $amount], function (int $c, int $a) use ($account, $date, $amount): int {
            $this->cash($c, $account);
            if ($this->scoped('journal_entries', $c)->where('operation', 'opening_cash')->where('source_id', $account)->exists()) {
                throw new LedgerConflict('This cash account already has an opening posting.');
            }

            return $this->journal($c, $a, $date, 'opening_cash', 'OPC', [
                $this->line($account, true, $amount),
                $this->line($this->control($c, 'equity'), false, $amount),
            ], 'account', $account);
        });
    }

    /**
     * Give each selected obligation its exact allocation. Any cash beyond those
     * allocations becomes an explicit advance on this voucher.
     *
     * @param  array<int,string>  $allocations  keyed by obligation ID
     */
    public function payment(Company $company, User $actor, string $key, int $party, string $direction, int $cash, string $date, string $amount, array $allocations = [], ?string $reference = null, ?string $method = null, ?string $notes = null): int
    {
        $amount = Money::positive($amount);
        $allocations = $this->normalized($allocations);

        $payload = [$party, $direction, $cash, $date, $amount, $allocations, $reference];
        if ($method !== null || $notes !== null) {
            $payload[] = [$method, $notes];
        }

        return $this->change($company, $actor, $key, 'payment', $payload, function (int $c, int $a, object $settings) use ($party, $direction, $cash, $date, $amount, $allocations, $reference, $method, $notes): int {
            $this->party($c, $party, $direction);
            $this->cash($c, $cash);
            $used = $this->checkAllocations($c, $party, $direction, $date, $allocations);
            if (bccomp($used, $amount, 2) > 0) {
                throw new LedgerConflict('Allocations exceed the payment.');
            }
            $unapplied = bcsub($amount, $used, 2);
            $receipt = $direction === 'ar';
            $lines = [$this->line($cash, $receipt, $amount, $party)];
            if ($used !== Money::ZERO) {
                $lines[] = $this->line($this->control($c, $direction), ! $receipt, $used, $party);
            }
            if ($unapplied !== Money::ZERO) {
                $lines[] = $this->line($this->advanceAccount($c, $direction), ! $receipt, $unapplied, $party);
            }
            $entry = $this->journal($c, $a, $date, 'payment', $receipt ? 'RCPT' : 'PAY', $lines);
            $payment = $this->insert('payments', $c, [
                'party_id' => $party, 'direction' => $direction, 'cash_account_id' => $cash,
                'journal_entry_id' => $entry, 'amount' => $amount, 'initial_advance' => $unapplied,
                'reference' => $reference, 'method' => $method, 'notes' => $notes,
            ] + $this->voucherSnapshot($c, $settings, $party, $cash));
            $this->apply($c, $payment, $entry, $allocations);

            return $entry;
        });
    }

    /** @param array<int,string> $allocations keyed by obligation ID */
    public function allocateAdvance(Company $company, User $actor, string $key, int $payment, string $date, array $allocations): int
    {
        $allocations = $this->normalized($allocations);
        if ($allocations === []) {
            throw new InvalidArgumentException('At least one allocation is required.');
        }

        return $this->change($company, $actor, $key, 'allocate', [$payment, $date, $allocations], function (int $c, int $a) use ($payment, $date, $allocations): int {
            $p = $this->row('payments', $c, $payment);
            $this->party($c, $p->party_id, $p->direction);
            $used = $this->checkAllocations($c, $p->party_id, $p->direction, $date, $allocations);
            $this->checkAdvance($c, $p, $date, $used);
            $ar = $p->direction === 'ar';
            $entry = $this->journal($c, $a, $date, 'allocate', 'ALLOC', [
                $this->line($this->advanceAccount($c, $p->direction), $ar, $used, $p->party_id),
                $this->line($this->control($c, $p->direction), ! $ar, $used, $p->party_id),
            ]);
            $this->apply($c, $payment, $entry, $allocations);

            return $entry;
        });
    }

    public function refund(Company $company, User $actor, string $key, int $payment, int $cash, string $date, string $amount, ?string $method = null, ?string $reference = null, ?string $notes = null, ?string $reason = null): int
    {
        $amount = Money::positive($amount);

        $payload = [$payment, $cash, $date, $amount];
        if ($reason !== null) {
            $reason = $this->reason($reason);
        }
        if ($method !== null || $reference !== null || $notes !== null || $reason !== null) {
            $payload[] = [$method, $reference, $notes, $reason];
        }

        return $this->change($company, $actor, $key, 'refund', $payload, function (int $c, int $a, object $settings) use ($payment, $cash, $date, $amount, $method, $reference, $notes, $reason): int {
            $p = $this->row('payments', $c, $payment);
            $this->party($c, $p->party_id, $p->direction);
            $this->checkAdvance($c, $p, $date, $amount);
            $this->cash($c, $cash);
            $ar = $p->direction === 'ar';
            $entry = $this->journal($c, $a, $date, 'refund', 'REF', [
                $this->line($this->advanceAccount($c, $p->direction), $ar, $amount, $p->party_id),
                $this->line($cash, ! $ar, $amount, $p->party_id),
            ], reason: $reason);
            $this->insert('payments', $c, [
                'party_id' => $p->party_id, 'direction' => $p->direction, 'cash_account_id' => $cash,
                'journal_entry_id' => $entry, 'refund_of_id' => $payment, 'amount' => $amount,
                'initial_advance' => Money::ZERO, 'method' => $method, 'reference' => $reference, 'notes' => $notes,
            ] + $this->voucherSnapshot($c, $settings, $p->party_id, $cash));

            return $entry;
        }, Access::REVERSE);
    }

    private function voucherSnapshot(int $company, object $settings, int $party, int $cash): array
    {
        $snapshot = $this->issueSnapshot($company, $settings, (object) ['party_id' => $party]);
        $identity = json_decode($snapshot['issued_identity'], true, flags: JSON_THROW_ON_ERROR);
        $account = $this->row('accounts', $company, $cash);
        $identity['account'] = ['name' => $account->name, 'code' => $account->code, 'kind' => $account->kind];
        $snapshot['issued_identity'] = json_encode($identity, JSON_THROW_ON_ERROR);

        return $snapshot;
    }

    /** Available at the cutoff; optionally reserve later effective uses for a backdated action. */
    public function advanceAvailable(Company $company, User $actor, int $id, string $date, bool $capacity = false): string
    {
        $this->date($date);

        return DB::transaction(function () use ($company, $actor, $id, $date, $capacity): string {
            $c = $this->lockCompany($company, $actor, Access::READ)->id;
            $p = $this->row('payments', $c, $id);
            if ($p->refund_of_id !== null || ! $this->active($c, $p->journal_entry_id, $date)) {
                return Money::ZERO;
            }
            $minimum = $this->unused($c, $p, $date);
            if ($capacity) {
                foreach ($this->boundaries($c, [...$this->paymentEvents($c, $id), $p->journal_entry_id], $date) as $day) {
                    $value = $this->unused($c, $p, $day);
                    if (bccomp($value, $minimum, 2) < 0) {
                        $minimum = $value;
                    }
                }
            }

            return $minimum;
        }, 3);
    }

    public function allocationCapacity(Company $company, User $actor, int $id, string $date): string
    {
        $this->date($date);

        return DB::transaction(function () use ($company, $actor, $id, $date): string {
            $c = $this->lockCompany($company, $actor, Access::READ)->id;
            $doc = $this->row('obligations', $c, $id);
            $minimum = $this->open($c, $doc, $date);
            if ($doc->journal_entry_id !== null) {
                foreach ($this->boundaries($c, [...$this->obligationEvents($c, $id), $doc->journal_entry_id], $date) as $day) {
                    $value = $this->open($c, $doc, $day);
                    if (bccomp($value, $minimum, 2) < 0) {
                        $minimum = $value;
                    }
                }
            }

            return $minimum;
        }, 3);
    }

    public function credit(Company $company, User $actor, string $key, int $id, string $date, string $amount, string $reason): int
    {
        $amount = Money::positive($amount);
        $reason = $this->reason($reason);

        return $this->change($company, $actor, $key, 'credit', [$id, $date, $amount, $reason], function (int $c, int $a) use ($id, $date, $amount, $reason): int {
            $doc = $this->row('obligations', $c, $id);
            $this->checkAllocations($c, $doc->party_id, $doc->direction, $date, [$id => $amount]);
            $ar = $doc->direction === 'ar';
            $offset = $doc->kind === 'opening' ? 'equity' : ($ar ? 'revenue' : 'expense');
            $entry = $this->journal($c, $a, $date, 'credit', 'CR', [
                $this->line($this->control($c, $offset), $ar, $amount, $doc->party_id),
                $this->line($this->control($c, $doc->direction), ! $ar, $amount, $doc->party_id),
            ], reason: $reason);
            $this->insert('credit_notes', $c, ['obligation_id' => $id, 'journal_entry_id' => $entry, 'amount' => $amount]);

            return $entry;
        }, Access::REVERSE);
    }

    public function reverse(Company $company, User $actor, string $key, int $id, string $date, string $reason): int
    {
        $reason = $this->reason($reason);

        return $this->change($company, $actor, $key, 'reverse', [$id, $date, $reason], function (int $c, int $a) use ($id, $date, $reason): int {
            $original = $this->row('journal_entries', $c, $id);
            if ($original->reverses_id !== null || $this->reversed($c, $id)) {
                throw new LedgerConflict('This journal is not eligible for reversal.');
            }
            $this->chronology($c, [$id], $date);
            if ($original->source_type === 'obligation') {
                $events = $this->obligationEvents($c, $original->source_id);
                $this->chronology($c, $events, $date);
                foreach ($events as $event) {
                    if (! $this->reversed($c, $event)) {
                        throw new LedgerConflict('Reverse active allocations and credits first.');
                    }
                }
            }
            $payment = $this->scoped('payments', $c)->where('journal_entry_id', $id)->first();
            if ($payment && $payment->refund_of_id === null) {
                $events = array_values(array_diff($this->paymentEvents($c, $payment->id), [$id]));
                $this->chronology($c, $events, $date);
                foreach ($events as $event) {
                    if (! $this->reversed($c, $event)) {
                        throw new LedgerConflict('Reverse later allocations and refunds first.');
                    }
                }
            }
            $rows = $this->scoped('journal_entry_lines', $c)->where('journal_entry_id', $id)->orderBy('id')->get();
            $lines = $rows->map(fn ($l) => $this->line($l->account_id, $l->side === 'credit', (string) $l->amount, $l->party_id))->all();

            return $this->journal($c, $a, $date, 'reverse', 'REV', $lines, reverses: $id, reason: $reason);
        }, Access::REVERSE);
    }

    /**
     * Debit-positive. Consumers display liabilities and revenue with opposite sign.
     * No cached totals; use a caller-managed consistent snapshot for multi-account reports.
     */
    public function balance(Company $company, User $actor, int $account, string $asOf, ?int $party = null): string
    {
        $this->date($asOf);

        return DB::transaction(function () use ($company, $actor, $account, $asOf, $party): string {
            $c = $this->lockCompany($company, $actor, Access::READ)->id;
            $this->row('accounts', $c, $account);
            if ($party !== null) {
                $this->row('parties', $c, $party);
            }
            $sum = Money::ZERO;
            $rows = $this->scoped('journal_entry_lines', $c)
                ->where('account_id', $account)
                ->when($party !== null, fn (Builder $q) => $q->where('party_id', $party))
                ->whereIn('journal_entry_id', $this->scoped('journal_entries', $c)->select('id')->where('business_date', '<=', $asOf))
                ->orderBy('id')->cursor();
            foreach ($rows as $row) {
                $sum = $row->side === 'debit' ? bcadd($sum, (string) $row->amount, 2) : bcsub($sum, (string) $row->amount, 2);
            }

            return $sum;
        }, 3);
    }

    public function due(Company $company, User $actor, int $id, string $asOf): string
    {
        $this->date($asOf);

        return DB::transaction(function () use ($company, $actor, $id, $asOf): string {
            $c = $this->lockCompany($company, $actor, Access::READ)->id;

            return $this->open($c, $this->row('obligations', $c, $id), $asOf);
        }, 3);
    }

    private function change(Company $company, User $actor, string $key, string $operation, array $payload, Closure $operationBody, string $permission = Access::POST): int
    {
        if (! preg_match('/\A[a-z0-9_-]{1,96}\z/', $key)) {
            throw new InvalidArgumentException('Provide a lowercase idempotency key.');
        }
        $hash = hash('sha256', json_encode([$operation, $payload], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($company, $actor, $key, $operation, $hash, $operationBody, $permission): int {
            $settings = $this->lockCompany($company, $actor, $permission);
            $c = $settings->id;
            $a = $actor->getKey();
            $keys = $this->scoped('ledger_idempotency', $c)->where('actor_id', $a)->where('request_key', $key);
            $existing = $keys->first();
            if ($existing) {
                if ($existing->request_hash !== $hash) {
                    throw new LedgerConflict('This idempotency key already has different input.');
                }

                return $existing->result_id;
            }
            $entry = $operationBody($c, $a, $settings);
            DB::table('ledger_idempotency')->insert([
                'company_id' => $c, 'actor_id' => $a, 'request_key' => $key, 'request_hash' => $hash,
                'operation' => $operation, 'result_id' => $entry,
            ]);
            DB::table('audit_logs')->insert([
                'company_id' => $c, 'actor_id' => $a, 'event' => "ledger.{$operation}",
                'metadata' => json_encode(['journal_entry_id' => $entry], JSON_THROW_ON_ERROR),
            ]);

            return $entry;
        }, 3);
    }

    /** Acquire the shared ledger lock inside a transaction before any consistent reads. */
    public function lockCompany(Company $company, User $actor, string $permission): object
    {
        // The company is the first lock in every ledger transaction. Serialize
        // posting, allocation, reversal and numbering within one company.
        $row = DB::table('companies')->where('id', $company->getKey())->lockForUpdate()->first();
        if (! $row || $row->currency !== 'PKR' || ! DB::table('company_user')->where('company_id', $row->id)->where('user_id', $actor->getKey())->exists()) {
            throw new AuthorizationException;
        }
        $allowed = Access::inCompany($company, function () use ($actor, $permission): bool {
            Access::clearRoleRelations($actor);
            try {
                return $actor->hasPermissionTo($permission);
            } finally {
                Access::clearRoleRelations($actor);
            }
        });
        if (! $allowed) {
            throw new AuthorizationException;
        }

        return $row;
    }

    private function journal(int $c, int $actor, string $date, string $op, string $prefix, array $lines, ?string $source = null, ?int $sourceId = null, ?int $reverses = null, ?string $reason = null): int
    {
        $this->date($date);
        $dr = $cr = Money::ZERO;
        foreach ($lines as $line) {
            if ($line['side'] === 'debit') {
                $dr = bcadd($dr, Money::positive($line['amount']), 2);
            } else {
                $cr = bcadd($cr, Money::positive($line['amount']), 2);
            }
        }
        if ($dr === Money::ZERO || $dr !== $cr) {
            throw new LogicException('A journal must have equal nonzero debits and credits.');
        }
        $seq = $this->scoped('ledger_sequences', $c)->where('stream', 'journal');
        $n = (int) $seq->value('value') + 1;
        DB::table('ledger_sequences')->updateOrInsert(['company_id' => $c, 'stream' => 'journal'], ['value' => $n]);
        $id = $this->insert('journal_entries', $c, [
            'business_date' => $date, 'actor_id' => $actor, 'sequence' => $n,
            'number' => $prefix.'-'.str_pad((string) $n, 8, '0', STR_PAD_LEFT),
            'operation' => $op, 'source_type' => $source, 'source_id' => $sourceId,
            'reverses_id' => $reverses, 'reason' => $reason,
        ]);
        foreach ($lines as $line) {
            $this->insert('journal_entry_lines', $c, ['journal_entry_id' => $id] + $line);
        }

        return $id;
    }

    private function line(int $account, bool $debit, string $amount, ?int $party = null): array
    {
        return ['account_id' => $account, 'party_id' => $party, 'side' => $debit ? 'debit' : 'credit', 'amount' => $amount];
    }

    private function normalized(array $allocations): array
    {
        ksort($allocations, SORT_NUMERIC);
        foreach ($allocations as $id => &$amount) {
            if (! is_int($id) || $id <= 0 || ! is_string($amount)) {
                throw new InvalidArgumentException('Use obligation IDs and decimal strings.');
            }
            $amount = Money::positive($amount);
        }

        return $allocations;
    }

    private function checkAllocations(int $c, int $party, string $direction, string $date, array $allocations): string
    {
        $this->date($date);
        $sum = Money::ZERO;
        foreach ($allocations as $id => $amount) {
            $doc = $this->row('obligations', $c, $id);
            if ($doc->party_id !== $party || $doc->direction !== $direction || $doc->status !== 'posted'
                || ! $this->active($c, $doc->journal_entry_id, $date)) {
                throw new LedgerConflict('The obligation is not eligible for this settlement.');
            }
            // Check the minimum open amount at every later event boundary too:
            // a backdated application may not invalidate an existing posting.
            $dates = $this->boundaries($c, [...$this->obligationEvents($c, $id), $doc->journal_entry_id], $date);
            foreach ($dates as $day) {
                if (bccomp($this->open($c, $doc, $day), $amount, 2) < 0) {
                    throw new LedgerConflict('This application exceeds the outstanding obligation.');
                }
            }
            $sum = bcadd($sum, $amount, 2);
        }

        return $sum;
    }

    private function checkAdvance(int $c, object $p, string $date, string $amount): void
    {
        $this->date($date);
        if ($p->refund_of_id !== null || ! $this->active($c, $p->journal_entry_id, $date)) {
            throw new LedgerConflict('This payment is not an eligible advance source.');
        }
        foreach ($this->boundaries($c, [...$this->paymentEvents($c, $p->id), $p->journal_entry_id], $date) as $day) {
            if (bccomp($this->unused($c, $p, $day), $amount, 2) < 0) {
                throw new LedgerConflict('This application exceeds the available advance.');
            }
        }
    }

    private function apply(int $c, int $payment, int $entry, array $allocations): void
    {
        foreach ($allocations as $id => $amount) {
            $this->insert('payment_allocations', $c, [
                'payment_id' => $payment, 'obligation_id' => $id,
                'journal_entry_id' => $entry, 'amount' => $amount,
            ]);
        }
    }

    private function open(int $c, object $doc, string $asOf): string
    {
        if ($doc->status !== 'posted' || ! $this->active($c, $doc->journal_entry_id, $asOf)) {
            return Money::ZERO;
        }
        $sum = bcadd((string) $doc->amount, '0', 2);
        foreach (['payment_allocations', 'credit_notes'] as $table) {
            foreach ($this->effective($c, $this->scoped($table, $c)->where('obligation_id', $doc->id), $asOf) as $row) {
                $sum = bcsub($sum, (string) $row->amount, 2);
            }
        }

        return $sum;
    }

    private function unused(int $c, object $payment, string $asOf): string
    {
        if (! $this->active($c, $payment->journal_entry_id, $asOf)) {
            return Money::ZERO;
        }
        $sum = bcadd((string) $payment->initial_advance, '0', 2);
        $allocated = $this->scoped('payment_allocations', $c)->where('payment_id', $payment->id)
            ->where('journal_entry_id', '<>', $payment->journal_entry_id);
        $refunds = $this->scoped('payments', $c)->where('refund_of_id', $payment->id);
        foreach ([$allocated, $refunds] as $query) {
            foreach ($this->effective($c, $query, $asOf) as $row) {
                $sum = bcsub($sum, (string) $row->amount, 2);
            }
        }

        return $sum;
    }

    private function effective(int $c, Builder $rows, string $asOf): iterable
    {
        return $this->effectiveQuery($c, $rows, $asOf)->get();
    }

    /** Apply the same effective posting predicate to bulk authorized reporting reads. */
    public function effectiveQuery(int $c, Builder $rows, string $asOf): Builder
    {
        $posted = $this->scoped('journal_entries', $c)->where('business_date', '<=', $asOf);
        $revs = (clone $posted)->whereNotNull('reverses_id')->select('reverses_id');

        return $rows->whereIn('journal_entry_id', $posted->select('id'))
            ->whereNotIn('journal_entry_id', $revs);
    }

    private function active(int $c, int $id, string $asOf): bool
    {
        return $this->scoped('journal_entries', $c)->where('id', $id)->where('business_date', '<=', $asOf)->exists()
            && ! $this->scoped('journal_entries', $c)->where('reverses_id', $id)->where('business_date', '<=', $asOf)->exists();
    }

    private function reversed(int $c, int $id): bool
    {
        return $this->scoped('journal_entries', $c)->where('reverses_id', $id)->exists();
    }

    private function obligationEvents(int $c, int $id): array
    {
        return $this->scoped('payment_allocations', $c)->where('obligation_id', $id)->pluck('journal_entry_id')
            ->merge($this->scoped('credit_notes', $c)->where('obligation_id', $id)->pluck('journal_entry_id'))->unique()->values()->all();
    }

    private function paymentEvents(int $c, int $id): array
    {
        return $this->scoped('payment_allocations', $c)->where('payment_id', $id)->pluck('journal_entry_id')
            ->merge($this->scoped('payments', $c)->where('refund_of_id', $id)->pluck('journal_entry_id'))->unique()->values()->all();
    }

    private function boundaries(int $c, array $events, string $start): array
    {
        $changed = $this->scoped('journal_entries', $c)
            ->where(fn (Builder $q) => $q->whereIn('id', $events)->orWhereIn('reverses_id', $events))
            ->where('business_date', '>=', $start)->distinct()->pluck('business_date');

        return $changed->prepend($start)->unique()->values()->all();
    }

    private function chronology(int $c, array $events, string $date): void
    {
        $this->date($date);
        if (count($this->boundaries($c, $events, $date)) > 1) {
            throw new LedgerConflict('A correction cannot predate its journal or dependent corrections.');
        }
    }

    private function control(int $c, string $kind): int
    {
        $code = 'system_'.$kind;
        $existing = $this->scoped('accounts', $c)->where('code', $code)->first();
        if ($existing) {
            if ($existing->kind !== $kind || $existing->archived_at !== null) {
                throw new LogicException('Reserved control account is invalid.');
            }

            return $existing->id;
        }

        return $this->insert('accounts', $c, [
            'code' => $code, 'name' => self::ACCOUNTS[$kind], 'kind' => $kind, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function advanceAccount(int $c, string $direction): int
    {
        return $this->control($c, $direction === 'ar' ? 'customer_advance' : 'supplier_advance');
    }

    private function party(int $c, int $p, string $direction): void
    {
        $party = $this->row('parties', $c, $p);
        if ($party->archived_at !== null || ! match ($direction) {
            'ar' => (bool) $party->customer,
            'ap' => (bool) $party->supplier,
            default => false,
        }) {
            throw new LedgerConflict('This party is not active in the selected direction.');
        }
    }

    private function cash(int $c, int $account): void
    {
        $row = $this->row('accounts', $c, $account);
        if (! in_array($row->kind, ['cash', 'bank'], true) || $row->archived_at !== null) {
            throw new LedgerConflict('Select an active cash or bank account.');
        }
    }

    private function date(string $date): void
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! $parsed || $parsed->format('Y-m-d') !== $date || $date < '1000-01-01') {
            throw new InvalidArgumentException('Use a valid ISO business date.');
        }
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Provide a correction reason of 1–500 characters.');
        }

        return $reason;
    }

    private function row(string $table, int $c, int $id): object
    {
        return $this->scoped($table, $c)->where('id', $id)->first()
            ?? throw new LedgerConflict('The record is not available in this company.');
    }

    private function scoped(string $table, int $c): Builder
    {
        return DB::table($table)->where('company_id', $c);
    }

    private function insert(string $table, int $c, array $values): int
    {
        return DB::table($table)->insertGetId(['company_id' => $c] + $values);
    }
}
