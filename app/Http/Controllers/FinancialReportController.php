<?php

namespace App\Http\Controllers;

use App\Domain\Ledger\Ledger;
use App\Domain\Ledger\LedgerConflict;
use App\Domain\Reporting\ReportExport;
use App\Domain\Reporting\ReportRead;
use App\Domain\Reporting\ReportSnapshot;
use App\Domain\Workspace\Access;
use App\Domain\Workspace\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class FinancialReportController
{
    public function __construct(private readonly Ledger $ledger, private readonly ReportRead $read) {}

    private function filters(Request $request, string $report): array
    {
        abort_unless(in_array($report, ReportRead::TYPES, true), 404);
        $asOf = in_array($report, ReportRead::AS_OF, true);
        $partyAllowed = ! in_array($report, ['cash-ledger', 'audit', 'reconciliation'], true);
        $accountAllowed = in_array($report, ['cash-ledger', 'payments', 'cash-flow', 'journal'], true);
        $date = ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-30'];
        $status = match ($report) {
            'receivables', 'receivables-detail', 'payables', 'payables-detail', 'aging' => ['all', 'outstanding', 'overdue', 'not_due', 'brought_forward', 'settled'],
            'party-statement' => ['all', 'ar', 'ap', 'customer_advance', 'supplier_advance'],
            'payments', 'cash-flow' => ['all', 'receipt', 'payment', 'supplier_refund', 'customer_refund', 'reversal', ...($report === 'cash-flow' ? ['opening'] : [])],
            'journal' => ['all', 'post', 'opening_cash', 'payment', 'allocate', 'refund', 'credit', 'reverse'],
            default => ['all'],
        };
        $data = $request->validate([
            'from' => $asOf ? ['prohibited'] : $date, 'to' => $asOf ? $date : [...$date, 'after_or_equal:from'],
            'party_id' => ! $partyAllowed ? ['prohibited'] : [$report === 'party-statement' ? 'required' : 'nullable', 'integer', 'min:1'],
            'account_id' => ! $accountAllowed ? ['prohibited'] : [$report === 'cash-ledger' ? 'required' : 'nullable', 'integer', 'min:1'],
            'status' => $report === 'audit' ? ['nullable', 'string', 'max:80', 'regex:/\A[a-z0-9_.]+\z/'] : ['nullable', Rule::in($status)],
        ]);
        $data = array_filter($data, fn ($v) => $v !== null);
        foreach (['party_id', 'account_id'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = (int) $data[$field];
            }
        }
        $data['status'] ??= 'all';
        ksort($data);

        return $data;
    }

    private function snapshot(Request $request, string $report, array $filters, int $page, int $size, $spool = null, ?string $format = null): array
    {
        $company = $request->attributes->get('company');

        return DB::transaction(function () use ($request, $company, $report, $filters, $page, $size, $spool, $format): array {
            $locked = $this->ledger->lockCompany($company, $request->user(), $format === null ? Access::READ : Access::EXPORT);
            if ($report === 'audit') {
                abort_unless($request->user()->can(Access::USERS), 403);
            }
            if (isset($filters['party_id'])) {
                abort_unless(DB::table('parties')->where('company_id', $locked->id)->where('id', $filters['party_id'])->exists(), 404);
            }
            if (isset($filters['account_id'])) {
                abort_unless(DB::table('accounts')->where('company_id', $locked->id)->where('id', $filters['account_id'])
                    ->when($report !== 'journal', fn ($q) => $q->whereIn('kind', ['cash', 'bank']))->exists(), 404);
            }
            if ($spool !== null) {
                ftruncate($spool, 0);
                rewind($spool);
            }

            return ReportSnapshot::scan($this->read->read($locked, $report, $filters), $page, $size, $spool);
        }, 3);
    }

    public function options(Request $request): JsonResponse
    {
        $data = $request->validate(['entity' => ['required', Rule::in(['parties', 'accounts'])], 'search' => ['nullable', 'string', 'max:180'],
            'controls' => ['nullable', 'boolean'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $company = $request->attributes->get('company');

        return DB::transaction(function () use ($request, $data, $company): JsonResponse {
            $locked = $this->ledger->lockCompany($company, $request->user(), Access::READ);
            $entity = $data['entity'];
            $query = DB::table($entity)->where('company_id', $locked->id)
                ->when($entity === 'accounts' && ! ($data['controls'] ?? false), fn ($q) => $q->whereIn('kind', ['cash', 'bank']));
            if (! empty($data['search'])) {
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $data['search']).'%';
                $query->whereRaw("name LIKE ? ESCAPE '!'", [$like]);
            }
            $page = $query->orderBy('name')->orderBy('id')->paginate(50, ['id', 'name']);

            return response()->json(['data' => $page->items(), 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()]])->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    public function index(Request $request, string $report): JsonResponse
    {
        $filters = $this->filters($request, $report);
        $page = $request->validate(['page' => ['sometimes', 'integer', 'between:1,1000000'], 'per_page' => ['sometimes', 'integer', 'between:1,100']]);

        return response()->json(['data' => $this->snapshot($request, $report, $filters, (int) ($page['page'] ?? 1), (int) ($page['per_page'] ?? 20))])->header('Cache-Control', 'private, no-store');
    }

    public function createExport(Request $request): JsonResponse
    {
        $data = $request->validate(['report' => ['required', Rule::in(ReportRead::TYPES)], 'format' => ['required', Rule::in(['csv', 'xlsx', 'pdf'])], 'snapshot_hash' => ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/']]);
        $report = $data['report'];
        $format = $data['format'];
        $filters = $this->filters($request, $report);
        $spool = tmpfile();
        abort_if($spool === false, 503);
        $id = (string) Str::uuid();
        $path = ReportExport::path($id, $format);
        $company = $request->attributes->get('company');
        try {
            $snapshot = $this->snapshot($request, $report, $filters, 1, 0, $spool, $format);
            if (isset($data['snapshot_hash']) && ! hash_equals($snapshot['snapshot_hash'], $data['snapshot_hash'])) {
                throw new LedgerConflict('Report data changed. Refresh the report before exporting.');
            }
            if ($format === 'pdf' && $snapshot['meta']['total'] > 1000) {
                throw ValidationException::withMessages(['format' => 'PDF supports up to 1,000 rows per report. Use full Excel/CSV or narrow the filters.']);
            }
            ReportExport::write($snapshot, $spool, $path, $format);
            $stored = DB::transaction(function () use ($request, $company, $id, $report, $format, $filters, $snapshot): array {
                $this->ledger->lockCompany($company, $request->user(), Access::EXPORT);
                if ($report === 'audit') {
                    abort_unless($request->user()->can(Access::USERS), 403);
                }
                $row = ['id' => $id, 'company_id' => $company->id, 'actor_id' => $request->user()->id, 'report' => $report, 'format' => $format,
                    'filters' => json_encode($filters, JSON_THROW_ON_ERROR), 'totals' => json_encode($snapshot['totals'], JSON_THROW_ON_ERROR), 'snapshot_hash' => $snapshot['snapshot_hash'],
                    'row_count' => $snapshot['meta']['total'], 'created_at' => now(), 'expires_at' => now()->addDay()];
                DB::table('report_exports')->insert($row);
                Audit::record('report.exported', $request->user(), $company, $request, ['export_id' => $id, 'report' => $report, 'format' => $format]);

                return $row;
            }, 3);

            return response()->json(['data' => $this->payload((object) $stored)], 201)->header('Cache-Control', 'private, no-store');
        } catch (\Throwable $e) {
            if (is_file($path)) {
                unlink($path);
            }
            throw $e;
        } finally {
            fclose($spool);
        }
    }

    private function authorizedExport(Request $request, string $id): object
    {
        $company = $request->attributes->get('company');

        return DB::transaction(function () use ($request, $company, $id): object {
            $this->ledger->lockCompany($company, $request->user(), Access::EXPORT);
            $row = DB::table('report_exports')->where('id', $id)->where('company_id', $company->id)
                ->where('actor_id', $request->user()->id)->where('expires_at', '>', now())->first() ?? abort(404);
            if ($row->report === 'audit') {
                abort_unless($request->user()->can(Access::USERS), 403);
            }

            return $row;
        }, 3);
    }

    private function payload(object $row): array
    {
        return ['id' => $row->id, 'report' => $row->report, 'format' => $row->format, 'row_count' => $row->row_count,
            'filters' => json_decode($row->filters, true), 'totals' => json_decode($row->totals, true),
            'snapshot_hash' => $row->snapshot_hash, 'created_at' => (string) $row->created_at, 'expires_at' => (string) $row->expires_at];
    }

    public function exportStatus(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->payload($this->authorizedExport($request, $id))])->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, string $id): Response
    {
        $row = $this->authorizedExport($request, $id);
        $path = ReportExport::path($row->id, $row->format);
        abort_unless(is_file($path), 404);

        return response()->download($path, $row->report.'-'.$row->id.'.'.$row->format, ['Content-Type' => ReportExport::MIME[$row->format], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'])->setPrivate();
    }

    public function print(Request $request, string $report): Response
    {
        $filters = $this->filters($request, $report);
        $expected = $request->validate(['snapshot_hash' => ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/']])['snapshot_hash'] ?? null;
        $spool = tmpfile();
        abort_if($spool === false, 503);
        try {
            $snapshot = $this->snapshot($request, $report, $filters, 1, 0, $spool, 'html');
            if ($expected !== null && ! hash_equals($snapshot['snapshot_hash'], $expected)) {
                throw new LedgerConflict('Report data changed. Refresh the report before printing.');
            }
            if ($snapshot['meta']['total'] > 3000) {
                throw ValidationException::withMessages(['format' => 'Print supports up to 3,000 rows. Use Excel/CSV for the full output or narrow your filters.']);
            }
            $html = view('reports.generic', ['s' => $snapshot, 'rows' => ReportSnapshot::records($spool)])->render();
            Audit::record('report.print_requested', $request->user(), $request->attributes->get('company'), $request, ['report' => $report, 'format' => 'html']);
        } finally {
            fclose($spool);
        }

        return response($html, 200, ['Content-Type' => ReportExport::MIME['html'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'"]);
    }
}
