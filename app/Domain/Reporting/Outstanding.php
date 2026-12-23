<?php

namespace App\Domain\Reporting;

use App\Domain\Ledger\Ledger;
use App\Domain\Ledger\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class Outstanding
{
    public const AGES = ['not_due', '1_30', '31_60', '61_90', '91_plus', 'brought_forward'];

    public function __construct(private readonly Ledger $ledger) {}

    /** Effective principal and settlement events, shared by dashboard and reports. */
    public function rows(int $company, string $to, ?int $party = null, ?string $direction = null): iterable
    {
        $zero = Money::ZERO;
        $principal = $this->ledger->effectiveQuery($company, DB::table('obligations')->where('company_id', $company)->where('status', 'posted')
            ->when($party !== null, fn ($q) => $q->where('party_id', $party))
            ->when($direction !== null, fn ($q) => $q->where('direction', $direction)), $to);
        $settlements = [];
        foreach (['payment_allocations', 'credit_notes'] as $table) {
            $query = $this->ledger->effectiveQuery($company, DB::table($table)->where('company_id', $company)
                ->whereIn('obligation_id', (clone $principal)->select('id')), $to);
            foreach ($query->select('id', 'obligation_id', 'amount')->lazyById(500) as $row) {
                $settlements[$row->obligation_id] = bcadd($settlements[$row->obligation_id] ?? $zero, (string) $row->amount, 2);
            }
        }
        $names = DB::table('parties')->where('company_id', $company)->pluck('name', 'id');
        $end = CarbonImmutable::parse($to);
        foreach ($principal->select('id', 'party_id', 'kind', 'direction', 'business_date', 'due_date', 'amount', 'reference', 'journal_entry_id')->lazyById(500) as $row) {
            $due = bcsub((string) $row->amount, $settlements[$row->id] ?? $zero, 2);
            $overdue = CarbonImmutable::parse($row->due_date)->diffInDays($end, false);
            $age = match (true) {
                $row->kind === 'opening' => 'brought_forward',
                $overdue <= 0 => 'not_due',
                $overdue <= 30 => '1_30',
                $overdue <= 60 => '31_60',
                $overdue <= 90 => '61_90',
                default => '91_plus',
            };
            yield ['id' => $row->id, 'journal_id' => $row->journal_entry_id, 'party_id' => $row->party_id, 'party' => $names[$row->party_id] ?? 'Unknown party',
                'kind' => $row->kind, 'direction' => $row->direction, 'date' => $row->business_date, 'due_date' => $row->kind === 'opening' ? null : $row->due_date,
                'reference' => $row->reference, 'amount' => bcadd((string) $row->amount, '0', 2), 'settled' => $settlements[$row->id] ?? $zero, 'outstanding' => $due,
                'age' => $age, 'status' => $due === $zero ? 'settled' : ($age === 'brought_forward' ? 'brought_forward' : ($overdue > 0 ? 'overdue' : 'not_due'))];
        }
    }

    /** Independently reconstruct unused advances from effective original vouchers and settlements. */
    public function advances(int $company, string $to): array
    {
        $totals = ['customer_advance' => Money::ZERO, 'supplier_advance' => Money::ZERO];
        $payments = $this->ledger->effectiveQuery($company, DB::table('payments')->where('company_id', $company), $to);
        $sources = [];
        foreach ((clone $payments)->whereNull('refund_of_id')->select('id', 'direction', 'journal_entry_id', 'initial_advance')->lazyById(500) as $row) {
            $sources[$row->id] = ['kind' => $row->direction === 'ar' ? 'customer_advance' : 'supplier_advance', 'journal' => $row->journal_entry_id, 'unused' => bcadd((string) $row->initial_advance, '0', 2)];
        }
        foreach ($this->ledger->effectiveQuery($company, DB::table('payment_allocations')->where('company_id', $company), $to)->select('id', 'payment_id', 'journal_entry_id', 'amount')->lazyById(500) as $row) {
            if (isset($sources[$row->payment_id]) && $sources[$row->payment_id]['journal'] !== $row->journal_entry_id) {
                $sources[$row->payment_id]['unused'] = bcsub($sources[$row->payment_id]['unused'], (string) $row->amount, 2);
            }
        }
        foreach ((clone $payments)->whereNotNull('refund_of_id')->select('id', 'refund_of_id', 'amount')->lazyById(500) as $row) {
            if (isset($sources[$row->refund_of_id])) {
                $sources[$row->refund_of_id]['unused'] = bcsub($sources[$row->refund_of_id]['unused'], (string) $row->amount, 2);
            }
        }
        foreach ($sources as $source) {
            $totals[$source['kind']] = bcadd($totals[$source['kind']], $source['unused'], 2);
        }

        return $totals;
    }
}
