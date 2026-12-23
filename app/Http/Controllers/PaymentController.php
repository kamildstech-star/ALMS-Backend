<?php

namespace App\Http\Controllers;

use App\Domain\Documents\UrduPdf;
use App\Domain\Ledger\Ledger;
use App\Domain\Ledger\LedgerConflict;
use App\Domain\Payments\PaymentRead;
use App\Domain\Workspace\Access;
use App\Domain\Workspace\Audit;
use App\Http\Resources\ApiPage;
use App\Models\Company;
use Closure;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class PaymentController
{
    private const METHODS = ['cash', 'bank_transfer', 'cheque', 'card', 'other'];

    public function __construct(private readonly Ledger $ledger, private readonly PaymentRead $read) {}

    public function index(Request $request): JsonResponse
    {
        $params = $request->validate([
            'search' => ['nullable', 'string', 'max:180'], 'direction' => ['nullable', Rule::in(['ar', 'ap'])],
            'kind' => ['nullable', Rule::in(['receipt', 'payment', 'refund'])], 'state' => ['nullable', Rule::in(['active', 'scheduled', 'reversed'])],
            'party_id' => ['nullable', 'integer', 'min:1'], 'as_of' => $this->dateRules(),
            'page' => ['sometimes', 'integer', 'between:1,1000000'], 'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        return $this->locked($request, Access::READ, function (Company $company) use ($request, $params): JsonResponse {
            $q = $this->read->query($company->id);
            foreach (['direction', 'party_id'] as $field) {
                if (isset($params[$field])) {
                    $q->where('p.'.$field, $params[$field]);
                }
            }
            match ($params['kind'] ?? null) {
                'receipt' => $q->whereNull('p.refund_of_id')->where('p.direction', 'ar'),
                'payment' => $q->whereNull('p.refund_of_id')->where('p.direction', 'ap'),
                'refund' => $q->whereNotNull('p.refund_of_id'),
                default => null,
            };
            $date = $params['as_of'] ?? now($company->timezone)->toDateString();
            match ($params['state'] ?? null) {
                'active' => $q->where('j.business_date', '<=', $date)->where(fn ($x) => $x->whereNull('r.business_date')->orWhere('r.business_date', '>', $date)),
                'scheduled' => $q->where('j.business_date', '>', $date),
                'reversed' => $q->where('r.business_date', '<=', $date),
                default => null,
            };
            $term = trim($params['search'] ?? '');
            if ($term !== '') {
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
                $q->where(function ($x) use ($like): void {
                    foreach (['party.name', 'p.issued_party_name', 'p.reference', 'j.number', 'a.name'] as $i => $column) {
                        $method = $i === 0 ? 'whereRaw' : 'orWhereRaw';
                        $x->{$method}("{$column} LIKE ? ESCAPE '!'", [$like]);
                    }
                });
            }
            $page = $q->orderByDesc('j.business_date')->orderByDesc('j.sequence')->paginate((int) ($params['per_page'] ?? 20));
            $page->through(fn ($row) => $this->read->payment($company, $request->user(), $row, $date));

            return ApiPage::response($page)->header('Cache-Control', 'private, no-store');
        });
    }

    public function show(Request $request, int $record): JsonResponse
    {
        $data = $request->validate(['as_of' => $this->dateRules()]);

        return $this->locked($request, Access::READ, fn (Company $company) => $this->json($this->output($request, $company, $record, $data['as_of'] ?? null)));
    }

    /** Read the actual date-specific open amounts and conservative future-safe limits. */
    public function eligible(Request $request): JsonResponse
    {
        $data = $request->validate(['party_id' => ['required', 'integer', 'min:1'], 'direction' => ['required', Rule::in(['ar', 'ap'])],
            'date' => $this->dateRules(true), 'payment_id' => ['nullable', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'between:1,1000000'], 'per_page' => ['sometimes', 'integer', 'between:1,100']]);

        return $this->locked($request, Access::READ, function (Company $company) use ($request, $data): JsonResponse {
            $party = DB::table('parties')->where('company_id', $company->id)->where('id', $data['party_id'])->first() ?? abort(404);
            if ($party->archived_at !== null || ! ($data['direction'] === 'ar' ? $party->customer : $party->supplier)) {
                throw new LedgerConflict('Select an active party in this direction.');
            }
            $advance = null;
            if (isset($data['payment_id'])) {
                $payment = $this->record($company->id, $data['payment_id']);
                if ((int) $payment->party_id !== (int) $data['party_id'] || $payment->direction !== $data['direction'] || $payment->refund_of_id !== null) {
                    throw new LedgerConflict('The advance does not belong to this party and direction.');
                }
                $advance = $this->ledger->advanceAvailable($company, $request->user(), $payment->id, $data['date'], true);
            }
            $q = DB::table('obligations as o')->join('journal_entries as j', function ($join): void {
                $join->on('j.id', '=', 'o.journal_entry_id')->on('j.company_id', '=', 'o.company_id');
            })->where('o.company_id', $company->id)->where('o.party_id', $data['party_id'])->where('o.direction', $data['direction'])
                ->where('o.status', 'posted')->where('o.business_date', '<=', $data['date'])
                ->select('o.id', 'o.kind', 'o.amount', 'o.business_date', 'o.due_date', 'o.reference', 'j.number');
            if (isset($data['search']) && trim($data['search']) !== '') {
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($data['search'])).'%';
                $q->where(fn ($x) => $x->whereRaw("j.number LIKE ? ESCAPE '!'", [$like])->orWhereRaw("o.reference LIKE ? ESCAPE '!'", [$like]));
            }
            $page = (int) ($data['page'] ?? 1);
            $size = (int) ($data['per_page'] ?? 20);
            $total = 0;
            $rows = [];
            foreach ($q->orderBy('o.business_date')->orderBy('o.id')->cursor() as $row) {
                $due = $this->ledger->due($company, $request->user(), $row->id, $data['date']);
                if (bccomp($due, '0', 2) <= 0) {
                    continue;
                }
                if ($total >= ($page - 1) * $size && count($rows) < $size) {
                    $rows[] = ['id' => $row->id, 'kind' => $row->kind, 'number' => $row->number, 'date' => $row->business_date,
                        'due_date' => $row->due_date, 'reference' => $row->reference, 'amount' => bcadd((string) $row->amount, '0', 2),
                        'due' => $due, 'allocatable' => $this->ledger->allocationCapacity($company, $request->user(), $row->id, $data['date'])];
                }
                $total++;
            }

            return response()->json(['data' => $rows, 'advance_capacity' => $advance, 'as_of' => $data['date'],
                'meta' => ['current_page' => $page, 'per_page' => $size, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $size))]])
                ->header('Cache-Control', 'private, no-store');
        });
    }

    public function create(Request $request): JsonResponse
    {
        $data = $request->validate($this->cashRules() + ['party_id' => ['required', 'integer', 'min:1'], 'direction' => ['required', Rule::in(['ar', 'ap'])]] + $this->allocationRules());

        return $this->locked($request, Access::POST, function (Company $company) use ($request, $data): JsonResponse {
            $this->assertPartyAndAccount($company->id, $data['party_id'], $data['cash_account_id']);
            $entry = $this->ledger->payment($company, $request->user(), $data['idempotency_key'], $data['party_id'], $data['direction'],
                $data['cash_account_id'], $data['date'], $data['amount'], $this->allocations($data), $data['reference'] ?? null, $data['method'], $data['notes'] ?? null);
            $id = DB::table('payments')->where('company_id', $company->id)->where('journal_entry_id', $entry)->value('id');
            $payload = $this->output($request, $company, $id);
            $payload['action_journal_id'] = $entry;

            return $this->json($payload, 201);
        });
    }

    public function allocate(Request $request, int $record): JsonResponse
    {
        $data = $request->validate(['idempotency_key' => $this->keyRules(), 'date' => $this->dateRules(true)] + $this->allocationRules(true));

        return $this->locked($request, Access::POST, function (Company $company) use ($request, $record, $data): JsonResponse {
            $this->record($company->id, $record);
            $entry = $this->ledger->allocateAdvance($company, $request->user(), $data['idempotency_key'], $record, $data['date'], $this->allocations($data));
            $payload = $this->output($request, $company, $record);
            $payload['action_journal_id'] = $entry;

            return $this->json($payload);
        });
    }

    public function refund(Request $request, int $record): JsonResponse
    {
        $data = $request->validate($this->cashRules() + ['reason' => ['required', 'string', 'max:500']]);

        return $this->locked($request, Access::REVERSE, function (Company $company) use ($request, $record, $data): JsonResponse {
            $source = $this->record($company->id, $record);
            $this->assertPartyAndAccount($company->id, $source->party_id, $data['cash_account_id']);
            $entry = $this->ledger->refund($company, $request->user(), $data['idempotency_key'], $record, $data['cash_account_id'], $data['date'],
                $data['amount'], $data['method'], $data['reference'] ?? null, $data['notes'] ?? null, $data['reason']);
            $id = DB::table('payments')->where('company_id', $company->id)->where('journal_entry_id', $entry)->value('id');
            $payload = $this->output($request, $company, $id);
            $payload['action_journal_id'] = $entry;

            return $this->json($payload, 201);
        });
    }

    public function reverse(Request $request, int $record): JsonResponse
    {
        $data = $request->validate($this->correctionRules());

        return $this->locked($request, Access::REVERSE, function (Company $company) use ($request, $record, $data): JsonResponse {
            $row = $this->record($company->id, $record);
            $entry = $this->ledger->reverse($company, $request->user(), $data['idempotency_key'], $row->journal_entry_id, $data['date'], $data['reason']);
            $payload = $this->output($request, $company, $record);
            $payload['action_journal_id'] = $entry;

            return $this->json($payload);
        });
    }

    /** Reverse one whole later allocation journal, never an arbitrary journal or its individual line. */
    public function reverseAllocation(Request $request, int $record, int $allocation): JsonResponse
    {
        $data = $request->validate($this->correctionRules());

        return $this->locked($request, Access::REVERSE, function (Company $company) use ($request, $record, $allocation, $data): JsonResponse {
            $this->record($company->id, $record);
            $found = DB::table('payment_allocations as x')->join('journal_entries as j', function ($join): void {
                $join->on('j.id', '=', 'x.journal_entry_id')->on('j.company_id', '=', 'x.company_id');
            })->where('x.company_id', $company->id)->where('x.payment_id', $record)->where('x.journal_entry_id', $allocation)->where('j.operation', 'allocate')->exists();
            abort_unless($found, 404);
            $entry = $this->ledger->reverse($company, $request->user(), $data['idempotency_key'], $allocation, $data['date'], $data['reason']);
            $payload = $this->output($request, $company, $record);
            $payload['action_journal_id'] = $entry;

            return $this->json($payload);
        });
    }

    public function paper(Request $request, int $record): Response
    {
        $params = $request->validate(['as_of' => $this->dateRules()]);
        $data = $this->locked($request, Access::EXPORT, function (Company $company) use ($request, $record, $params): array {
            $payload = $this->output($request, $company, $record, $params['as_of'] ?? null);
            if ($payload['identity'] === null) {
                throw new LedgerConflict('This older voucher lacks issued identity. Use its ledger history rather than a reconstructed print.');
            }
            $payload['logo'] = DB::table('payments')->where('company_id', $company->id)->where('id', $record)->value('issued_logo');
            $payload['language'] = Company::query()->whereKey($company->id)->value('document_language') === 'ur' ? 'ur' : 'en';
            Audit::record('payment.print_requested', $request->user(), $company, $request, ['payment_id' => $record, 'as_of' => $payload['as_of'], 'language' => $payload['language']]);

            return $payload;
        });
        $html = view('payments.voucher', ['voucher' => $data, 'language' => $data['language']])->render();
        if (! $request->routeIs('payments.pdf')) {
            return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Content-Language' => $data['language'], 'Cache-Control' => 'private, no-store',
                'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'",
                'X-Content-Type-Options' => 'nosniff']);
        }
        if ($data['language'] === 'ur') {
            $bytes = UrduPdf::render($html);
        } else {
            $options = new Options;
            $options->setIsRemoteEnabled(false);
            $options->setIsPhpEnabled(false);
            $options->setIsJavascriptEnabled(false);
            $options->setDefaultFont('DejaVu Sans');
            $options->setDefaultMediaType('print');
            $engine = new Dompdf($options);
            $engine->setPaper('A4');
            $engine->loadHtml($html, 'UTF-8');
            $engine->render();
            $engine->getCanvas()->page_text(42, 815, $data['number'].'  ·  Page {PAGE_NUM} of {PAGE_COUNT}', $engine->getFontMetrics()->getFont('DejaVu Sans', 'normal'), 8, [0.32, 0.40, 0.41]);
            $bytes = $engine->output();
        }
        $name = preg_replace('/[^A-Z0-9_-]/i', '_', $data['number']).'.pdf';

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Language' => $data['language'], 'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function record(int $company, int $id): object
    {
        return $this->read->query($company)->addSelect('p.issued_identity')->where('p.id', $id)->first() ?? abort(404);
    }

    private function output(Request $request, Company $company, int $id, ?string $date = null): array
    {
        return $this->read->payment($company, $request->user(), $this->record($company->id, $id), $date ?? now($company->timezone)->toDateString(), true);
    }

    private function assertPartyAndAccount(int $company, int $party, int $cash): void
    {
        abort_unless(DB::table('parties')->where('company_id', $company)->where('id', $party)->exists(), 404);
        abort_unless(DB::table('accounts')->where('company_id', $company)->where('id', $cash)->whereIn('kind', ['cash', 'bank'])->exists(), 404);
    }

    private function allocations(array $data): array
    {
        $map = [];
        foreach ($data['allocations'] ?? [] as $row) {
            $id = (int) $row['obligation_id'];
            if (array_key_exists($id, $map)) {
                throw ValidationException::withMessages(['allocations' => 'Select each document only once.']);
            }
            $map[$id] = $row['amount'];
        }

        return $map;
    }

    private function cashRules(): array
    {
        return ['idempotency_key' => $this->keyRules(), 'cash_account_id' => ['required', 'integer', 'min:1'],
            'date' => $this->dateRules(true), 'amount' => $this->moneyRules(),
            'method' => ['required', Rule::in(self::METHODS)], 'reference' => ['nullable', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:500']];
    }

    private function allocationRules(bool $required = false): array
    {
        return ['allocations' => [$required ? 'required' : 'nullable', 'array', 'list', $required ? 'min:1' : 'min:0', 'max:100'],
            'allocations.*' => ['required', 'array:obligation_id,amount'],
            'allocations.*.obligation_id' => ['required', 'integer', 'min:1', 'distinct'], 'allocations.*.amount' => $this->moneyRules()];
    }

    private function correctionRules(): array
    {
        return ['idempotency_key' => $this->keyRules(), 'date' => $this->dateRules(true), 'reason' => ['required', 'string', 'max:500']];
    }

    private function dateRules(bool $required = false): array
    {
        return [$required ? 'required' : 'nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'];
    }

    private function keyRules(): array
    {
        return ['required', 'string', 'regex:/\A[a-z0-9_-]{1,96}\z/'];
    }

    private function moneyRules(): array
    {
        return ['required', 'string', 'regex:/\A[0-9]{1,16}(?:\.[0-9]{1,2})?\z/'];
    }

    private function locked(Request $request, string $permission, Closure $action): mixed
    {
        $company = $request->attributes->get('company');
        try {
            return DB::transaction(function () use ($request, $permission, $action, $company): mixed {
                $this->ledger->lockCompany($company, $request->user(), $permission);

                return $action($company);
            }, 3);
        } catch (InvalidArgumentException $error) {
            throw ValidationException::withMessages(['payment' => $error->getMessage()]);
        }
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }
}
