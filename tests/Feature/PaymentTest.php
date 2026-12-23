<?php

namespace Tests\Feature;

use App\Domain\Ledger\Ledger;
use App\Domain\Workspace\Access;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PaymentTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost']]);
        $this->withHeader('Origin', 'http://localhost');
    }

    public function test_partial_receipts_and_supplier_payment_reconcile_and_replay(): void
    {
        [$company, $owner, $party, $cash] = $this->workspace();
        $this->actingAs($owner, 'web');
        $ar = $this->document($company, $owner, $party, 'ar', '100000', 'invoice-ar');
        $ap = $this->document($company, $owner, $party, 'ap', '80000', 'bill-ap');
        $preview = $this->getJson("/api/v1/payments/eligible?party_id={$party}&direction=ar&date=2020-01-02")->assertOk();
        $preview->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $ar)->assertJsonPath('data.0.allocatable', '100000.00');
        $input = $this->cash($party, $cash, 'receipt-1', 'ar', '40000', '2020-01-02', [['obligation_id' => $ar, 'amount' => '40000']]);
        $id = $this->postJson('/api/v1/payments', $input)->assertCreated()->assertJsonPath('data.kind', 'receipt')
            ->assertJsonPath('data.initial_applied', '40000.00')->assertJsonPath('data.initial_advance', '0.00')->json('data.id');
        $this->postJson('/api/v1/payments', $input)->assertCreated()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/payments', array_replace($input, ['amount' => '41000']))->assertConflict();
        $this->postJson('/api/v1/payments', $this->cash($party, $cash, 'receipt-2', 'ar', '20000', '2020-01-03', [['obligation_id' => $ar, 'amount' => '20000']]))->assertCreated();
        $supplier = $this->postJson('/api/v1/payments', $this->cash($party, $cash, 'supplier-pay', 'ap', '30000', '2020-01-03', [['obligation_id' => $ap, 'amount' => '30000']]))
            ->assertCreated()->assertJsonPath('data.kind', 'payment')->json('data.id');
        $this->get("/api/v1/payments/{$supplier}/print")->assertOk()->assertSee('PAYMENT VOUCHER')->assertSee('30,000.00')->assertDontSee('RECEIPT VOUCHER');
        $this->getJson("/api/v1/obligations/{$ar}?as_of=2020-01-02")->assertOk()->assertJsonPath('data.due', '60000.00');
        $this->getJson("/api/v1/obligations/{$ar}?as_of=2020-01-03")->assertOk()->assertJsonPath('data.due', '40000.00');
        $this->getJson("/api/v1/obligations/{$ap}?as_of=2020-01-03")->assertOk()->assertJsonPath('data.due', '50000.00');
        $this->getJson("/api/v1/parties/{$party}")->assertOk()->assertJsonPath('data.balances.ar', '40000.00')->assertJsonPath('data.balances.ap', '50000.00');
        $this->getJson("/api/v1/accounts/{$cash}")->assertOk()->assertJsonPath('data.balances.cash', '30000.00');
        $this->getJson('/api/v1/payments?kind=receipt&per_page=1')->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertSame(3, DB::table('payments')->where('company_id', $company->id)->count());
    }

    public function test_overpayment_later_allocation_reversal_and_refund_preserve_dated_history(): void
    {
        [$company, $owner, $party, $cash] = $this->workspace();
        $this->actingAs($owner, 'web');
        $first = $this->document($company, $owner, $party, 'ar', '100000', 'first');
        $receipt = $this->cash($party, $cash, 'overpay', 'ar', '120000', '2020-01-02', [['obligation_id' => $first, 'amount' => '100000']]);
        $paid = $this->postJson('/api/v1/payments', $receipt)->assertCreated()->assertJsonPath('data.initial_advance', '20000.00')->json('data');
        $id = $paid['id'];
        $second = $this->document($company, $owner, $party, 'ar', '50000', 'second', '2020-01-03');
        $alloc = ['idempotency_key' => 'allocate-once', 'date' => '2020-01-04', 'allocations' => [['obligation_id' => $second, 'amount' => '20000']]];
        $entry = $this->postJson("/api/v1/payments/{$id}/allocate", $alloc)->assertOk()->assertJsonPath('data.available_advance', '0.00')->json('data.action_journal_id');
        $this->postJson("/api/v1/payments/{$id}/allocate", $alloc)->assertOk()->assertJsonPath('data.action_journal_id', $entry);
        $this->getJson("/api/v1/obligations/{$second}?as_of=2020-01-04")->assertOk()->assertJsonPath('data.due', '30000.00');
        $this->getJson("/api/v1/accounts/{$cash}")->assertOk()->assertJsonPath('data.balances.cash', '120000.00');
        $rev = ['idempotency_key' => 'undo-alloc', 'date' => '2020-01-05', 'reason' => 'Wrong document'];
        $this->postJson("/api/v1/payments/{$id}/reverse", $rev)->assertConflict();
        $this->postJson("/api/v1/payments/{$id}/allocations/{$entry}/reverse", $rev)->assertOk()->assertJsonPath('data.available_advance', '20000.00');
        $this->getJson("/api/v1/obligations/{$second}?as_of=2020-01-04")->assertOk()->assertJsonPath('data.due', '30000.00');
        $this->getJson("/api/v1/obligations/{$second}?as_of=2020-01-05")->assertOk()->assertJsonPath('data.due', '50000.00');
        $refund = ['idempotency_key' => 'refund-once', 'cash_account_id' => $cash, 'date' => '2020-01-06', 'amount' => '10000', 'method' => 'cash', 'reason' => 'Unused amount returned'];
        $refundId = $this->postJson("/api/v1/payments/{$id}/refund", $refund)->assertCreated()->assertJsonPath('data.kind', 'customer_refund')->assertJsonPath('data.source_number', $paid['number'])->json('data.id');
        $this->postJson("/api/v1/payments/{$id}/refund", $refund)->assertCreated()->assertJsonPath('data.id', $refundId);
        $this->getJson("/api/v1/payments/{$id}")->assertOk()->assertJsonPath('data.available_advance', '10000.00')->assertJsonPath('data.amount', '120000.00');
        $this->getJson("/api/v1/accounts/{$cash}")->assertOk()->assertJsonPath('data.balances.cash', '110000.00');
        $this->getJson("/api/v1/obligations/{$second}")->assertOk()->assertJsonPath('data.due', '50000.00');
        $this->getJson("/api/v1/payments/{$id}?as_of=2020-01-04")->assertOk()->assertJsonPath('data.available_advance', '0.00');
        $this->postJson("/api/v1/payments/{$refundId}/reverse", ['idempotency_key' => 'undo-refund', 'date' => '2020-01-07', 'reason' => 'Fictional return correction'])
            ->assertOk()->assertJsonPath('data.state', 'reversed');
        $this->getJson("/api/v1/payments/{$id}")->assertOk()->assertJsonPath('data.available_advance', '20000.00');
        $this->getJson("/api/v1/accounts/{$cash}")->assertOk()->assertJsonPath('data.balances.cash', '120000.00');
    }

    public function test_one_payment_can_split_with_explicit_excess_and_no_duplicate_or_foreign_allocation(): void
    {
        [$company, $owner, $party, $cash] = $this->workspace();
        [$otherCompany, $otherOwner, $otherParty, $otherCash] = $this->workspace();
        $this->actingAs($owner, 'web');
        $one = $this->document($company, $owner, $party, 'ar', '40', 'one');
        $two = $this->document($company, $owner, $party, 'ar', '60', 'two');
        $foreign = $this->document($otherCompany, $otherOwner, $otherParty, 'ar', '10', 'foreign');
        $base = $this->cash($party, $cash, 'split', 'ar', '120', '2020-01-02', [['obligation_id' => $one, 'amount' => '40'], ['obligation_id' => $two, 'amount' => '60']]);
        $this->postJson('/api/v1/payments', array_replace($base, ['allocations' => [['obligation_id' => $one, 'amount' => '40'], ['obligation_id' => $one, 'amount' => '40']]]))->assertUnprocessable();
        $this->postJson('/api/v1/payments', array_replace($base, ['allocations' => [['obligation_id' => $foreign, 'amount' => '1']]]))->assertConflict();
        $this->postJson('/api/v1/payments', array_replace($base, ['cash_account_id' => $otherCash]))->assertNotFound();
        $this->postJson('/api/v1/payments', array_replace($base, ['amount' => '50']))->assertConflict();
        $this->assertSame(0, DB::table('payments')->where('company_id', $company->id)->count());
        $id = $this->postJson('/api/v1/payments', $base)->assertCreated()->assertJsonPath('data.initial_applied', '100.00')->assertJsonPath('data.initial_advance', '20.00')->json('data.id');
        $this->postJson("/api/v1/payments/{$id}/reverse", ['idempotency_key' => 'undo-split', 'date' => '2020-01-03', 'reason' => 'Entered in error'])->assertOk()->assertJsonPath('data.state', 'reversed');
        $this->getJson("/api/v1/obligations/{$one}")->assertOk()->assertJsonPath('data.due', '40.00');
        $this->getJson("/api/v1/obligations/{$two}")->assertOk()->assertJsonPath('data.due', '60.00');
        $this->getJson("/api/v1/accounts/{$cash}")->assertOk()->assertJsonPath('data.balances.cash', '0.00');
    }

    public function test_supplier_advance_refund_and_future_reversal_capacity(): void
    {
        [$company, $owner, $party, $cash] = $this->workspace();
        $this->actingAs($owner, 'web');
        $id = $this->postJson('/api/v1/payments', $this->cash($party, $cash, 'supplier-adv', 'ap', '150', '2020-01-01'))->assertCreated()->json('data.id');
        $ap = $this->document($company, $owner, $party, 'ap', '100', 'some-bill');
        $this->postJson("/api/v1/payments/{$id}/allocate", ['idempotency_key' => 'supplier-alloc', 'date' => '2020-01-02', 'allocations' => [['obligation_id' => $ap, 'amount' => '100']]])
            ->assertOk()->assertJsonPath('data.available_advance', '50.00');
        $this->postJson("/api/v1/payments/{$id}/refund", ['idempotency_key' => 'supplier-refund', 'cash_account_id' => $cash, 'date' => '2020-01-03', 'amount' => '50', 'method' => 'cash', 'reason' => 'Supplier refunded excess'])
            ->assertCreated()->assertJsonPath('data.kind', 'supplier_refund');
        $this->getJson("/api/v1/accounts/{$cash}")->assertOk()->assertJsonPath('data.balances.cash', '-100.00');
        $future = $this->postJson('/api/v1/payments', $this->cash($party, $cash, 'future-reversed', 'ar', '100', '2020-01-01'))->assertCreated()->json('data.id');
        $this->postJson("/api/v1/payments/{$future}/reverse", ['idempotency_key' => 'future-reverse', 'date' => '2090-01-01', 'reason' => 'Future correction'])->assertOk();
        $this->getJson("/api/v1/payments/{$future}?as_of=2020-01-02")->assertOk()->assertJsonPath('data.available_advance', '100.00')->assertJsonPath('data.advance_capacity', '0.00');
        $this->postJson("/api/v1/payments/{$future}/refund", ['idempotency_key' => 'invalid-backdate', 'cash_account_id' => $cash, 'date' => '2020-01-02', 'amount' => '1', 'method' => 'cash', 'reason' => 'Would invalidate future reversal'])->assertConflict();
    }

    public function test_voucher_keeps_issued_identity_and_pdf_is_authorized(): void
    {
        [$company, $owner, $party, $cash] = $this->workspace();
        $this->actingAs($owner, 'web');
        $doc = $this->document($company, $owner, $party, 'ar', '100000', 'voucher-invoice');
        $result = $this->postJson('/api/v1/payments', $this->cash($party, $cash, 'voucher', 'ar', '120000', '2020-01-02', [['obligation_id' => $doc, 'amount' => '100000']]))->assertCreated()->json('data');
        $id = $result['id'];
        $company->forceFill(['display_name' => 'New company name'])->save();
        DB::table('parties')->where('id', $party)->update(['name' => 'Renamed party']);
        DB::table('accounts')->where('id', $cash)->update(['name' => 'Renamed account']);
        $this->get("/api/v1/payments/{$id}/print")->assertOk()->assertSee('RECEIPT VOUCHER')->assertSee('Original party')->assertSee('Fixture cash')
            ->assertSee('120,000.00')->assertSee('20,000.00')->assertDontSee('Renamed party')->assertDontSee('New company name');
        $pdf = $this->get("/api/v1/payments/{$id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page\b/', $pdf));
        if (getenv('ALMS_VOUCHER_FIXTURE_PATH')) {
            file_put_contents(getenv('ALMS_VOUCHER_FIXTURE_PATH'), $pdf);
        }
        [$other, $foreign] = $this->workspace();
        $this->actingAs($foreign, 'web')->withSession(['company_id' => $other->id]);
        $this->get("/api/v1/payments/{$id}/pdf")->assertNotFound();
        $viewer = User::factory()->create();
        $company->users()->attach($viewer);
        Access::inCompany($company, fn () => $viewer->assignRole('viewer'));
        $this->actingAs($viewer, 'web')->withSession(['company_id' => $company->id]);
        $this->getJson("/api/v1/payments/{$id}")->assertOk();
        $this->get("/api/v1/payments/{$id}/pdf")->assertForbidden();
        $this->postJson('/api/v1/payments', $this->cash($party, $cash, 'viewer', 'ar', '1', '2020-01-02'))->assertForbidden();
        $this->postJson("/api/v1/payments/{$id}/refund", ['idempotency_key' => 'viewer-refund', 'cash_account_id' => $cash, 'date' => '2020-01-03', 'amount' => '1', 'method' => 'cash', 'reason' => 'Denied'])->assertForbidden();
    }

    private function workspace(): array
    {
        $company = Company::create(['display_name' => 'Fictional payment workspace']);
        $actor = User::factory()->create(['email' => Str::uuid().'@example.test']);
        $company->users()->attach($actor);
        Access::inCompany($company, static function () use ($actor): void {
            Access::seedRoles();
            $actor->assignRole('owner');
        });
        $party = DB::table('parties')->insertGetId(['company_id' => $company->id, 'name' => 'Original party', 'customer' => true, 'supplier' => true]);
        $cash = DB::table('accounts')->insertGetId(['company_id' => $company->id, 'code' => 'cash-fixture', 'name' => 'Fixture cash', 'kind' => 'cash']);

        return [$company, $actor, $party, $cash];
    }

    private function document(Company $company, User $owner, int $party, string $direction, string $amount, string $key, string $date = '2020-01-01'): int
    {
        $ledger = new Ledger;
        $id = $ledger->draft($company, $owner, $party, $direction, $direction === 'ar' ? 'invoice' : 'bill', $date, '2020-01-31',
            items: [['description' => 'Fictional services', 'quantity' => '1', 'unit_price' => $amount]]);
        $ledger->post($company, $owner, $key, $id);

        return $id;
    }

    private function cash(int $party, int $account, string $key, string $direction, string $amount, string $date, array $allocations = []): array
    {
        return ['party_id' => $party, 'cash_account_id' => $account, 'idempotency_key' => $key, 'direction' => $direction,
            'amount' => $amount, 'date' => $date, 'method' => 'cash', 'reference' => 'Fictional reference', 'notes' => 'Fictional note', 'allocations' => $allocations];
    }
}
