<?php

namespace Tests\Feature;

use App\Domain\Ledger\Ledger;
use App\Domain\Reporting\ReportExport;
use App\Domain\Workspace\Access;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class FinancialReportsTest extends TestCase
{
    use DatabaseTransactions;

    private array $exportIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost']]);
        $this->withHeader('Origin', 'http://localhost');
    }

    protected function tearDown(): void
    {
        foreach (DB::table('report_exports')->whereIn('id', $this->exportIds)->get() as $row) {
            $path = ReportExport::path($row->id, $row->format);
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    private function workspace(): array
    {
        $company = Company::create(['display_name' => 'Fictional reporting company']);
        $owner = User::factory()->create(['email' => Str::uuid().'@example.test']);
        $company->users()->attach($owner);
        Access::inCompany($company, function () use ($owner): void {
            Access::seedRoles();
            $owner->assignRole('owner');
        });
        $party = DB::table('parties')->insertGetId(['company_id' => $company->id, 'name' => '=FICTIONAL()', 'customer' => true, 'supplier' => true]);
        $bank = DB::table('accounts')->insertGetId(['company_id' => $company->id, 'code' => 'BANK', 'name' => 'Fixture bank', 'kind' => 'bank']);

        return [$company, $owner, $party, $bank];
    }

    private function member(Company $company, string $role): User
    {
        $member = User::factory()->create();
        $company->users()->attach($member);
        Access::inCompany($company, fn () => $member->assignRole($role));

        return $member;
    }

    private function doc(Ledger $ledger, Company $company, User $owner, int $party, string $direction, string $amount, string $key, string $date = '2020-01-01', string $due = '2020-01-01', string $kind = 'manual'): int
    {
        $id = $ledger->draft($company, $owner, $party, $direction, $kind, $date, $due, $amount, reference: '=TEST()');
        $ledger->post($company, $owner, $key, $id);

        return $id;
    }

    public function test_reports_reconcile_dated_obligations_advances_and_cash_events(): void
    {
        [$company, $owner, $party, $bank] = $this->workspace();
        $ledger = new Ledger;
        $ar = $this->doc($ledger, $company, $owner, $party, 'ar', '100000', 'invoice');
        $ap = $this->doc($ledger, $company, $owner, $party, 'ap', '80000', 'bill');
        $this->doc($ledger, $company, $owner, $party, 'ar', '30000', 'opening', kind: 'opening');
        $ledger->openingCash($company, $owner, 'opening-bank', $bank, '2020-01-01', '70000');
        $receipt = $ledger->payment($company, $owner, 'receipt', $party, 'ar', $bank, '2020-01-02', '120000', [$ar => '100000']);
        $paymentId = DB::table('payments')->where('company_id', $company->id)->where('journal_entry_id', $receipt)->value('id');
        $ledger->payment($company, $owner, 'supplier-pay', $party, 'ap', $bank, '2020-01-03', '30000', [$ap => '30000']);
        $second = $this->doc($ledger, $company, $owner, $party, 'ar', '50000', 'second', '2020-01-03', '2020-02-01');
        $alloc = $ledger->allocateAdvance($company, $owner, 'apply', $paymentId, '2020-01-04', [$second => '20000']);
        $ledger->reverse($company, $owner, 'undo', $alloc, '2020-01-05', 'Incorrect allocation');
        $ledger->refund($company, $owner, 'refund', $paymentId, $bank, '2020-01-06', '10000');
        $ledger->draft($company, $owner, $party, 'ar', 'manual', '2020-01-06', '2020-01-06', '999999');

        $this->actingAs($owner, 'web')->withSession(['company_id' => $company->id]);
        $cutoff = '?to=2020-01-04';
        $this->getJson('/api/v1/reports/receivables'.$cutoff)->assertOk()->assertJsonPath('data.totals.Outstanding', '60000.00');
        $this->getJson('/api/v1/reports/payables-detail'.$cutoff)->assertOk()->assertJsonPath('data.data.0.outstanding', '50000.00');
        $this->getJson('/api/v1/reports/receivables-detail'.$cutoff.'&status=outstanding&per_page=1')->assertOk()->assertJsonPath('data.meta.total', 2)
            ->assertJsonPath('data.totals.Outstanding', '60000.00');
        $this->getJson('/api/v1/reports/aging'.$cutoff)->assertOk()->assertJsonPath('data.totals.AR Outstanding', '60000.00')
            ->assertJsonPath('data.totals.AP Outstanding', '50000.00')->assertJsonPath('data.totals.AR Brought forward (unknown age)', '30000.00');
        $period = '?from=2020-01-02&to=2020-01-06';
        $this->getJson('/api/v1/reports/payments'.$period.'&account_id='.$bank)->assertOk()
            ->assertJsonPath('data.meta.total', 3)->assertJsonPath('data.totals.Net receipts', '120000.00')->assertJsonPath('data.totals.Net payments', '30000.00')
            ->assertJsonPath('data.totals.Net customer refunds', '10000.00')->assertJsonPath('data.totals.Cash in', '120000.00')->assertJsonPath('data.totals.Cash out', '40000.00');
        $this->getJson('/api/v1/reports/cash-flow?from=2020-01-01&to=2020-01-06')->assertOk()->assertJsonPath('data.totals.Cash seed', '70000.00');
        $this->getJson('/api/v1/reports/cash-ledger'.$period.'&account_id='.$bank)->assertOk()
            ->assertJsonPath('data.totals.Cash / bank Opening', '70000.00')->assertJsonPath('data.totals.Cash / bank Closing', '150000.00');
        $this->getJson('/api/v1/reports/party-statement'.$period.'&party_id='.$party.'&status=ar')->assertOk()
            ->assertJsonPath('data.totals.Receivable Opening', '130000.00')->assertJsonPath('data.totals.Receivable Closing', '80000.00');
        $journal = $this->getJson('/api/v1/reports/journal'.$period.'&account_id='.$bank)->assertOk()->json('data');
        $this->assertSame($journal['totals']['Debit'], $journal['totals']['Credit']);
        $r = $this->getJson('/api/v1/reports/reconciliation?to=2020-01-06')->assertOk()->json('data.data');
        $this->assertCount(5, $r);
        $this->assertSame(['80000.00', '50000.00', '10000.00', '0.00'], array_column(array_slice($r, 0, 4), 'subledger'));
        $this->assertSame(array_fill(0, 5, '0.00'), array_column($r, 'difference'));
        // Direct modification only in this rolled-back test to prove independent discrepancy detection.
        $line = DB::table('journal_entry_lines')->where('company_id', $company->id)->where('journal_entry_id', $receipt)->where('side', 'credit')->first();
        DB::table('journal_entry_lines')->where('id', $line->id)->update(['amount' => bcadd((string) $line->amount, '1', 2)]);
        $r = $this->getJson('/api/v1/reports/reconciliation?to=2020-01-06')->assertOk()->json('data.data');
        $this->assertContains('discrepancy', array_column($r, 'status'));
        $this->assertSame('discrepancy', $r[4]['status']);
    }

    public function test_full_snapshot_csv_xlsx_pdf_print_and_authorized_downloads(): void
    {
        [$company, $owner, $party, $bank] = $this->workspace();
        [$foreignCompany, $foreign, $foreignParty] = $this->workspace();
        $ledger = new Ledger;
        for ($i = 0; $i < 505; $i++) {
            $this->doc($ledger, $company, $owner, $party, 'ar', '1.01', 'row-'.$i);
        }
        $this->doc($ledger, $foreignCompany, $foreign, $foreignParty, 'ar', '99999', 'foreign');
        $this->actingAs($owner, 'web')->withSession(['company_id' => $company->id]);
        $path = '/api/v1/reports/receivables-detail?to=2020-01-01&per_page=1';
        $preview = $this->getJson($path)->assertOk()->assertJsonPath('data.meta.total', 505)->assertJsonCount(1, 'data.data')->assertJsonPath('data.totals.Outstanding', '510.05')->json('data');
        $f = ['report' => 'receivables-detail', 'to' => '2020-01-01', 'snapshot_hash' => $preview['snapshot_hash']];
        $ids = [];
        foreach (['csv', 'xlsx', 'pdf'] as $format) {
            $export = $this->postJson('/api/v1/exports', $f + ['format' => $format])->assertCreated()
                ->assertJsonPath('data.row_count', 505)->assertJsonPath('data.totals.Outstanding', '510.05')->json('data');
            $id = $export['id'];
            $ids[] = $id;
            $this->exportIds[] = $id;
            $this->getJson('/api/v1/exports/'.$id)->assertOk()->assertJsonPath('data.snapshot_hash', $preview['snapshot_hash']);
            $reply = $this->get('/api/v1/exports/'.$id.'/download')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
            $file = $reply->baseResponse->getFile()->getPathname();
            $content = file_get_contents($file);
            if (getenv('ALMS_REPORT_FIXTURE_PATH')) {
                file_put_contents(getenv('ALMS_REPORT_FIXTURE_PATH').'.'.$format, $content);
            }
            if ($format === 'csv') {
                $this->assertSame(505, substr_count($content, "'=TEST()"));
                $this->assertSame(505, substr_count($content, "'=FICTIONAL()"));
                $this->assertStringContainsString('510.05', $content);
            } elseif ($format === 'xlsx') {
                $book = IOFactory::createReader('Xlsx')->load($file);
                $sheet = $book->getActiveSheet();
                $found = 0;
                foreach ($sheet->getRowIterator() as $row) {
                    $cell = $sheet->getCell('A'.$row->getRowIndex());
                    if ((string) $cell->getValue() === '=FICTIONAL()') {
                        $this->assertContains($cell->getDataType(), ['s', 'inlineStr']);
                        $found++;
                    }
                }
                $this->assertSame(505, $found);
                $book->disconnectWorksheets();
            } else {
                $this->assertStringStartsWith('%PDF-', $content);
                $this->assertGreaterThan(1, preg_match_all('/\/Type\s*\/Page\b/', $content));
            }

        }
        $this->get('/api/v1/reports/receivables-detail/print?to=2020-01-01&snapshot_hash='.$preview['snapshot_hash'])->assertOk()->assertSee('510.05')->assertSee('505 rows');
        $this->doc($ledger, $company, $owner, $party, 'ar', '1.00', 'new-post');
        $this->postJson('/api/v1/exports', $f + ['format' => 'csv'])->assertConflict();
        // Old immutable export still has the original row count and totals.
        $this->getJson('/api/v1/exports/'.$ids[0])->assertOk()->assertJsonPath('data.row_count', 505);
        $this->getJson('/api/v1/reports/receivables?to=2020-01-01&party_id='.$foreignParty)->assertNotFound();
        $this->actingAs($foreign, 'web')->withSession(['company_id' => $foreignCompany->id]);
        $this->get('/api/v1/exports/'.$ids[0].'/download')->assertNotFound();
        $accountant = $this->member($company, 'accountant');
        $this->actingAs($accountant, 'web')->withSession(['company_id' => $company->id]);
        $this->get('/api/v1/exports/'.$ids[0].'/download')->assertNotFound();
        $this->getJson('/api/v1/reports/audit?from=2020-01-01&to=2026-12-31')->assertForbidden();
        $viewer = $this->member($company, 'viewer');
        $this->actingAs($viewer, 'web')->withSession(['company_id' => $company->id]);
        $this->getJson($path)->assertOk();
        $this->postJson('/api/v1/exports', ['report' => 'receivables', 'format' => 'csv', 'to' => '2020-01-01'])->assertForbidden();
        $this->get('/api/v1/reports/receivables/print?to=2020-01-01')->assertForbidden();
        $this->get('/api/v1/exports/'.$ids[0].'/download')->assertForbidden();
        $this->actingAs($owner, 'web')->withSession(['company_id' => $company->id]);
        DB::table('report_exports')->where('id', $ids[0])->update(['expires_at' => now()->subMinute()]);
        $this->getJson('/api/v1/exports/'.$ids[0])->assertNotFound();
        $this->artisan('alms:exports:prune')->assertSuccessful();
        $this->assertFileDoesNotExist(ReportExport::path($ids[0], 'csv'));
    }

    public function test_audit_and_contextual_filters(): void
    {
        [$company, $owner, $party] = $this->workspace();
        [$foreignCompany, $foreign] = $this->workspace();
        foreach ([[$company, $owner], [$foreignCompany, $foreign]] as [$c, $o]) {
            DB::table('audit_logs')->insert(['company_id' => $c->id, 'actor_id' => $o->id, 'created_at' => '2020-01-01 20:00:00', 'event' => 'directory.created',
                'metadata' => json_encode(['record_id' => $party, 'password' => 'fictional-private-ignored'], JSON_THROW_ON_ERROR)]);
        }
        $this->actingAs($owner, 'web')->withSession(['company_id' => $company->id]);
        $this->getJson('/api/v1/reports/audit?from=2020-01-02&to=2020-01-02&status=directory.created')->assertOk()
            ->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.data.0.date', '2020-01-02 01:00:00')->assertDontSee('fictional-private-ignored');
        $this->getJson('/api/v1/reports/party-statement?from=2020-01-01&to=2020-01-02')->assertUnprocessable();
        $this->getJson('/api/v1/reports/reconciliation?from=2020-01-01&to=2020-01-02')->assertUnprocessable();
        $this->getJson('/api/v1/reports/payments?from=2020-01-03&to=2020-01-02')->assertUnprocessable();
        $this->getJson('/api/v1/report-options?entity=parties&search=%3DFICTIONAL')->assertOk()->assertJsonPath('data.0.id', $party);
    }
}
