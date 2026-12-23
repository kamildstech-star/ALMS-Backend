<?php

namespace App\Domain\Directory;

use App\Domain\Ledger\LedgerConflict;
use App\Domain\Ledger\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class Statements
{
    public const PARTY_KINDS = ['ar', 'ap', 'customer_advance', 'supplier_advance'];

    public function balances(int $company, string $entity, int $id, string $date): array
    {
        $balances = $this->zeros($entity);
        foreach ($this->rows($company, $entity, $id, $date) as $row) {
            $balances[$row['bucket']] = $row['running'];
        }

        return $balances;
    }

    /** Aggregate a bounded page using one scoped query; retain exact DECIMAL strings. */
    public function balancesForPage(int $company, string $entity, array $ids, string $date): array
    {
        $balances = array_fill_keys($ids, $this->zeros($entity));
        if ($ids === []) {
            return $balances;
        }
        $column = $entity === 'parties' ? 'l.party_id' : 'l.account_id';
        $query = DB::table('journal_entry_lines as l')
            ->join('journal_entries as j', fn ($join) => $join->on('j.id', '=', 'l.journal_entry_id')->on('j.company_id', '=', 'l.company_id'))
            ->join('accounts as a', fn ($join) => $join->on('a.id', '=', 'l.account_id')->on('a.company_id', '=', 'l.company_id'))
            ->where('l.company_id', $company)->whereIn($column, $ids)->where('j.business_date', '<=', $date)
            ->when($entity === 'parties', fn ($q) => $q->whereIn('a.kind', self::PARTY_KINDS))
            ->select($column.' as record_id', 'a.kind', 'l.side')
            ->selectRaw('SUM(l.amount) as total')->groupBy($column, 'a.kind', 'l.side');
        foreach ($query->get() as $row) {
            $bucket = $entity === 'parties' ? $row->kind : 'cash';
            $positive = in_array($bucket, ['ap', 'customer_advance'], true) ? 'credit' : 'debit';
            $value = bcadd((string) $row->total, '0', 2);
            $balances[$row->record_id][$bucket] = $row->side === $positive
                ? bcadd($balances[$row->record_id][$bucket], $value, 2)
                : bcsub($balances[$row->record_id][$bucket], $value, 2);
        }

        return $balances;
    }

    public function zeros(string $entity): array
    {
        return array_fill_keys($entity === 'parties' ? self::PARTY_KINDS : ['cash'], Money::ZERO);
    }

    /** Each posted entry/account direction is a single row; reversal entries are not removed. */
    public function rows(int $company, string $entity, int $id, string $date): iterable
    {
        $query = $this->lines($company, $entity, $id)->where('j.business_date', '<=', $date)
            ->orderBy('j.business_date')->orderBy('j.sequence')->orderBy('a.kind')->orderBy('l.id');
        $running = $this->zeros($entity);
        $pending = null;
        foreach ($query->select('j.id', 'j.business_date', 'j.sequence', 'j.number', 'j.operation', 'j.reason', 'o.description as document_description', 'o.reference as document_reference', 'p.reference as payment_reference', 'p.notes as payment_notes', 'a.kind', 'l.side', 'l.amount')->lazy(500) as $line) {
            $bucket = $entity === 'parties' ? $line->kind : 'cash';
            if ($pending !== null && ($pending['id'] !== $line->id || $pending['bucket'] !== $bucket)) {
                yield $this->finish($pending, $running);
                $pending = null;
            }
            $pending ??= ['id' => $line->id, 'date' => $line->business_date, 'sequence' => $line->sequence,
                'number' => $line->number, 'operation' => $line->operation, 'reason' => $line->reason,
                'description' => $line->document_description ?? $line->payment_notes ?? $line->reason ?? str_replace('_', ' ', $line->operation),
                'reference' => $line->document_reference ?? $line->payment_reference,
                'bucket' => $bucket, 'debit' => Money::ZERO, 'credit' => Money::ZERO];
            $pending[$line->side] = bcadd($pending[$line->side], (string) $line->amount, 2);
        }
        if ($pending !== null) {
            yield $this->finish($pending, $running);
        }
    }

    /** A single chronological scan supplies opening, activity and closing for a consistent cutoff. */
    public function window(int $company, string $entity, int $id, ?string $from, string $to, ?string $bucket, int $offset = 0, ?int $limit = null): array
    {
        $opening = $closing = $debits = $credits = $this->zeros($entity);
        $rows = [];
        $total = 0;
        foreach ($this->rows($company, $entity, $id, $to) as $row) {
            $kind = $row['bucket'];
            $closing[$kind] = $row['running'];
            if ($from !== null && $row['date'] < $from) {
                $opening[$kind] = $row['running'];

                continue;
            }
            $debits[$kind] = bcadd($debits[$kind], $row['debit'], 2);
            $credits[$kind] = bcadd($credits[$kind], $row['credit'], 2);
            if ($bucket !== null && $kind !== $bucket) {
                continue;
            }
            if ($total >= $offset && ($limit === null || count($rows) < $limit)) {
                $rows[] = $row;
            }
            $total++;
        }

        return ['data' => $rows, 'opening' => $opening, 'balances' => $closing, 'debits' => $debits, 'credits' => $credits,
            'from' => $from, 'as_of' => $to, 'bucket' => $bucket, 'total' => $total];
    }

    /** Check today's balance and every future business-date boundary. Never net different buckets. */
    public function assertSettled(int $company, string $entity, int $id, string $today, array $buckets): void
    {
        $balances = $this->zeros($entity);
        $last = null;
        foreach ($this->rows($company, $entity, $id, '9999-12-31') as $row) {
            if ($last !== null && $row['date'] !== $last && ($last >= $today || $row['date'] > $today)) {
                $this->requireZero($balances, $buckets);
            }
            $balances[$row['bucket']] = $row['running'];
            $last = $row['date'];
        }
        $this->requireZero($balances, $buckets);
    }

    private function requireZero(array $balances, array $buckets): void
    {
        foreach ($buckets as $bucket) {
            if (bccomp($balances[$bucket], Money::ZERO, 2) !== 0) {
                throw new LedgerConflict('Settle the balance or advance before archiving.');
            }
        }
    }

    private function finish(array $row, array &$running): array
    {
        $bucket = $row['bucket'];
        $creditPositive = in_array($bucket, ['ap', 'customer_advance'], true);
        $delta = $creditPositive ? bcsub($row['credit'], $row['debit'], 2) : bcsub($row['debit'], $row['credit'], 2);
        $running[$bucket] = bcadd($running[$bucket], $delta, 2);
        $row['running'] = $running[$bucket];

        return $row;
    }

    private function lines(int $company, string $entity, int $id): Builder
    {
        $query = DB::table('journal_entry_lines as l')->join('journal_entries as j', function ($join): void {
            $join->on('j.id', '=', 'l.journal_entry_id')->on('j.company_id', '=', 'l.company_id');
        })->join('accounts as a', function ($join): void {
            $join->on('a.id', '=', 'l.account_id')->on('a.company_id', '=', 'l.company_id');
        })->leftJoin('obligations as o', function ($join): void {
            $join->on('o.journal_entry_id', '=', 'j.id')->on('o.company_id', '=', 'j.company_id');
        })->leftJoin('payments as p', function ($join): void {
            $join->on('p.journal_entry_id', '=', 'j.id')->on('p.company_id', '=', 'j.company_id');
        })->where('l.company_id', $company);

        return $entity === 'parties'
            ? $query->where('l.party_id', $id)->whereIn('a.kind', self::PARTY_KINDS)
            : $query->where('l.account_id', $id);
    }
}
