<?php

namespace Tests\Feature;

use App\Domain\Ledger\Ledger;
use App\Domain\Workspace\Access;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class ReportingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost']]);
        $this->withHeader('Origin', 'http://localhost');
    }

    private function workspace(): array
    {
        $company = Company::create(['display_name' => 'Fictional reports workspace']);
        $owner = User::factory()->create(['email' => Str::uuid().'@example.test']);
        $company->users()->attach($owner);
        Access::inCompany($company, static function () use ($owner): void {
            Access::seedRoles();
            $owner->assignRole('owner');
        });
        $party = DB::table('parties')->insertGetId(['company_id' => $company->id, 'name' => 'Fictional dual party', 'customer' => true, 'supplier' => true]);
        $bank = DB::table('accounts')->insertGetId(['company_id' => $company->id, 'code' => 'BANK', 'name' => 'Fictional bank', 'kind' => 'bank']);

        return [$company, $owner, $party, $bank];
    }

    public function test_date_window_aging_cash_openings_drilldown_exports_and_access(): void
    {
        [$company, $owner, $party, $bank] = $this->workspace();
        $ledger = new Ledger;
        foreach (['ar' => '30000', 'ap' => '20000'] as $direction => $amount) {
            $id = $ledger->draft($company, $owner, $party, $direction, 'opening', '2020-12-01', '2020-12-01', $amount);
            $ledger->post($company, $owner, 'opening-'.$direction, $id);
        }
        $ledger->openingCash($company, $owner, 'seed', $bank, '2020-12-01', '70000');
        $invoice = $ledger->draft($company, $owner, $party, 'ar', 'invoice', '2020-12-05', '2020-12-10', items: [['description' => 'Fictional service', 'quantity' => '1', 'unit_price' => '100000']]);
        $ledger->post($company, $owner, 'invoice', $invoice);
        $journal = $ledger->payment($company, $owner, 'receipt', $party, 'ar', $bank, '2021-01-10', '40000', [$invoice => '40000'], '=UNSAFE()', 'cash', 'Fictional receipt');
        $ledger->credit($company, $owner, 'credit', $invoice, '2021-01-11', '10000', 'Commercial discount');
        $second = $ledger->draft($company, $owner, $party, 'ar', 'manual', '2021-01-11', '2021-01-11', '15000', reference: 'REF-2');
        $ledger->post($company, $owner, 'later', $second);
        $ledger->draft($company, $owner, $party, 'ar', 'manual', '2021-01-10', '2021-01-10', '99999');

        // A separate company must never appear on this dashboard.
        [$other, $foreign, $foreignParty, $foreignBank] = $this->workspace();
        $ledger->openingCash($other, $foreign, 'foreign-cash', $foreignBank, '2020-12-01', '888888');
        $this->actingAs($owner, 'web')->withSession(['company_id' => $company->id]);
        $url = '/api/v1/dashboard?from=2021-01-10&to=2021-01-11';
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.totals.ar', '95000.00')->assertJsonPath('data.totals.ap', '20000.00')
            ->assertJsonPath('data.totals.cash', '110000.00')->assertJsonPath('data.totals.opening_cash', '70000.00')
            ->assertJsonPath('data.totals.received', '40000.00')->assertJsonPath('data.totals.cash_seed', '0.00')
            ->assertJsonPath('data.totals.cash_in', '40000.00')->assertJsonPath('data.aging.ar.31_60', '50000.00')
            ->assertJsonPath('data.aging.ar.not_due', '15000.00')->assertJsonPath('data.aging.ar.brought_forward', '30000.00')
            ->assertJsonPath('data.aging.ap.brought_forward', '20000.00')->assertJsonPath('data.aging_difference.ar', '0.00')
            ->assertJsonPath('data.aging_difference.ap', '0.00')->assertJsonPath('data.chart.0.in', '40000.00')
            ->assertJsonPath('data.chart.1.in', '0.00')->assertJsonPath('data.top.ar.0.id', $party)
            ->assertJsonPath('data.top.ap.0.balance', '20000.00')->assertJsonCount(3, 'data.recent');
        $this->getJson('/api/v1/dashboard?from=2020-12-01&to=2021-01-11')->assertOk()
            ->assertJsonPath('data.totals.cash_seed', '70000.00')->assertJsonPath('data.totals.received', '40000.00')
            ->assertJsonPath('data.totals.opening_cash', '0.00')->assertJsonPath('data.chart_unit', 'month');
        $params = '?from=2021-01-10&as_of=2021-01-11&bucket=ar';
        $path = "/api/v1/parties/{$party}/ledger";
        $this->getJson($path.$params.'&per_page=1')->assertOk()
            ->assertJsonPath('opening.ar', '130000.00')->assertJsonPath('balances.ar', '95000.00')
            ->assertJsonPath('debits.ar', '15000.00')->assertJsonPath('credits.ar', '50000.00')
            ->assertJsonPath('data.0.running', '90000.00')->assertJsonPath('meta.total', 3);
        $this->getJson($path.$params.'&per_page=1&page=3')->assertOk()
            ->assertJsonPath('data.0.running', '95000.00')->assertJsonPath('data.0.reference', 'REF-2');
        $this->getJson("/api/v1/accounts/{$bank}/ledger?from=2021-01-10&as_of=2021-01-11")->assertOk()
            ->assertJsonPath('opening.cash', '70000.00')->assertJsonPath('balances.cash', '110000.00');
        $this->getJson("/api/v1/journal/{$journal}")->assertOk()->assertJsonPath('data.payment.reference', '=UNSAFE()')
            ->assertJsonPath('data.lines.0.amount', '40000.00');
        $csv = $this->get($path.'/export'.$params.'&format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('130000.00', $csv);
        $this->assertStringContainsString('95000.00', $csv);
        $this->assertStringContainsString("'=UNSAFE()", $csv);
        $this->assertStringNotContainsString('Payable', $csv);
        $pdf = $this->get($path.'/export'.$params.'&format=pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $xlsx = $this->get($path.'/export'.$params.'&format=xlsx')->assertOk()->getContent();
        $this->assertStringStartsWith('PK', $xlsx);
        $tmp = tempnam(sys_get_temp_dir(), 'alms-xlsx');
        try {
            file_put_contents($tmp, $xlsx);
            $book = IOFactory::createReader('Xlsx')->load($tmp);
            $sheet = $book->getActiveSheet();
            $this->assertSame('130000.00', $sheet->getCell('B6')->getValue());
            $this->assertSame('95000.00', $sheet->getCell('E6')->getValue());
            $this->assertSame('=UNSAFE()', $sheet->getCell('C8')->getValue());
            $this->assertSame('s', $sheet->getCell('C8')->getDataType());
            $this->assertSame('95000.00', $sheet->getCell('H10')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($tmp);
        }
        if (getenv('ALMS_STATEMENT_FIXTURE_PATH')) {
            file_put_contents(getenv('ALMS_STATEMENT_FIXTURE_PATH').'.pdf', $pdf);
            file_put_contents(getenv('ALMS_STATEMENT_FIXTURE_PATH').'.xlsx', $xlsx);
        }

        $this->getJson($path.'?from=2021-01-12&as_of=2021-01-11')->assertUnprocessable();
        $this->getJson($path.'?bucket=cash')->assertUnprocessable();
        $this->actingAs($foreign, 'web')->withSession(['company_id' => $other->id]);
        $this->getJson("/api/v1/journal/{$journal}")->assertNotFound();
        $this->get($path.'/export'.$params.'&format=pdf')->assertNotFound();
        $viewer = User::factory()->create();
        $company->users()->attach($viewer);
        Access::inCompany($company, fn () => $viewer->assignRole('viewer'));
        $this->actingAs($viewer, 'web')->withSession(['company_id' => $company->id]);
        $this->getJson($url)->assertOk();
        $this->getJson($path.$params)->assertOk();
        $this->get($path.'/export'.$params.'&format=xlsx')->assertForbidden();
    }

    public function test_dated_payment_reversal_refund_and_advance_do_not_double_cash(): void
    {
        [$company, $owner, $party, $bank] = $this->workspace();
        $ledger = new Ledger;
        $first = $ledger->draft($company, $owner, $party, 'ar', 'manual', '2020-01-01', '2020-01-01', '100000');
        $ledger->post($company, $owner, 'first', $first);
        $receipt = $ledger->payment($company, $owner, 'receipt', $party, 'ar', $bank, '2020-01-02', '120000', [$first => '100000']);
        $paymentId = DB::table('payments')->where('company_id', $company->id)->where('journal_entry_id', $receipt)->value('id');
        $second = $ledger->draft($company, $owner, $party, 'ar', 'manual', '2020-01-03', '2020-01-03', '50000');
        $ledger->post($company, $owner, 'second', $second);
        $allocation = $ledger->allocateAdvance($company, $owner, 'allocate', $paymentId, '2020-01-04', [$second => '20000']);
        $ledger->reverse($company, $owner, 'undo-allocation', $allocation, '2020-01-05', 'Wrong invoice');
        $ledger->refund($company, $owner, 'refund', $paymentId, $bank, '2020-01-06', '10000');
        $cashReceipt = $ledger->payment($company, $owner, 'reverse-me', $party, 'ar', $bank, '2020-01-06', '5000');
        $ledger->reverse($company, $owner, 'undo-receipt', $cashReceipt, '2020-01-07', 'Mistaken receipt');
        $this->actingAs($owner, 'web')->withSession(['company_id' => $company->id]);
        $this->getJson('/api/v1/dashboard?from=2020-01-01&to=2020-01-04')->assertOk()
            ->assertJsonPath('data.totals.ar', '30000.00')->assertJsonPath('data.totals.cash', '120000.00')
            ->assertJsonPath('data.totals.received', '120000.00')->assertJsonPath('data.aging_difference.ar', '0.00')
            ->assertJsonPath('data.chart.3.in', '0.00');
        $this->getJson('/api/v1/dashboard?from=2020-01-05&to=2020-01-07')->assertOk()
            ->assertJsonPath('data.totals.ar', '50000.00')->assertJsonPath('data.totals.customer_advance', '10000.00')
            ->assertJsonPath('data.totals.opening_cash', '120000.00')->assertJsonPath('data.totals.cash', '110000.00')
            ->assertJsonPath('data.totals.received', '0.00')->assertJsonPath('data.totals.cash_in', '5000.00')
            ->assertJsonPath('data.totals.cash_out', '15000.00')->assertJsonPath('data.totals.refund_out', '10000.00')
            ->assertJsonPath('data.aging_difference.ar', '0.00');
        $this->getJson('/api/v1/dashboard?from=2020-01-07&to=2020-01-07')->assertOk()
            ->assertJsonPath('data.totals.received', '-5000.00')->assertJsonPath('data.totals.cash_out', '5000.00');
    }

    public function test_empty_and_paginated_large_history(): void
    {
        [$company, $owner, $party] = $this->workspace();
        $this->actingAs($owner, 'web')->withSession(['company_id' => $company->id]);
        $url = '/api/v1/dashboard?from=2020-01-01&to=2020-01-01';
        $this->getJson($url)->assertOk()->assertJsonPath('data.totals.ar', '0.00')->assertJsonCount(0, 'data.recent');
        $ledger = new Ledger;
        for ($i = 0; $i < 110; $i++) {
            $id = $ledger->draft($company, $owner, $party, 'ar', 'manual', '2020-01-01', '2020-01-01', '0.01');
            $ledger->post($company, $owner, 'bulk-'.$i, $id);
        }
        $this->getJson($url)->assertOk()->assertJsonPath('data.totals.ar', '1.10')->assertJsonPath('data.aging.ar.not_due', '1.10')->assertJsonCount(10, 'data.recent');
        $this->getJson("/api/v1/parties/{$party}/ledger?as_of=2020-01-01&per_page=100&page=2")->assertOk()
            ->assertJsonPath('meta.total', 110)->assertJsonCount(10, 'data')->assertJsonPath('data.9.running', '1.10');
        $this->getJson('/api/v1/dashboard?from=2020-01-02&to=2020-01-01')->assertUnprocessable();
    }
}
