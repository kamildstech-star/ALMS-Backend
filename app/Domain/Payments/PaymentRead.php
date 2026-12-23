<?php

namespace App\Domain\Payments;

use App\Domain\Ledger\Ledger;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PaymentRead
{
    public function __construct(private readonly Ledger $ledger) {}

    public function query(int $company): Builder
    {
        return DB::table('payments as p')->join('parties as party', function ($join): void {
            $join->on('party.id', '=', 'p.party_id')->on('party.company_id', '=', 'p.company_id');
        })->join('accounts as a', function ($join): void {
            $join->on('a.id', '=', 'p.cash_account_id')->on('a.company_id', '=', 'p.company_id');
        })->join('journal_entries as j', function ($join): void {
            $join->on('j.id', '=', 'p.journal_entry_id')->on('j.company_id', '=', 'p.company_id');
        })->leftJoin('journal_entries as r', function ($join): void {
            $join->on('r.reverses_id', '=', 'j.id')->on('r.company_id', '=', 'j.company_id');
        })->where('p.company_id', $company)->select(
            'p.id', 'p.party_id', 'p.direction', 'p.cash_account_id', 'p.amount', 'p.initial_advance', 'p.reference', 'p.method', 'p.notes',
            'p.journal_entry_id', 'p.refund_of_id', 'p.issued_party_name', 'party.name as current_party_name', 'a.name as current_account_name',
            'j.number', 'j.operation', 'j.business_date', 'j.reason', 'j.sequence', 'r.business_date as reversed_on', 'r.number as reversal_number', 'r.reason as reversal_reason'
        );
    }

    public function payment(Company $company, User $actor, object $row, string $date, bool $detail = false): array
    {
        $identity = ($row->issued_identity ?? null) === null ? null : json_decode($row->issued_identity, true, flags: JSON_THROW_ON_ERROR);
        $kind = $row->refund_of_id !== null ? ($row->direction === 'ar' ? 'customer_refund' : 'supplier_refund') : ($row->direction === 'ar' ? 'receipt' : 'payment');
        $data = [
            'id' => $row->id, 'party_id' => $row->party_id, 'direction' => $row->direction, 'kind' => $kind,
            'party_name' => $row->issued_party_name ?? $row->current_party_name, 'cash_account_id' => $row->cash_account_id,
            'account_name' => $identity['account']['name'] ?? $row->current_account_name,
            'journal_entry_id' => $row->journal_entry_id, 'refund_of_id' => $row->refund_of_id,
            'number' => $row->number, 'business_date' => $row->business_date, 'reference' => $row->reference,
            'method' => $row->method, 'notes' => $row->notes, 'reason' => $row->reason,
            'amount' => bcadd((string) $row->amount, '0', 2),
            'initial_advance' => bcadd((string) $row->initial_advance, '0', 2),
            'initial_applied' => $row->refund_of_id === null ? bcsub((string) $row->amount, (string) $row->initial_advance, 2) : '0.00',
            'available_advance' => $this->ledger->advanceAvailable($company, $actor, $row->id, $date),
            'advance_capacity' => $this->ledger->advanceAvailable($company, $actor, $row->id, $date, true),
            'state' => $row->business_date > $date ? 'scheduled' : ($row->reversed_on !== null && $row->reversed_on <= $date ? 'reversed' : 'active'),
            'reversed_on' => $row->reversed_on, 'reversal_number' => $row->reversal_number, 'reversal_reason' => $row->reversal_reason,
            'as_of' => $date,
        ];
        if (! $detail) {
            return $data;
        }
        $data['identity'] = $identity;
        $data['allocations'] = DB::table('payment_allocations as x')->join('obligations as o', function ($join): void {
            $join->on('o.id', '=', 'x.obligation_id')->on('o.company_id', '=', 'x.company_id');
        })->join('journal_entries as j', function ($join): void {
            $join->on('j.id', '=', 'x.journal_entry_id')->on('j.company_id', '=', 'x.company_id');
        })->join('journal_entries as d', function ($join): void {
            $join->on('d.id', '=', 'o.journal_entry_id')->on('d.company_id', '=', 'o.company_id');
        })->leftJoin('journal_entries as r', function ($join): void {
            $join->on('r.reverses_id', '=', 'j.id')->on('r.company_id', '=', 'j.company_id');
        })->where('x.company_id', $company->id)->where('x.payment_id', $row->id)
            ->orderBy('j.business_date')->orderBy('j.sequence')->orderBy('x.id')
            ->select('x.id', 'x.obligation_id', 'x.amount', 'j.id as journal_id', 'j.number as allocation_number', 'j.operation', 'j.business_date', 'd.number as document_number', 'r.business_date as reversed_on', 'r.number as reversal_number')
            ->get()->map(fn ($item) => [
                'id' => $item->id, 'obligation_id' => $item->obligation_id, 'document_number' => $item->document_number,
                'journal_id' => $item->journal_id, 'number' => $item->allocation_number, 'operation' => $item->operation,
                'date' => $item->business_date, 'amount' => bcadd((string) $item->amount, '0', 2),
                'reversed_on' => $item->reversed_on, 'reversal_number' => $item->reversal_number,
                'effective' => $item->business_date <= $date && ($item->reversed_on === null || $item->reversed_on > $date),
            ])->all();
        $data['refunds'] = $this->query($company->id)->where('p.refund_of_id', $row->id)->orderBy('j.business_date')->orderBy('j.sequence')->get()
            ->map(fn ($item) => ['id' => $item->id, 'number' => $item->number, 'date' => $item->business_date,
                'amount' => bcadd((string) $item->amount, '0', 2), 'reversed_on' => $item->reversed_on,
                'effective' => $item->business_date <= $date && ($item->reversed_on === null || $item->reversed_on > $date)])
            ->all();
        $data['source_number'] = $row->refund_of_id !== null ? $this->query($company->id)->where('p.id', $row->refund_of_id)->select('j.number')->value('j.number') : null;

        return $data;
    }
}
