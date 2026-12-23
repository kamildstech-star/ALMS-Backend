<?php

namespace App\Domain\Documents;

use App\Domain\Ledger\Ledger;
use App\Domain\Ledger\Money;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DocumentRead
{
    public function __construct(private readonly Ledger $ledger) {}

    public function query(int $company): Builder
    {
        return DB::table('obligations as o')->join('parties as p', function ($join): void {
            $join->on('p.id', '=', 'o.party_id')->on('p.company_id', '=', 'o.company_id');
        })->leftJoin('journal_entries as j', function ($join): void {
            $join->on('j.id', '=', 'o.journal_entry_id')->on('j.company_id', '=', 'o.company_id');
        })->leftJoin('journal_entries as r', function ($join): void {
            $join->on('r.reverses_id', '=', 'j.id')->on('r.company_id', '=', 'j.company_id');
        })->where('o.company_id', $company)->select([
            'o.id', 'o.party_id', 'o.kind', 'o.direction', 'o.status', 'o.business_date', 'o.due_date',
            'o.amount', 'o.description', 'o.reference', 'o.revision', 'o.journal_entry_id',
            'p.name as current_party_name', 'p.due_terms_days', 'j.number', 'j.sequence', 'r.business_date as reversed_on',
            'o.issued_party_name',
        ]);
    }

    public function document(Company $company, User $actor, object $row, string $asOf, bool $detail = false): array
    {
        $identity = ($row->issued_identity ?? null) === null ? null : json_decode($row->issued_identity, true, flags: JSON_THROW_ON_ERROR);
        $data = [
            'id' => $row->id, 'party_id' => $row->party_id, 'party_name' => $row->issued_party_name ?? $row->current_party_name,
            'kind' => $row->kind, 'direction' => $row->direction, 'status' => $row->status,
            'business_date' => $row->business_date, 'due_date' => $row->due_date,
            'amount' => bcadd((string) $row->amount, '0', 2), 'description' => $row->description, 'reference' => $row->reference,
            'revision' => $row->revision, 'number' => $row->number, 'reversed_on' => $row->reversed_on,
            'as_of' => $asOf, 'due' => $this->ledger->due($company, $actor, $row->id, $asOf),
        ];
        $data['state'] = match (true) {
            $row->status === 'draft' => 'draft',
            $row->status === 'void' => 'void',
            $row->business_date > $asOf => 'scheduled',
            $row->reversed_on !== null && $row->reversed_on <= $asOf => 'reversed',
            $data['due'] === Money::ZERO => 'settled',
            $row->kind !== 'opening' && $row->due_date < $asOf => 'overdue',
            default => 'outstanding',
        };
        if (! $detail) {
            return $data;
        }

        $data['items'] = DB::table('obligation_items')->where('company_id', $company->id)->where('obligation_id', $row->id)
            ->orderBy('id')->get()->map(fn ($item) => [
                'description' => $item->description, 'quantity' => bcadd((string) $item->quantity, '0', 4),
                'unit_price' => bcadd((string) $item->unit_price, '0', 4), 'discount' => bcadd((string) $item->discount, '0', 4),
                'amount' => bcadd((string) $item->amount, '0', 2),
            ])->all();
        $data['identity'] = $identity;
        $data['settlements'] = [];
        foreach (['payment_allocations' => 'allocation', 'credit_notes' => 'credit'] as $table => $kind) {
            $entries = DB::table($table.' as s')->join('journal_entries as j', function ($join): void {
                $join->on('j.id', '=', 's.journal_entry_id')->on('j.company_id', '=', 's.company_id');
            })->leftJoin('journal_entries as r', function ($join): void {
                $join->on('r.reverses_id', '=', 'j.id')->on('r.company_id', '=', 'j.company_id');
            })->where('s.company_id', $company->id)->where('s.obligation_id', $row->id)
                ->select('s.id', 's.amount', 'j.operation', 'j.number', 'j.sequence', 'j.business_date', 'j.reason', 'r.business_date as reversed_on')->get();
            foreach ($entries as $entry) {
                $data['settlements'][] = [
                    'id' => $entry->id, 'kind' => $kind, 'operation' => $entry->operation, 'number' => $entry->number,
                    'sequence' => $entry->sequence, 'date' => $entry->business_date, 'reason' => $entry->reason,
                    'amount' => bcadd((string) $entry->amount, '0', 2), 'reversed_on' => $entry->reversed_on,
                    'effective' => $entry->business_date <= $asOf && ($entry->reversed_on === null || $entry->reversed_on > $asOf),
                ];
            }
        }
        usort($data['settlements'], fn ($a, $b) => [$a['date'], $a['sequence']] <=> [$b['date'], $b['sequence']]);
        $data['payment_total'] = $data['credit_total'] = Money::ZERO;
        foreach ($data['settlements'] as $settlement) {
            if ($settlement['effective']) {
                $field = $settlement['kind'] === 'credit' ? 'credit_total' : 'payment_total';
                $data[$field] = bcadd($data[$field], $settlement['amount'], 2);
            }
        }

        return $data;
    }
}
