<?php

namespace App\Domain\Reporting;

use App\Domain\Ledger\Ledger;
use App\Domain\Ledger\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class Dashboard
{
    public function __construct(private readonly Ledger $ledger) {}

    public const AGES = ['not_due', '1_30', '31_60', '61_90', '91_plus', 'brought_forward'];

    public function read(int $company, string $from, string $to): array
    {
        $zero = Money::ZERO;
        $totals = array_fill_keys(['ar', 'ap', 'customer_advance', 'supplier_advance', 'cash', 'opening_cash', 'cash_seed', 'received', 'paid', 'refund_in', 'refund_out', 'cash_in', 'cash_out'], $zero);
        $parties = ['ar' => [], 'ap' => []];
        $chart = [];
        $days = CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to));
        $step = $days <= 31 ? 'day' : ($days <= 730 ? 'month' : 'year');
        $format = match ($step) {
            'day' => 'Y-m-d', 'month' => 'Y-m', default => 'Y'
        };
        $cursor = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);
        while ($cursor <= $end) {
            $chart[$cursor->format($format)] = ['date' => $cursor->format($format), 'in' => $zero, 'out' => $zero];
            $cursor = match ($step) {
                'day' => $cursor->addDay(), 'month' => $cursor->startOfMonth()->addMonth(), default => $cursor->startOfYear()->addYear()
            };
        }
        $lines = $this->lines($company)->where('j.business_date', '<=', $to)
            ->whereIn('a.kind', ['ar', 'ap', 'customer_advance', 'supplier_advance', 'cash', 'bank'])
            ->leftJoin('journal_entries as original', function ($join): void {
                $join->on('original.id', '=', 'j.reverses_id')->on('original.company_id', '=', 'j.company_id');
            })->select('j.business_date', 'j.operation', 'original.operation as original_operation', 'a.kind', 'l.side', 'l.amount', 'l.party_id');
        foreach ($lines->cursor() as $row) {
            $amount = bcadd((string) $row->amount, '0', 2);
            $cash = in_array($row->kind, ['cash', 'bank'], true);
            $kind = $cash ? 'cash' : $row->kind;
            $positive = in_array($kind, ['ap', 'customer_advance'], true) ? 'credit' : 'debit';
            $delta = $row->side === $positive ? $amount : bcsub('0', $amount, 2);
            $totals[$kind] = bcadd($totals[$kind], $delta, 2);
            if (isset($parties[$kind])) {
                $parties[$kind][$row->party_id] = bcadd($parties[$kind][$row->party_id] ?? $zero, $delta, 2);
            }
            if (! $cash) {
                continue;
            }
            if ($row->business_date < $from) {
                $totals['opening_cash'] = bcadd($totals['opening_cash'], $delta, 2);

                continue;
            }
            $operation = $row->original_operation ?? $row->operation;
            if ($operation === 'opening_cash') {
                $totals['cash_seed'] = bcadd($totals['cash_seed'], $delta, 2);

                continue;
            }
            $incoming = $row->side === 'debit';
            $reversal = $row->operation === 'reverse';
            $flow = $incoming ? 'cash_in' : 'cash_out';
            $totals[$flow] = bcadd($totals[$flow], $amount, 2);
            $key = substr($row->business_date, 0, strlen($end->format($format)));
            $side = $incoming ? 'in' : 'out';
            $chart[$key][$side] = bcadd($chart[$key][$side], $amount, 2);
            // KPI is net original receipt/payment type on effective event dates.
            // Refunds have their own net indicators; reversal subtracts the original type.
            $originalIn = $reversal ? ! $incoming : $incoming;
            $field = match ($operation) {
                'payment' => $originalIn ? 'received' : 'paid',
                'refund' => $originalIn ? 'refund_in' : 'refund_out',
                default => null,
            };
            if ($field !== null) {
                $totals[$field] = $reversal ? bcsub($totals[$field], $amount, 2) : bcadd($totals[$field], $amount, 2);
            }
        }

        $ages = array_fill_keys(['ar', 'ap'], array_fill_keys(self::AGES, $zero));
        // Bulk effective obligations and settlement rollup. Same predicate as Ledger::due;
        // use BCMath, never database floating point aggregation (including SQLite smoke tests).
        $principal = $this->ledger->effectiveQuery($company, DB::table('obligations')->where('company_id', $company)->where('status', 'posted'), $to);
        $settlements = [];
        foreach (['payment_allocations', 'credit_notes'] as $table) {
            foreach ($this->ledger->effectiveQuery($company, DB::table($table)->where('company_id', $company), $to)->select('obligation_id', 'amount')->cursor() as $row) {
                $settlements[$row->obligation_id] = bcadd($settlements[$row->obligation_id] ?? $zero, (string) $row->amount, 2);
            }
        }
        foreach ($principal->select('id', 'kind', 'direction', 'due_date', 'amount')->cursor() as $row) {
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
            $ages[$row->direction][$age] = bcadd($ages[$row->direction][$age], $due, 2);
        }
        $top = [];
        $difference = [];
        foreach (['ar', 'ap'] as $direction) {
            $aged = array_reduce($ages[$direction], fn ($sum, $value) => bcadd($sum, $value, 2), $zero);
            $difference[$direction] = bcsub($totals[$direction], $aged, 2);
            $balances = array_filter($parties[$direction], fn ($v) => bccomp($v, '0', 2) > 0);
            // Stable tie order by party ID.
            ksort($balances);
            uasort($balances, fn ($a, $b) => bccomp($b, $a, 2));
            $balances = array_slice($balances, 0, 5, true);
            $names = DB::table('parties')->where('company_id', $company)->whereIn('id', array_keys($balances))->pluck('name', 'id');
            $top[$direction] = [];
            foreach ($balances as $id => $balance) {
                $top[$direction][] = ['id' => $id, 'name' => $names[$id], 'balance' => $balance];
            }
        }
        $recent = DB::table('journal_entries')->where('company_id', $company)->whereBetween('business_date', [$from, $to])
            ->orderByDesc('business_date')->orderByDesc('sequence')->limit(10)->get(['id', 'number', 'business_date', 'operation', 'reason']);
        $amounts = [];
        foreach (DB::table('journal_entry_lines')->where('company_id', $company)->whereIn('journal_entry_id', $recent->pluck('id'))->where('side', 'debit')->cursor() as $line) {
            $amounts[$line->journal_entry_id] = bcadd($amounts[$line->journal_entry_id] ?? $zero, (string) $line->amount, 2);
        }

        return ['from' => $from, 'as_of' => $to, 'totals' => $totals, 'aging' => $ages, 'aging_difference' => $difference,
            'chart' => array_values($chart), 'chart_unit' => $step, 'top' => $top,
            'recent' => $recent->map(fn ($row) => (array) $row + ['amount' => $amounts[$row->id] ?? $zero])->all()];
    }

    private function lines(int $company): Builder
    {
        return DB::table('journal_entry_lines as l')->join('journal_entries as j', function ($join): void {
            $join->on('j.id', '=', 'l.journal_entry_id')->on('j.company_id', '=', 'l.company_id');
        })->join('accounts as a', function ($join): void {
            $join->on('a.id', '=', 'l.account_id')->on('a.company_id', '=', 'l.company_id');
        })->where('l.company_id', $company);
    }
}
