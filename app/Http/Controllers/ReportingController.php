<?php

namespace App\Http\Controllers;

use App\Domain\Ledger\Ledger;
use App\Domain\Reporting\Dashboard;
use App\Domain\Workspace\Access;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReportingController
{
    public function __construct(private readonly Ledger $ledger, private readonly Dashboard $dashboard) {}

    public function dashboard(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $rules = ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'];
        $data = $request->validate(['from' => $rules, 'to' => [...$rules, 'after_or_equal:from']]);
        if (CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) > 3660) {
            throw ValidationException::withMessages(['to' => 'Choose a dashboard range of ten years or less.']);
        }

        return DB::transaction(function () use ($request, $company, $data): JsonResponse {
            $company = $this->ledger->lockCompany($company, $request->user(), Access::READ);

            return response()->json(['data' => $this->dashboard->read($company->id, $data['from'], $data['to']) + [
                'currency' => $company->currency, 'timezone' => $company->timezone,
            ]])->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    public function journal(Request $request, int $record): JsonResponse
    {
        $company = $request->attributes->get('company');

        return DB::transaction(function () use ($request, $company, $record): JsonResponse {
            $company = $this->ledger->lockCompany($company, $request->user(), Access::READ);
            $entry = DB::table('journal_entries')->where('company_id', $company->id)->where('id', $record)
                ->first(['id', 'number', 'business_date', 'sequence', 'operation', 'reason', 'reverses_id']) ?? abort(404);
            $lines = DB::table('journal_entry_lines as l')->join('accounts as a', function ($join): void {
                $join->on('a.id', '=', 'l.account_id')->on('a.company_id', '=', 'l.company_id');
            })->leftJoin('parties as p', function ($join): void {
                $join->on('p.id', '=', 'l.party_id')->on('p.company_id', '=', 'l.company_id');
            })->where('l.company_id', $company->id)->where('l.journal_entry_id', $record)->orderBy('l.id')
                ->get(['a.name as account', 'a.kind', 'p.name as party', 'l.side', 'l.amount'])
                ->map(fn ($line) => array_replace((array) $line, ['amount' => bcadd((string) $line->amount, '0', 2)]));
            $doc = DB::table('obligations')->where('company_id', $company->id)->where('journal_entry_id', $record)->first(['id', 'kind', 'reference', 'description']);
            $payment = DB::table('payments')->where('company_id', $company->id)->where('journal_entry_id', $record)->first(['id', 'reference', 'notes']);

            return response()->json(['data' => (array) $entry + ['lines' => $lines, 'document' => $doc, 'payment' => $payment]])->header('Cache-Control', 'private, no-store');
        }, 3);
    }
}
