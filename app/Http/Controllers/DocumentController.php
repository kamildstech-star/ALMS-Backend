<?php

namespace App\Http\Controllers;

use App\Domain\Documents\DocumentRead;
use App\Domain\Documents\UrduPdf;
use App\Domain\Ledger\Ledger;
use App\Domain\Ledger\LedgerConflict;
use App\Domain\Workspace\Access;
use App\Domain\Workspace\Audit;
use App\Models\Company;
use Carbon\CarbonImmutable;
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

final class DocumentController
{
    public function __construct(private readonly Ledger $ledger, private readonly DocumentRead $read) {}

    public function index(Request $request): JsonResponse
    {
        $params = $request->validate([
            'search' => ['nullable', 'string', 'max:180'], 'direction' => ['nullable', Rule::in(['ar', 'ap'])],
            'kind' => ['nullable', Rule::in(['invoice', 'bill', 'manual', 'opening'])],
            'state' => ['nullable', Rule::in(['draft', 'void', 'scheduled', 'outstanding', 'overdue', 'settled', 'reversed'])],
            'party_id' => ['nullable', 'integer', 'min:1'],
            'as_of' => $this->dateRules(), 'page' => ['sometimes', 'integer', 'between:1,1000000'], 'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        return $this->locked($request, Access::READ, function (Company $company) use ($request, $params): JsonResponse {
            $query = $this->read->query($company->id);
            $kind = $request->routeIs('documents.invoices.*') ? 'invoice' : ($request->routeIs('documents.bills.*') ? 'bill' : ($params['kind'] ?? null));
            if ($kind) {
                $query->where('o.kind', $kind);
            }
            foreach (['direction', 'party_id'] as $filter) {
                if (isset($params[$filter])) {
                    $query->where('o.'.$filter, $params[$filter]);
                }
            }
            $search = trim($params['search'] ?? '');
            if ($search !== '') {
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
                $query->where(function ($q) use ($like): void {
                    foreach (['p.name', 'o.issued_party_name', 'j.number', 'o.reference', 'o.description'] as $index => $column) {
                        $method = $index === 0 ? 'whereRaw' : 'orWhereRaw';
                        $q->{$method}("{$column} LIKE ? ESCAPE '!'", [$like]);
                    }
                });
            }
            $date = $params['as_of'] ?? now($company->timezone)->toDateString();
            $page = (int) ($params['page'] ?? 1);
            $size = (int) ($params['per_page'] ?? 20);
            $state = $params['state'] ?? null;
            if ($state === 'draft' || $state === 'void') {
                $query->where('o.status', $state);
            } elseif ($state !== null) {
                $query->where('o.status', 'posted');
            }
            $query->orderByDesc('o.business_date')->orderByDesc('o.id');
            $rows = [];
            if ($state === null || in_array($state, ['draft', 'void'], true)) {
                $total = (clone $query)->count();
                foreach ($query->forPage($page, $size)->get() as $row) {
                    $rows[] = $this->read->document($company, $request->user(), $row, $date);
                }
            } else {
                $total = 0;
                foreach ($query->cursor() as $row) {
                    $doc = $this->read->document($company, $request->user(), $row, $date);
                    if ($doc['state'] !== $state && ! ($state === 'outstanding' && $doc['state'] === 'overdue')) {
                        continue;
                    }
                    if ($total >= ($page - 1) * $size && count($rows) < $size) {
                        $rows[] = $doc;
                    }
                    $total++;
                }
            }

            return response()->json(['data' => $rows, 'as_of' => $date,
                'meta' => ['current_page' => $page, 'per_page' => $size, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $size))]])
                ->header('Cache-Control', 'private, no-store');
        });
    }

    public function show(Request $request, int $record): JsonResponse
    {
        $params = $request->validate(['as_of' => $this->dateRules()]);

        return $this->locked($request, Access::READ, fn (Company $company): JsonResponse => $this->json(
            $this->output($request, $company, $record, $params['as_of'] ?? null)
        ));
    }

    public function create(Request $request): JsonResponse
    {
        $data = $request->validate($this->draftRules() + [
            'kind' => ['required', Rule::in(['invoice', 'bill', 'manual'])],
            'direction' => ['required', Rule::in(['ar', 'ap'])],
            'idempotency_key' => $this->keyRules(),
        ]);
        $kind = $request->routeIs('documents.invoices.*') ? 'invoice' : ($request->routeIs('documents.bills.*') ? 'bill' : $data['kind']);
        if ($kind !== $data['kind']) {
            throw ValidationException::withMessages(['kind' => 'Use the matching document type.']);
        }

        return $this->locked($request, Access::DRAFT, function (Company $company) use ($request, $data): JsonResponse {
            $actor = $request->user();
            $key = $data['idempotency_key'];
            unset($data['idempotency_key']);
            ksort($data);
            $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            $previous = DB::table('document_requests')->where('company_id', $company->id)->where('actor_id', $actor->id)->where('request_key', $key)->first();
            if ($previous) {
                if ($previous->request_hash !== $hash) {
                    throw new LedgerConflict('This draft key was already used with different input.');
                }

                return $this->json($this->output($request, $company, $previous->obligation_id));
            }
            $due = $this->dueDate($company->id, (int) $data['party_id'], $data['business_date'], $data['due_date'] ?? null);
            $id = $this->ledger->draft($company, $actor, $data['party_id'], $data['direction'], $data['kind'],
                $data['business_date'], $due, $data['amount'] ?? null, $data['items'] ?? [], $data['description'] ?? null, $data['reference'] ?? null);
            DB::table('document_requests')->insert(['company_id' => $company->id, 'actor_id' => $actor->id, 'request_key' => $key, 'request_hash' => $hash, 'obligation_id' => $id]);
            Audit::record('document.draft_created', $actor, $company, $request, ['obligation_id' => $id]);

            return $this->json($this->output($request, $company, $id), 201);
        });
    }

    public function update(Request $request, int $record): JsonResponse
    {
        $data = $request->validate($this->draftRules() + ['revision' => ['required', 'integer', 'min:1'], 'kind' => ['prohibited'], 'direction' => ['prohibited']]);

        return $this->locked($request, Access::DRAFT, function (Company $company) use ($request, $record, $data): JsonResponse {
            $this->editableRecord($request, $company->id, $record);
            $due = $this->dueDate($company->id, $data['party_id'], $data['business_date'], $data['due_date'] ?? null);
            $this->ledger->editDraft($company, $request->user(), $record, (int) $data['revision'], $data['party_id'], $data['business_date'], $due,
                $data['amount'] ?? null, $data['items'] ?? [], $data['description'] ?? null, $data['reference'] ?? null);
            Audit::record('document.draft_updated', $request->user(), $company, $request, ['obligation_id' => $record]);

            return $this->json($this->output($request, $company, $record));
        });
    }

    public function void(Request $request, int $record): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1']]);

        return $this->locked($request, Access::DRAFT, function (Company $company) use ($request, $record, $data): JsonResponse {
            $this->editableRecord($request, $company->id, $record);
            $this->ledger->voidDraft($company, $request->user(), $record, (int) $data['revision']);
            Audit::record('document.draft_voided', $request->user(), $company, $request, ['obligation_id' => $record]);

            return $this->json($this->output($request, $company, $record));
        });
    }

    public function post(Request $request, int $record): JsonResponse
    {
        $data = $request->validate(['idempotency_key' => $this->keyRules(), 'revision' => ['required', 'integer', 'min:1']]);

        return $this->locked($request, Access::POST, function (Company $company) use ($request, $record, $data): JsonResponse {
            $this->editableRecord($request, $company->id, $record);
            $this->ledger->post($company, $request->user(), $data['idempotency_key'], $record, (int) $data['revision']);

            return $this->json($this->output($request, $company, $record));
        });
    }

    public function credit(Request $request, int $record): JsonResponse
    {
        $data = $request->validate($this->correctionRules() + ['amount' => ['required', 'string', 'regex:/\A[0-9]{1,16}(?:\.[0-9]{1,2})?\z/']]);

        return $this->locked($request, Access::REVERSE, function (Company $company) use ($request, $record, $data): JsonResponse {
            $this->editableRecord($request, $company->id, $record);
            $this->ledger->credit($company, $request->user(), $data['idempotency_key'], $record, $data['date'], $data['amount'], $data['reason']);

            return $this->json($this->output($request, $company, $record));
        });
    }

    public function reverse(Request $request, int $record): JsonResponse
    {
        $data = $request->validate($this->correctionRules());

        return $this->locked($request, Access::REVERSE, function (Company $company) use ($request, $record, $data): JsonResponse {
            $doc = $this->editableRecord($request, $company->id, $record);
            if ($doc->journal_entry_id === null) {
                throw new LedgerConflict('Only posted documents can be reversed.');
            }
            $this->ledger->reverse($company, $request->user(), $data['idempotency_key'], $doc->journal_entry_id, $data['date'], $data['reason']);

            return $this->json($this->output($request, $company, $record));
        });
    }

    public function reverseCredit(Request $request, int $record, int $credit): JsonResponse
    {
        $data = $request->validate($this->correctionRules());

        return $this->locked($request, Access::REVERSE, function (Company $company) use ($request, $record, $credit, $data): JsonResponse {
            $this->editableRecord($request, $company->id, $record);
            $note = DB::table('credit_notes')->where('company_id', $company->id)->where('obligation_id', $record)->where('id', $credit)->first() ?? abort(404);
            $this->ledger->reverse($company, $request->user(), $data['idempotency_key'], $note->journal_entry_id, $data['date'], $data['reason']);

            return $this->json($this->output($request, $company, $record));
        });
    }

    public function paper(Request $request, int $record): Response
    {
        $params = $request->validate(['as_of' => $this->dateRules()]);
        $data = $this->locked($request, Access::EXPORT, function (Company $company) use ($request, $record, $params): array {
            $doc = $this->record($request, $company->id, $record);
            if (! in_array($doc->kind, ['invoice', 'bill'], true) || $doc->status !== 'posted' || $doc->issued_identity === null) {
                throw new LedgerConflict('Only issued invoices and supplier bills have an issued printout.');
            }
            $data = $this->output($request, $company, $record, $params['as_of'] ?? null);
            $data['logo'] = DB::table('obligations')->where('company_id', $company->id)->where('id', $record)->value('issued_logo');
            $data['language'] = Company::query()->whereKey($company->id)->value('document_language') === 'ur' ? 'ur' : 'en';
            Audit::record('document.print_requested', $request->user(), $company, $request, ['obligation_id' => $record, 'as_of' => $data['as_of'], 'language' => $data['language']]);

            return $data;
        });
        $pdf = $request->routeIs('*.pdf');
        $html = view('documents.paper', ['doc' => $data, 'pdf' => $pdf, 'language' => $data['language']])->render();
        if (! $pdf) {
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
            $dompdf = new Dompdf($options);
            $dompdf->setPaper('A4');
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->render();
            $canvas = $dompdf->getCanvas();
            $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
            $canvas->page_text(42, 815, $data['number'].'  ·  Page {PAGE_NUM} of {PAGE_COUNT}', $font, 8, [0.32, 0.40, 0.41]);
            $bytes = $dompdf->output();
        }
        $name = preg_replace('/[^A-Z0-9_-]/i', '_', $data['number']).'.pdf';

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Language' => $data['language'], 'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function record(Request $request, int $company, int $id): object
    {
        return $this->read->query($company)->addSelect('o.issued_identity')->where('o.id', $id)
            ->when($request->routeIs('documents.invoices.*'), fn ($q) => $q->where('o.kind', 'invoice'))
            ->when($request->routeIs('documents.bills.*'), fn ($q) => $q->where('o.kind', 'bill'))->first() ?? abort(404);
    }

    private function editableRecord(Request $request, int $company, int $id): object
    {
        $row = $this->record($request, $company, $id);
        if ($row->kind === 'opening') {
            throw new LedgerConflict('Brought-forward balances require a separate opening correction workflow.');
        }

        return $row;
    }

    private function output(Request $request, Company $company, int $id, ?string $asOf = null): array
    {
        return $this->read->document($company, $request->user(), $this->record($request, $company->id, $id), $asOf ?? now($company->timezone)->toDateString(), true);
    }

    private function dueDate(int $company, int $party, string $date, ?string $due): string
    {
        $terms = DB::table('parties')->where('company_id', $company)->where('id', $party)->value('due_terms_days');
        if ($terms === null) {
            abort(404);
        }
        $due ??= CarbonImmutable::createFromFormat('!Y-m-d', $date)->addDays((int) $terms)->toDateString();
        if ($due < $date || $due > '9999-12-31') {
            throw ValidationException::withMessages(['due_date' => 'Due date must be on or after the document date.']);
        }

        return $due;
    }

    private function draftRules(): array
    {
        return [
            'party_id' => ['required', 'integer', 'min:1'],
            'business_date' => array_replace($this->dateRules(), [0 => 'required']),
            'due_date' => $this->dateRules(),
            'reference' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'amount' => ['nullable', 'string', 'regex:/\A[0-9]{1,16}(?:\.[0-9]{1,2})?\z/'],
            'items' => ['nullable', 'array', 'list', 'max:100'],
            'items.*' => ['required', 'array:description,quantity,unit_price,discount'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/'],
            'items.*.unit_price' => ['required', 'string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/'],
            'items.*.discount' => ['nullable', 'string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/'],
            'tax' => ['prohibited'], 'tax_rate' => ['prohibited'], 'tax_amount' => ['prohibited'],
        ];
    }

    private function dateRules(): array
    {
        return ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'];
    }

    private function keyRules(): array
    {
        return ['required', 'string', 'regex:/\A[a-z0-9_-]{1,96}\z/'];
    }

    private function correctionRules(): array
    {
        return ['idempotency_key' => $this->keyRules(), 'date' => array_replace($this->dateRules(), [0 => 'required']), 'reason' => ['required', 'string', 'max:500']];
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
            throw ValidationException::withMessages(['document' => $error->getMessage()]);
        }
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }
}
