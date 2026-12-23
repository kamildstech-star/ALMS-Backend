<?php

namespace App\Domain\Reporting;

use App\Domain\Directory\Statements;
use App\Domain\Ledger\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ReportRead
{
    public const TYPES = ['receivables', 'receivables-detail', 'payables', 'payables-detail', 'aging', 'payments', 'cash-flow', 'party-statement', 'cash-ledger', 'journal', 'audit', 'reconciliation'];

    public const AS_OF = ['receivables', 'receivables-detail', 'payables', 'payables-detail', 'aging', 'reconciliation'];

    public const AGE_LABELS = ['not_due' => 'Not due', '1_30' => '1–30 days', '31_60' => '31–60 days', '61_90' => '61–90 days', '91_plus' => '91+ days', 'brought_forward' => 'Brought forward (unknown age)'];

    public function __construct(private readonly Outstanding $outstanding, private readonly Statements $statements) {}

    public function read(object $company, string $report, array $f): array
    {
        $id = $company->id;
        $from = $f['from'] ?? null;
        $to = $f['to'];
        $party = $f['party_id'] ?? null;
        $account = $f['account_id'] ?? null;
        $status = $f['status'] ?? 'all';
        $base = ['report' => $report, 'title' => ucwords(str_replace('-', ' ', $report)), 'company' => $company->display_name, 'currency' => $company->currency, 'timezone' => $company->timezone,
            'generated' => now()->utc()->format('Y-m-d H:i:s').' UTC', 'filters' => $f, 'summary' => []];
        if (in_array($report, ['receivables', 'receivables-detail', 'payables', 'payables-detail', 'aging'], true)) {
            $direction = $report === 'aging' ? null : (str_starts_with($report, 'receivables') ? 'ar' : 'ap');
            $rows = $this->filterOutstanding($id, $to, $party, $direction, $status);
            if ($report === 'aging') {
                return $base + ['columns' => ['party' => 'Party', 'direction' => 'Direction'] + self::AGE_LABELS + ['outstanding' => 'Outstanding'],
                    'sum' => [...Outstanding::AGES, 'outstanding'], 'rows' => $this->summarize($rows, true), 'note' => 'Effective outstanding at the cutoff. Advances excluded; historical opening age is unknown. AR and AP totals remain separate.'];
            }
            if (str_ends_with($report, '-detail')) {
                return $base + ['columns' => ['party' => 'Party', 'date' => 'Business date', 'due_date' => 'Due date', 'kind' => 'Type', 'reference' => 'Reference', 'status' => 'Status', 'amount' => 'Original', 'settled' => 'Applied / credited', 'outstanding' => 'Outstanding'],
                    'sum' => ['amount', 'settled', 'outstanding'], 'rows' => $rows, 'note' => 'Effective posted obligations at cutoff; drafts and effective reversals excluded.'];
            }

            return $base + ['columns' => ['party' => 'Party', 'direction' => 'Direction', 'amount' => 'Original', 'settled' => 'Applied / credited', 'outstanding' => 'Outstanding'],
                'sum' => ['amount', 'settled', 'outstanding'], 'rows' => $this->summarize($rows), 'note' => 'Effective posted obligations at cutoff; totals respect the selected status.'];
        }
        if ($report === 'party-statement' || $report === 'cash-ledger') {
            $entity = $report === 'party-statement' ? 'parties' : 'accounts';
            $record = $party ?? $account;
            $bucket = $status === 'all' ? null : $status;
            $window = $this->statements->window($id, $entity, $record, $from, $to, $bucket, 0, 0);
            $summary = [];
            foreach ($window['balances'] as $kind => $closing) {
                if ($bucket !== null && $bucket !== $kind) {
                    continue;
                }
                foreach (['opening' => 'Opening', 'debits' => 'Debit', 'credits' => 'Credit', 'balances' => 'Closing'] as $field => $label) {
                    $summary[StatementExport::LABELS[$kind].' '.$label] = $window[$field][$kind];
                }
            }
            $base['summary'] = $summary;
            $name = DB::table($entity)->where('company_id', $id)->where('id', $record)->value('name');
            $base['title'] .= ' · '.$name;

            return $base + ['columns' => ['date' => 'Date', 'number' => 'Journal', 'reference' => 'Reference', 'description' => 'Description', 'bucket' => 'Balance type', 'debit' => 'Debit', 'credit' => 'Credit', 'running' => 'Running'],
                'sum' => [], 'rows' => $this->statementRows($id, $entity, $record, $from, $to, $bucket), 'note' => 'Opening strictly before start; activity inclusive; closing by balance direction.'];
        }
        if ($report === 'payments' || $report === 'cash-flow') {
            return $base + ['columns' => ['date' => 'Date', 'number' => 'Journal', 'type' => 'Event', 'party' => 'Party', 'account' => 'Cash / bank', 'cash_in' => 'Cash in', 'cash_out' => 'Cash out', 'opening' => 'Cash seed', 'received' => 'Net receipts', 'paid' => 'Net payments', 'refund_in' => 'Net supplier refunds', 'refund_out' => 'Net customer refunds'],
                'sum' => ['cash_in', 'cash_out', 'opening', 'received', 'paid', 'refund_in', 'refund_out'], 'rows' => $this->cashRows($id, $from, $to, $party, $account, $status, $report === 'cash-flow'),
                'note' => 'Actual cash legs by effective event date. Voucher reversals subtract original type; refunds separate; later allocations are not cash. Opening seeds are separate from operating cash.'];
        }
        if ($report === 'journal') {
            return $base + ['columns' => ['date' => 'Date', 'number' => 'Journal', 'operation' => 'Operation', 'account' => 'Account', 'party' => 'Party', 'reason' => 'Reason', 'debit' => 'Debit', 'credit' => 'Credit'],
                'sum' => ['debit', 'credit'], 'rows' => $this->journalRows($id, $from, $to, $party, $account, $status), 'note' => 'Party/account filters select matching entries, then show every leg of those entries to preserve the balancing check.'];
        }
        if ($report === 'audit') {
            return $base + ['columns' => ['date' => 'Local time', 'event' => 'Event', 'actor' => 'Actor', 'request_id' => 'Request ID', 'record' => 'Record IDs / changes'],
                'sum' => [], 'rows' => $this->auditRows($company, $from, $to, $status), 'note' => 'Company-scoped audit events only. Authentication events without company scope are excluded; metadata is allowlisted.'];
        }

        return $base + ['columns' => ['bucket' => 'Check', 'subledger' => 'Subledger / debit', 'control' => 'Control / credit', 'difference' => 'Difference', 'status' => 'Result'],
            'sum' => [], 'rows' => $this->reconcile($id, $to), 'note' => 'Independent effective obligation and advance rollups versus control journal balances. Journal debit/credit check through cutoff. Zero is a match; not a bank reconciliation or certified financial statement.'];
    }

    private function filterOutstanding(int $company, string $to, ?int $party, ?string $direction, string $status): iterable
    {
        foreach ($this->outstanding->rows($company, $to, $party, $direction) as $row) {
            if ($status === 'all' || ($status === 'outstanding' && bccomp($row['outstanding'], '0', 2) !== 0) || $status === $row['status']) {
                yield $row;
            }
        }
    }

    private function summarize(iterable $rows, bool $age = false): iterable
    {
        $group = [];
        foreach ($rows as $row) {
            $key = $row['direction'].':'.$row['party_id'];
            $group[$key] ??= ['party_id' => $row['party_id'], 'party' => $row['party'], 'direction' => strtoupper($row['direction'])] + array_fill_keys($age ? [...Outstanding::AGES, 'outstanding'] : ['amount', 'settled', 'outstanding'], Money::ZERO);
            foreach ($age ? [$row['age'], 'outstanding'] : ['amount', 'settled', 'outstanding'] as $field) {
                $group[$key][$field] = bcadd($group[$key][$field], $age ? $row['outstanding'] : $row[$field], 2);
            }
        }
        uasort($group, fn ($a, $b) => [$a['direction'], $a['party'], $a['party_id']] <=> [$b['direction'], $b['party'], $b['party_id']]);
        yield from array_values($group);
    }

    private function statementRows(int $company, string $entity, int $record, string $from, string $to, ?string $bucket): iterable
    {
        foreach ($this->statements->rows($company, $entity, $record, $to) as $row) {
            if ($row['date'] >= $from && ($bucket === null || $row['bucket'] === $bucket)) {
                yield $row + ['journal_id' => $row['id']];
            }
        }
    }

    private function lines(int $company): Builder
    {
        return DB::table('journal_entry_lines as l')->join('journal_entries as j', function ($join): void {
            $join->on('j.id', '=', 'l.journal_entry_id')->on('j.company_id', '=', 'l.company_id');
        })->join('accounts as a', function ($join): void {
            $join->on('a.id', '=', 'l.account_id')->on('a.company_id', '=', 'l.company_id');
        })->leftJoin('parties as p', function ($join): void {
            $join->on('p.id', '=', 'l.party_id')->on('p.company_id', '=', 'l.company_id');
        })->where('l.company_id', $company);
    }

    private function cashRows(int $company, string $from, string $to, ?int $party, ?int $account, string $status, bool $includeSeed): iterable
    {
        $query = $this->lines($company)->whereIn('a.kind', ['cash', 'bank'])->whereBetween('j.business_date', [$from, $to])
            ->when($party, fn ($q) => $q->where('l.party_id', $party))->when($account, fn ($q) => $q->where('l.account_id', $account))
            ->leftJoin('journal_entries as original', function ($join): void {
                $join->on('original.id', '=', 'j.reverses_id')->on('original.company_id', '=', 'j.company_id');
            })->select('j.id', 'j.business_date', 'j.number', 'j.operation', 'original.operation as original_operation', 'l.side', 'l.amount', 'a.name as account', 'p.name as party')
            ->orderBy('j.business_date')->orderBy('j.sequence')->orderBy('l.id');
        foreach ($query->lazy(500) as $row) {
            $op = $row->original_operation ?? $row->operation;
            $reverse = $row->operation === 'reverse';
            $incoming = $row->side === 'debit';
            $originalIn = $reverse ? ! $incoming : $incoming;
            $amount = bcadd((string) $row->amount, '0', 2);
            $signed = $reverse ? bcsub('0', $amount, 2) : $amount;
            $kind = match ($op) {
                'opening_cash' => 'opening', 'payment' => $originalIn ? 'receipt' : 'payment', 'refund' => $originalIn ? 'supplier_refund' : 'customer_refund', default => 'other'
            };
            if ((! $includeSeed && $kind === 'opening') || ($status !== 'all' && $status !== ($reverse ? 'reversal' : $kind))) {
                continue;
            }
            $values = array_fill_keys(['cash_in', 'cash_out', 'opening', 'received', 'paid', 'refund_in', 'refund_out'], Money::ZERO);
            if ($kind === 'opening') {
                $values['opening'] = $incoming ? $amount : bcsub('0', $amount, 2);
            } else {
                $values[$incoming ? 'cash_in' : 'cash_out'] = $amount;
                $field = match ($kind) {
                    'receipt' => 'received', 'payment' => 'paid', 'supplier_refund' => 'refund_in', 'customer_refund' => 'refund_out', default => null
                };
                if ($field !== null) {
                    $values[$field] = $signed;
                }
            }
            yield ['journal_id' => $row->id, 'date' => $row->business_date, 'number' => $row->number, 'type' => ($reverse ? 'reversal: ' : '').$kind, 'party' => $row->party, 'account' => $row->account] + $values;
        }
    }

    private function journalRows(int $company, string $from, string $to, ?int $party, ?int $account, string $status): iterable
    {
        $query = $this->lines($company)->whereBetween('j.business_date', [$from, $to])
            ->when($status !== 'all', fn ($q) => $q->where('j.operation', $status));
        if ($party || $account) {
            $matching = DB::table('journal_entry_lines')->where('company_id', $company)
                ->when($party, fn ($q) => $q->where('party_id', $party))->when($account, fn ($q) => $q->where('account_id', $account))->select('journal_entry_id');
            $query->whereIn('j.id', $matching);
        }
        foreach ($query->select('j.id', 'j.business_date', 'j.number', 'j.operation', 'j.reason', 'l.side', 'l.amount', 'a.name as account', 'p.name as party')
            ->orderBy('j.business_date')->orderBy('j.sequence')->orderBy('l.id')->lazy(500) as $row) {
            yield ['journal_id' => $row->id, 'date' => $row->business_date, 'number' => $row->number, 'operation' => $row->operation, 'reason' => $row->reason,
                'account' => $row->account, 'party' => $row->party, 'debit' => $row->side === 'debit' ? bcadd((string) $row->amount, '0', 2) : Money::ZERO,
                'credit' => $row->side === 'credit' ? bcadd((string) $row->amount, '0', 2) : Money::ZERO];
        }
    }

    private function auditRows(object $company, string $from, string $to, string $status): iterable
    {
        $start = CarbonImmutable::parse($from, $company->timezone)->startOfDay()->utc();
        $end = CarbonImmutable::parse($to, $company->timezone)->endOfDay()->utc();
        $query = DB::table('audit_logs as audit')->leftJoin('users as u', 'u.id', '=', 'audit.actor_id')->where('audit.company_id', $company->id)
            ->whereBetween('audit.created_at', [$start, $end])->when($status !== 'all', fn ($q) => $q->where('audit.event', $status))
            ->select('audit.id', 'audit.created_at', 'audit.event', 'audit.actor_id', 'audit.request_id', 'audit.metadata', 'u.name as actor')
            ->orderBy('audit.created_at')->orderBy('audit.id');
        foreach ($query->lazy(500) as $row) {
            $metadata = json_decode($row->metadata ?? '{}', true);
            $safe = array_intersect_key(is_array($metadata) ? $metadata : [], array_flip(['entity', 'record_id', 'obligation_id', 'payment_id', 'journal_id', 'journal_entry_id', 'user_id', 'role', 'fields', 'report', 'format', 'export_id', 'result_id']));
            yield ['date' => CarbonImmutable::parse($row->created_at, 'UTC')->setTimezone($company->timezone)->format('Y-m-d H:i:s'), 'event' => $row->event,
                'actor' => $row->actor ?? ($row->actor_id ? '#'.$row->actor_id : 'System'), 'request_id' => $row->request_id, 'record' => json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
        }
    }

    private function reconcile(int $company, string $to): iterable
    {
        $sub = ['ar' => Money::ZERO, 'ap' => Money::ZERO] + $this->outstanding->advances($company, $to);
        foreach ($this->outstanding->rows($company, $to) as $row) {
            $sub[$row['direction']] = bcadd($sub[$row['direction']], $row['outstanding'], 2);
        }
        $control = array_fill_keys(array_keys($sub), Money::ZERO);
        $dr = $cr = Money::ZERO;
        foreach ($this->lines($company)->where('j.business_date', '<=', $to)->select('l.id as line_id', 'l.side', 'l.amount', 'a.kind')->lazyById(500, 'l.id', 'line_id') as $row) {
            $amount = bcadd((string) $row->amount, '0', 2);
            if ($row->side === 'debit') {
                $dr = bcadd($dr, $amount, 2);
            } else {
                $cr = bcadd($cr, $amount, 2);
            }
            if (isset($control[$row->kind])) {
                $positive = in_array($row->kind, ['ap', 'customer_advance'], true) ? 'credit' : 'debit';
                $control[$row->kind] = $row->side === $positive ? bcadd($control[$row->kind], $amount, 2) : bcsub($control[$row->kind], $amount, 2);
            }
        }
        $sub['journal'] = $dr;
        $control['journal'] = $cr;
        foreach ($sub as $kind => $amount) {
            $difference = bcsub($amount, $control[$kind], 2);
            yield ['bucket' => StatementExport::LABELS[$kind] ?? 'Journal debits vs credits', 'subledger' => $amount, 'control' => $control[$kind], 'difference' => $difference, 'status' => $difference === Money::ZERO ? 'matched' : 'discrepancy'];
        }
    }
}
