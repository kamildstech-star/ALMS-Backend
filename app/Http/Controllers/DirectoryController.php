<?php

namespace App\Http\Controllers;

use App\Domain\Directory\Statements;
use App\Domain\Ledger\Ledger;
use App\Domain\Ledger\LedgerConflict;
use App\Domain\Reporting\StatementExport;
use App\Domain\Workspace\Access;
use App\Domain\Workspace\Audit;
use App\Http\Resources\ApiPage;
use App\Models\Company;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class DirectoryController
{
    public function __construct(private readonly Ledger $ledger, private readonly Statements $statements) {}

    public function index(Request $request): JsonResponse
    {
        $entity = $this->entity($request);
        $params = $request->validate([
            'search' => ['nullable', 'string', 'max:180'],
            'status' => ['nullable', Rule::in(['active', 'archived', 'all'])],
            'type' => ['nullable', Rule::in($entity === 'parties' ? ['customer', 'supplier', 'both'] : ['cash', 'bank'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        return $this->locked($request, Access::READ, function (Company $company) use ($entity, $params): JsonResponse {
            $query = $this->records($entity, $company->id);
            $search = trim($params['search'] ?? '');
            if ($search !== '') {
                // Escape wildcard characters so search is a literal substring.
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
                $query->where(function (Builder $q) use ($entity, $like): void {
                    $q->whereRaw("name LIKE ? ESCAPE '!'", [$like]);
                    foreach ($entity === 'parties' ? ['email', 'phone'] : ['code'] as $column) {
                        $q->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$like]);
                    }
                });
            }
            match ($params['status'] ?? 'active') {
                'active' => $query->whereNull('archived_at'),
                'archived' => $query->whereNotNull('archived_at'),
                default => null,
            };
            $type = $params['type'] ?? null;
            if ($type !== null) {
                if ($entity === 'accounts') {
                    $query->where('kind', $type);
                } elseif ($type === 'both') {
                    $query->where('customer', true)->where('supplier', true);
                } else {
                    $query->where($type, true);
                }
            }
            $page = $query->orderBy('name')->orderBy('id')->paginate((int) ($params['per_page'] ?? 20));
            $date = $this->today($company);
            $balances = $this->statements->balancesForPage($company->id, $entity, $page->getCollection()->pluck('id')->all(), $date);
            $page->through(fn (object $row) => $this->payload($entity, $company, $row, $date, $balances[$row->id]));

            return ApiPage::response($page)->header('Cache-Control', 'private, no-store');
        });
    }

    public function show(Request $request, int $record): JsonResponse
    {
        $entity = $this->entity($request);
        $params = $request->validate(['invoice_page' => ['sometimes', 'integer', 'min:1'], 'payment_page' => ['sometimes', 'integer', 'min:1']]);

        return $this->locked($request, Access::READ, function (Company $company) use ($entity, $record, $params): JsonResponse {
            $payload = $this->payload($entity, $company, $this->record($entity, $company->id, $record), $this->today($company));
            if ($entity === 'parties') {
                $docs = DB::table('obligations as o')->leftJoin('journal_entries as j', function ($join): void {
                    $join->on('j.id', '=', 'o.journal_entry_id')->on('j.company_id', '=', 'o.company_id');
                })->leftJoin('journal_entries as r', function ($join): void {
                    $join->on('r.reverses_id', '=', 'j.id')->on('r.company_id', '=', 'j.company_id');
                })->where('o.company_id', $company->id)->where('o.party_id', $record)->whereIn('o.kind', ['invoice', 'bill', 'manual', 'opening'])
                    ->select('o.id', 'o.kind', 'o.direction', 'o.status', 'o.business_date', 'o.due_date', 'o.amount', 'j.number', 'r.business_date as reversed_on')
                    ->orderByDesc('o.business_date')->orderByDesc('o.id')->paginate(20, ['*'], 'invoice_page', (int) ($params['invoice_page'] ?? 1));
                $payments = DB::table('payments as p')->join('journal_entries as j', function ($join): void {
                    $join->on('j.id', '=', 'p.journal_entry_id')->on('j.company_id', '=', 'p.company_id');
                })->leftJoin('journal_entries as r', function ($join): void {
                    $join->on('r.reverses_id', '=', 'j.id')->on('r.company_id', '=', 'j.company_id');
                })->where('p.company_id', $company->id)->where('p.party_id', $record)
                    ->select('p.id', 'p.direction', 'p.amount', 'j.number', 'j.business_date', 'j.operation', 'r.business_date as reversed_on')
                    ->orderByDesc('j.business_date')->orderByDesc('j.sequence')->paginate(20, ['*'], 'payment_page', (int) ($params['payment_page'] ?? 1));
                $payload['documents'] = $this->historyPage($docs);
                $payload['payments'] = $this->historyPage($payments);
            }

            return $this->json($payload);
        });
    }

    public function create(Request $request): JsonResponse
    {
        $entity = $this->entity($request);
        $data = $request->validate($this->rules($entity) + [
            'idempotency_key' => ['required', 'string', 'regex:/\A[a-z0-9_-]{1,96}\z/'],
            'opening_ar' => ['prohibited_unless:customer,1,true', 'nullable', 'string', 'regex:/\A[0-9]{1,16}(?:\.[0-9]{1,2})?\z/'],
            'opening_ap' => ['prohibited_unless:supplier,1,true', 'nullable', 'string', 'regex:/\A[0-9]{1,16}(?:\.[0-9]{1,2})?\z/'],
            'opening_cash' => ['nullable', 'string', 'regex:/\A[0-9]{1,16}(?:\.[0-9]{1,2})?\z/'],
            'opening_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
        ]);
        $this->validateType($entity, $data);
        $openings = [];
        foreach (['opening_ar', 'opening_ap', 'opening_cash'] as $field) {
            if (isset($data[$field]) && bccomp($data[$field], '0', 2) > 0) {
                if (($entity === 'parties') !== ($field !== 'opening_cash')) {
                    throw ValidationException::withMessages([$field => 'Not valid for this record type.']);
                }
                $openings[$field] = bcadd($data[$field], '0', 2);
            }
        }
        if (($openings !== []) !== isset($data['opening_date'])) {
            throw ValidationException::withMessages(['opening_date' => 'Supply the effective date only when posting an opening amount.']);
        }
        $key = $data['idempotency_key'];
        unset($data['idempotency_key'], $data['opening_ar'], $data['opening_ap'], $data['opening_cash']);
        $date = $data['opening_date'] ?? null;
        unset($data['opening_date']);
        $data = $this->fields($entity, $data);
        ksort($data);
        $hash = hash('sha256', json_encode([$entity, $data, $openings, $date], JSON_THROW_ON_ERROR));

        return $this->locked($request, $openings !== [] ? Access::POST : Access::DRAFT, function (Company $company) use ($request, $entity, $data, $openings, $date, $key, $hash): JsonResponse {
            $actor = $request->user();
            $query = DB::table('directory_requests')->where('company_id', $company->id)->where('actor_id', $actor->id)->where('request_key', $key);
            $replay = $query->first();
            if ($replay !== null) {
                if ($replay->request_hash !== $hash) {
                    throw new LedgerConflict('Idempotency key was already used with different input.');
                }

                return $this->json($this->payload($entity, $company, $this->record($entity, $company->id, $replay->result_id), $this->today($company)));
            }
            $this->uniqueCode($entity, $company->id, $data);
            $id = DB::table($entity)->insertGetId($data + ['company_id' => $company->id, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($openings as $field => $amount) {
                $postingKey = hash('sha256', 'directory:'.$entity.':'.$actor->id.':'.$key.':'.$field);
                if ($field === 'opening_cash') {
                    $this->ledger->openingCash($company, $actor, $postingKey, $id, $date, $amount);
                } else {
                    $direction = $field === 'opening_ar' ? 'ar' : 'ap';
                    // Cutover date is not an assertion about historic invoice due dates.
                    $doc = $this->ledger->draft($company, $actor, $id, $direction, 'opening', $date, $date, $amount, description: 'Brought-forward balance');
                    $this->ledger->post($company, $actor, $postingKey, $doc);
                }
            }
            DB::table('directory_requests')->insert(['company_id' => $company->id, 'actor_id' => $actor->id,
                'request_key' => $key, 'request_hash' => $hash, 'entity' => $entity, 'result_id' => $id]);
            Audit::record('directory.created', $actor, $company, $request, ['entity' => $entity, 'record_id' => $id]);

            return $this->json($this->payload($entity, $company, $this->record($entity, $company->id, $id), $this->today($company)), 201);
        });
    }

    public function update(Request $request, int $record): JsonResponse
    {
        $entity = $this->entity($request);
        $data = $request->validate($this->rules($entity) + [
            'opening_ar' => ['prohibited'], 'opening_ap' => ['prohibited'], 'opening_cash' => ['prohibited'], 'opening_date' => ['prohibited'],
        ]);
        $this->validateType($entity, $data);
        $data = $this->fields($entity, $data);

        return $this->locked($request, Access::DRAFT, function (Company $company) use ($request, $entity, $record, $data): JsonResponse {
            $current = $this->record($entity, $company->id, $record);
            if ($entity === 'parties') {
                $removed = [];
                if ($current->customer && ! $data['customer']) {
                    $removed[] = 'ar';
                }
                if ($current->supplier && ! $data['supplier']) {
                    $removed[] = 'ap';
                }
                if ($removed !== []) {
                    abort_unless($request->user()->can(Access::POST), 403);
                    $this->guardParty($company, $record, $removed);
                }
            } elseif ($current->kind !== $data['kind']) {
                throw ValidationException::withMessages(['kind' => 'Account type is fixed after creation.']);
            }
            $this->uniqueCode($entity, $company->id, $data, $record);
            $this->records($entity, $company->id)->where('id', $record)->update($data + ['updated_at' => now()]);
            Audit::record('directory.updated', $request->user(), $company, $request, ['entity' => $entity, 'record_id' => $record]);

            return $this->json($this->payload($entity, $company, $this->record($entity, $company->id, $record), $this->today($company)));
        });
    }

    public function status(Request $request, int $record): JsonResponse
    {
        $entity = $this->entity($request);
        $data = $request->validate(['archived' => ['required', 'boolean']]);

        return $this->locked($request, Access::POST, function (Company $company) use ($request, $entity, $record, $data): JsonResponse {
            $row = $this->record($entity, $company->id, $record);
            $archive = (bool) $data['archived'];
            if ($archive !== ($row->archived_at !== null)) {
                if ($archive) {
                    if ($entity === 'parties') {
                        $this->guardParty($company, $record, ['ar', 'ap']);
                    } else {
                        $this->statements->assertSettled($company->id, $entity, $record, $this->today($company), ['cash']);
                    }
                }
                $this->records($entity, $company->id)->where('id', $record)->update(['archived_at' => $archive ? now() : null, 'updated_at' => now()]);
                Audit::record($archive ? 'directory.archived' : 'directory.restored', $request->user(), $company, $request, ['entity' => $entity, 'record_id' => $record]);
            }

            return $this->json($this->payload($entity, $company, $this->record($entity, $company->id, $record), $this->today($company)));
        });
    }

    private function statementParams(Request $request, string $entity): array
    {
        $date = ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'];

        return $request->validate(['as_of' => $date, 'from' => $date,
            'bucket' => ['nullable', Rule::in($entity === 'parties' ? Statements::PARTY_KINDS : ['cash'])],
            'page' => ['sometimes', 'integer', 'between:1,1000000'], 'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'format' => ['nullable', Rule::in(['csv', 'pdf', 'xlsx'])]]);
    }

    private function statementDate(Company $company, array $data): string
    {
        $to = $data['as_of'] ?? $this->today($company);
        if (isset($data['from']) && $data['from'] > $to) {
            throw ValidationException::withMessages(['from' => 'Choose a start date on or before the cutoff.']);
        }

        return $to;
    }

    public function statement(Request $request, int $record): JsonResponse
    {
        $entity = $this->entity($request);
        $data = $this->statementParams($request, $entity);

        return $this->locked($request, Access::READ, function (Company $company) use ($entity, $record, $data): JsonResponse {
            $this->record($entity, $company->id, $record);
            $date = $this->statementDate($company, $data);
            $page = (int) ($data['page'] ?? 1);
            $size = (int) ($data['per_page'] ?? 20);
            $window = $this->statements->window($company->id, $entity, $record, $data['from'] ?? null, $date, $data['bucket'] ?? null, ($page - 1) * $size, $size);
            $window['meta'] = ['current_page' => $page, 'per_page' => $size, 'total' => $window['total'], 'last_page' => max(1, (int) ceil($window['total'] / $size))];

            return response()->json($window)->header('Cache-Control', 'private, no-store');
        });
    }

    public function export(Request $request, int $record): Response
    {
        $entity = $this->entity($request);
        $data = $this->statementParams($request, $entity);
        $format = $data['format'] ?? 'csv';
        // Existing CSV consumer can still request all history without a start.
        $snapshot = $this->locked($request, Access::EXPORT, function (Company $company) use ($request, $entity, $record, $data, $format): array {
            $row = $this->record($entity, $company->id, $record);
            $date = $this->statementDate($company, $data);
            $limit = match ($format) {
                'pdf' => 1000, 'xlsx' => 10000, default => 0
            };
            $window = $this->statements->window($company->id, $entity, $record, $data['from'] ?? null, $date, $data['bucket'] ?? null, 0, $limit);
            if ($format !== 'csv' && $window['total'] > $limit) {
                throw ValidationException::withMessages(['from' => 'This export is too large for a single download. Choose a shorter date range.']);
            }
            Audit::record('directory.statement_exported', $request->user(), $company, $request, ['entity' => $entity, 'record_id' => $record, 'from' => $window['from'], 'as_of' => $date, 'bucket' => $window['bucket'], 'format' => $format]);

            $snapshot = $window + ['company' => $company->display_name, 'name' => $row->name, 'currency' => $company->currency,
                'timezone' => $company->timezone, 'generated' => now()->utc()->format('Y-m-d H:i:s').' UTC'];
            if ($format === 'csv') {
                $snapshot['stream'] = StatementExport::csv($snapshot, $this->statements->rows($company->id, $entity, $record, $date));
            }

            return $snapshot;
        });

        return StatementExport::download($snapshot, "{$entity}-{$record}-{$snapshot['as_of']}", $format);
    }

    private function guardParty(Company $company, int $id, array $directions): void
    {
        if (DB::table('obligations')->where('company_id', $company->id)->where('party_id', $id)
            ->where('status', 'draft')->whereIn('direction', $directions)->exists()) {
            throw new LedgerConflict('Void or post relevant drafts first.');
        }
        $buckets = [];
        foreach ($directions as $direction) {
            $buckets[] = $direction;
            $buckets[] = $direction === 'ar' ? 'customer_advance' : 'supplier_advance';
        }
        $this->statements->assertSettled($company->id, 'parties', $id, $this->today($company), $buckets);
    }

    private function locked(Request $request, string $permission, Closure $action): mixed
    {
        $company = $request->attributes->get('company');

        return DB::transaction(function () use ($request, $permission, $action, $company): mixed {
            $this->ledger->lockCompany($company, $request->user(), $permission);

            return $action($company);
        }, 3);
    }

    private function entity(Request $request): string
    {
        return $request->routeIs('directory.parties.*') ? 'parties' : 'accounts';
    }

    private function records(string $entity, int $company): Builder
    {
        return DB::table($entity)->where('company_id', $company)
            ->when($entity === 'accounts', fn (Builder $q) => $q->whereIn('kind', ['cash', 'bank']));
    }

    private function record(string $entity, int $company, int $id): object
    {
        return $this->records($entity, $company)->where('id', $id)->first() ?? abort(404);
    }

    private function today(Company $company): string
    {
        return now($company->timezone)->toDateString();
    }

    private function payload(string $entity, Company $company, object $row, string $date, ?array $balances = null): array
    {
        $data = (array) $row;
        unset($data['company_id']);
        if ($entity === 'parties') {
            $data['customer'] = (bool) $data['customer'];
            $data['supplier'] = (bool) $data['supplier'];
        }
        $data['balances'] = $balances ?? $this->statements->balances($company->id, $entity, $row->id, $date);
        $data['as_of'] = $date;

        return $data;
    }

    private function rules(string $entity): array
    {
        $common = ['name' => ['required', 'string', 'max:180'], 'notes' => ['nullable', 'string', 'max:4000']];

        return $entity === 'parties' ? $common + [
            'customer' => ['required', 'boolean'], 'supplier' => ['required', 'boolean'],
            'email' => ['nullable', 'email', 'max:254'], 'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:1200'], 'due_terms_days' => ['required', 'integer', 'between:0,365'],
        ] : $common + ['code' => ['required', 'string', 'max:40', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/'], 'kind' => ['required', Rule::in(['cash', 'bank'])]];
    }

    private function validateType(string $entity, array $data): void
    {
        if ($entity === 'parties' && ! $data['customer'] && ! $data['supplier']) {
            throw ValidationException::withMessages(['customer' => 'Select customer, supplier, or both.']);
        }
        if ($entity === 'accounts' && str_starts_with(strtolower($data['code']), 'system_')) {
            throw ValidationException::withMessages(['code' => 'This account code prefix is reserved.']);
        }
    }

    private function fields(string $entity, array $data): array
    {
        $data['notes'] ??= null;
        if ($entity === 'parties') {
            foreach (['email', 'phone', 'address'] as $field) {
                $data[$field] ??= null;
            }
            $data['customer'] = (bool) $data['customer'];
            $data['supplier'] = (bool) $data['supplier'];
            $data['due_terms_days'] = (int) $data['due_terms_days'];
        } else {
            $data['code'] = strtolower($data['code']);
        }

        return $data;
    }

    private function uniqueCode(string $entity, int $company, array $data, ?int $ignore = null): void
    {
        if ($entity === 'accounts' && DB::table('accounts')->where('company_id', $company)->where('code', $data['code'])
            ->when($ignore !== null, fn (Builder $q) => $q->where('id', '<>', $ignore))->exists()) {
            throw ValidationException::withMessages(['code' => 'This account code is already in use.']);
        }
    }

    private function historyPage(object $page): array
    {
        return ['data' => array_map(function (object $row): array {
            $data = (array) $row;
            $data['amount'] = bcadd((string) $row->amount, '0', 2);

            return $data;
        }, $page->items()), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()];
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }
}
