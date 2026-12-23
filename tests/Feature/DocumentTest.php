<?php

namespace Tests\Feature;

use App\Domain\Ledger\Ledger;
use App\Domain\Workspace\Access;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DocumentTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost']]);
        $this->withHeader('Origin', 'http://localhost');
    }

    public function test_draft_edit_post_replay_due_terms_rounding_and_filters(): void
    {
        [$company, $owner, $party] = $this->workspace();
        $this->actingAs($owner, 'web');
        $input = $this->invoice($party, 'draft-key');
        $input['items'] = [['description' => 'Tiny half-up', 'quantity' => '1', 'unit_price' => '0.005'], ['description' => 'Fixture item', 'quantity' => '2.5', 'unit_price' => '1.001', 'discount' => '0.497']];
        $id = $this->postJson('/api/v1/invoices', $input)->assertCreated()->assertJsonPath('data.amount', '2.02')
            ->assertJsonPath('data.due_date', '2020-01-31')->assertJsonPath('data.due', '0.00')->json('data.id');
        $this->postJson('/api/v1/invoices', $input)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/invoices', array_replace($input, ['reference' => 'changed']))->assertConflict();
        $this->assertSame(0, DB::table('journal_entries')->where('company_id', $company->id)->count());
        $edit = ['party_id' => $party, 'business_date' => '2020-01-01', 'due_date' => '2020-01-10', 'revision' => 1, 'items' => [
            ['description' => 'Updated item', 'quantity' => '1', 'unit_price' => '100000'],
        ]];
        $this->patchJson('/api/v1/invoices/'.$id, $edit)->assertOk()->assertJsonPath('data.amount', '100000.00')->assertJsonPath('data.revision', 2);
        $this->patchJson('/api/v1/invoices/'.$id, $edit)->assertConflict();
        $this->postJson('/api/v1/invoices/'.$id.'/post', ['idempotency_key' => 'stale-post', 'revision' => 1])->assertConflict();
        $key = ['idempotency_key' => 'post-key', 'revision' => 2];
        $number = $this->postJson('/api/v1/invoices/'.$id.'/post', $key)->assertOk()
            ->assertJsonPath('data.due', '100000.00')->json('data.number');
        $this->postJson('/api/v1/invoices/'.$id.'/post', $key)->assertOk()->assertJsonPath('data.number', $number);
        $this->patchJson('/api/v1/invoices/'.$id, array_replace($edit, ['revision' => 2]))->assertConflict();
        $this->assertSame(1, DB::table('journal_entries')->where('company_id', $company->id)->count());
        $this->getJson('/api/v1/obligations?direction=ar&state=overdue&as_of=2020-01-11&search='.urlencode($number))->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/obligations?state=overdue&as_of=2020-01-10')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/parties/'.$party)->assertOk()->assertJsonPath('data.balances.ar', '100000.00');
    }

    public function test_bills_manual_entries_credits_and_reversals_are_distinct(): void
    {
        [$company, $owner, $party] = $this->workspace();
        $this->actingAs($owner, 'web');
        $bill = array_replace($this->invoice($party, 'bill'), ['kind' => 'bill', 'direction' => 'ap',
            'items' => [['description' => 'Supplies', 'quantity' => '2', 'unit_price' => '40000']]]);
        $id = $this->postJson('/api/v1/bills', $bill)->assertCreated()->json('data.id');
        $this->getJson('/api/v1/invoices/'.$id)->assertNotFound();
        $this->postJson('/api/v1/bills/'.$id.'/post', ['idempotency_key' => 'bill-post', 'revision' => 1])->assertOk()->assertJsonPath('data.due', '80000.00');
        $this->get('/api/v1/bills/'.$id.'/print')->assertOk()->assertSee('SUPPLIER BILL');
        $manual = $this->postJson('/api/v1/obligations', ['kind' => 'manual', 'direction' => 'ar', 'party_id' => $party, 'business_date' => '2020-01-01',
            'amount' => '100', 'idempotency_key' => 'manual'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/obligations/'.$manual.'/void', ['revision' => 1])->assertOk()->assertJsonPath('data.state', 'void');
        $this->postJson('/api/v1/obligations/'.$manual.'/post', ['revision' => 1, 'idempotency_key' => 'void-not-postable'])->assertConflict();
        $credit = ['idempotency_key' => 'bill-credit', 'amount' => '30000', 'date' => '2020-01-02', 'reason' => 'Returned supplies'];
        $creditId = $this->postJson('/api/v1/bills/'.$id.'/credit', $credit)->assertOk()->assertJsonPath('data.due', '50000.00')->json('data.settlements.0.id');
        $this->postJson('/api/v1/bills/'.$id.'/credit', $credit)->assertOk()->assertJsonPath('data.due', '50000.00');
        $this->postJson('/api/v1/bills/'.$id.'/credit', array_replace($credit, ['idempotency_key' => 'over-credit', 'amount' => '60000']))->assertConflict();
        $this->postJson('/api/v1/bills/'.$id.'/reverse', ['idempotency_key' => 'blocked-reverse', 'date' => '2020-01-03', 'reason' => 'Active credit'])->assertConflict();
        $this->postJson('/api/v1/bills/'.$id.'/credits/'.$creditId.'/reverse', ['idempotency_key' => 'credit-reverse', 'date' => '2020-01-03', 'reason' => 'Incorrect credit'])
            ->assertOk()->assertJsonPath('data.due', '80000.00');
        $this->postJson('/api/v1/bills/'.$id.'/reverse', ['idempotency_key' => 'bill-reverse', 'date' => '2020-01-04', 'reason' => 'Wrong bill'])->assertOk()->assertJsonPath('data.state', 'reversed')->assertJsonPath('data.due', '0.00');
        $this->getJson('/api/v1/bills/'.$id.'?as_of=2020-01-02')->assertOk()->assertJsonPath('data.due', '50000.00');
        $this->getJson('/api/v1/parties/'.$party)->assertOk()->assertJsonPath('data.balances.ap', '0.00');
    }

    public function test_issued_identity_logo_and_dated_payments_are_frozen_correctly(): void
    {
        [$company, $owner, $party, $cash] = $this->workspace();
        $this->actingAs($owner, 'web');
        Storage::fake('local');
        $image = imagecreatetruecolor(120, 44);
        imagefill($image, 0, 0, imagecolorallocate($image, 22, 88, 73));
        imagestring($image, 5, 12, 13, 'ALMS DEMO', imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagepng($image);
        $logo = ob_get_clean();
        Storage::disk('local')->put('fixtures/original.png', $logo);
        $company->forceFill(['display_name' => 'Original issuer', 'address' => 'Original issuer address', 'logo_path' => 'fixtures/original.png'])->save();
        $id = $this->postJson('/api/v1/invoices', $this->invoice($party, 'snapshot'))->assertCreated()->json('data.id');
        $this->get('/api/v1/invoices/'.$id.'/pdf')->assertConflict();
        $number = $this->postJson('/api/v1/invoices/'.$id.'/post', ['idempotency_key' => 'snapshot-post', 'revision' => 1])->assertOk()->json('data.number');
        $company->forceFill(['display_name' => 'Updated issuer', 'address' => 'Updated issuer address', 'logo_path' => null])->save();
        Storage::disk('local')->delete('fixtures/original.png');
        DB::table('parties')->where('id', $party)->update(['name' => 'Changed customer', 'address' => 'Changed address']);
        $this->getJson('/api/v1/invoices?search=Original%20customer')->assertOk()->assertJsonPath('meta.total', 1);
        (new Ledger)->payment($company, $owner, 'dated-receipt', $party, 'ar', $cash, '2020-01-02', '40000', [$id => '40000']);
        $this->getJson('/api/v1/invoices/'.$id.'?as_of=2020-01-01')->assertOk()->assertJsonPath('data.due', '100000.00')->assertJsonPath('data.payment_total', '0.00');
        $this->getJson('/api/v1/invoices/'.$id.'?as_of=2020-01-02')->assertOk()->assertJsonPath('data.due', '60000.00')->assertJsonPath('data.payment_total', '40000.00')->assertJsonPath('data.amount', '100000.00');
        $html = $this->get('/api/v1/invoices/'.$id.'/print?as_of=2020-01-02')->assertOk()->assertSee('Original issuer address')->assertSee('Original customer address')
            ->assertSee('100,000.00')->assertSee('60,000.00')->assertSee($number)->assertDontSee('Changed address')->assertDontSee('Updated issuer address');
        $this->assertStringContainsString('data:image/png;base64,'.base64_encode($logo), $html->getContent());
        $pdf = $this->get('/api/v1/invoices/'.$id.'/pdf?as_of=2020-01-02')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertGreaterThan(5000, strlen($pdf->getContent()));
        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page\b/', $pdf->getContent()));
        if (getenv('ALMS_PDF_FIXTURE_PATH')) {
            file_put_contents(getenv('ALMS_PDF_FIXTURE_PATH'), $pdf->getContent());
        }
        [$other, $viewer] = $this->workspace('viewer');
        $this->actingAs($viewer, 'web')->withSession(['company_id' => $other->id]);
        $this->getJson('/api/v1/invoices/'.$id)->assertNotFound();
        $this->get('/api/v1/invoices/'.$id.'/pdf')->assertForbidden();
        $otherOwner = User::factory()->create();
        $other->users()->attach($otherOwner);
        Access::inCompany($other, fn () => $otherOwner->assignRole('owner'));
        $this->actingAs($otherOwner, 'web')->withSession(['company_id' => $other->id]);
        $this->get('/api/v1/invoices/'.$id.'/pdf')->assertNotFound();
        $this->actingAs($owner, 'web')->withSession(['company_id' => $company->id]);
        $this->get('/api/v1/invoices/'.$id.'/pdf')->assertOk();
    }

    public function test_invalid_amounts_and_viewer_or_staff_permissions(): void
    {
        [$company, $owner, $party] = $this->workspace();
        $staff = User::factory()->create();
        $viewer = User::factory()->create();
        $company->users()->attach([$staff->id, $viewer->id]);
        Access::inCompany($company, function () use ($staff, $viewer): void {
            $staff->assignRole('staff');
            $viewer->assignRole('viewer');
        });
        $this->actingAs($staff, 'web');
        $input = $this->invoice($party, 'staff-invoice');
        $this->postJson('/api/v1/invoices', array_replace($input, ['tax_rate' => '5']))->assertUnprocessable();
        $this->postJson('/api/v1/invoices', array_replace($input, ['items' => [['description' => 'Bad', 'quantity' => '1', 'unit_price' => '10', 'discount' => '11']]]))->assertUnprocessable();
        $id = $this->postJson('/api/v1/invoices', $input)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/invoices/'.$id.'/post', ['idempotency_key' => 'staff-post', 'revision' => 1])->assertForbidden();
        $this->actingAs($owner, 'web');
        $this->postJson('/api/v1/invoices/'.$id.'/post', ['idempotency_key' => 'owner-post', 'revision' => 1])->assertOk();
        $this->actingAs($viewer, 'web');
        $this->getJson('/api/v1/invoices/'.$id)->assertOk();
        $this->get('/api/v1/invoices/'.$id.'/pdf')->assertForbidden();
        $this->get('/api/v1/invoices/'.$id.'/print')->assertForbidden();
        $this->postJson('/api/v1/invoices', $input)->assertForbidden();
        $this->postJson('/api/v1/invoices/'.$id.'/credit', ['idempotency_key' => 'viewer-credit', 'date' => '2020-01-02', 'amount' => '1', 'reason' => 'Denied'])->assertForbidden();
    }

    public function test_many_item_pdf_paginates(): void
    {
        [$company, $owner, $party] = $this->workspace();
        $this->actingAs($owner, 'web');
        $items = [];
        for ($i = 1; $i <= 65; $i++) {
            $items[] = ['description' => 'Fictional line '.$i.' with description for paging', 'quantity' => '1', 'unit_price' => '10'];
        }
        $id = $this->postJson('/api/v1/invoices', array_replace($this->invoice($party, 'long-pdf'), ['items' => $items]))->assertCreated()->json('data.id');
        $this->postJson('/api/v1/invoices/'.$id.'/post', ['idempotency_key' => 'long-post', 'revision' => 1])->assertOk()->assertJsonPath('data.amount', '650.00');
        $pdf = $this->get('/api/v1/invoices/'.$id.'/pdf')->assertOk()->getContent();
        $this->assertGreaterThan(1, preg_match_all('/\/Type\s*\/Page\b/', $pdf));
        if (getenv('ALMS_PDF_MULTIPAGE_PATH')) {
            file_put_contents(getenv('ALMS_PDF_MULTIPAGE_PATH'), $pdf);
        }
    }

    public function test_document_language_is_scoped_independent_and_renders_urdu_invoice_and_voucher(): void
    {
        [$company, $owner, $party, $cash] = $this->workspace();
        $this->actingAs($owner, 'web');
        $this->getJson('/api/v1/settings')->assertOk()->assertJsonPath('data.document_language', 'en');
        $this->patchJson('/api/v1/settings', ['document_language' => 'fr'])->assertUnprocessable();
        Storage::fake('local');
        $image = imagecreatetruecolor(96, 40);
        imagefill($image, 0, 0, imagecolorallocate($image, 22, 88, 73));
        ob_start();
        imagepng($image);
        $logo = ob_get_clean();
        Storage::disk('local')->put('fixture/urdu-logo.png', $logo);
        $company->forceFill(['display_name' => 'مثالی تجارتی کمپنی', 'logo_path' => 'fixture/urdu-logo.png'])->save();
        DB::table('parties')->where('id', $party)->update(['name' => 'مثالی گاہک', 'address' => 'Faisalabad, Pakistan']);
        $draft = $this->invoice($party, 'urdu-invoice');
        $draft['items'] = [['description' => 'تجارتی خدمات', 'quantity' => '1', 'unit_price' => '100000']];
        $id = $this->postJson('/api/v1/invoices', $draft)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/invoices/'.$id.'/post', ['idempotency_key' => 'urdu-post', 'revision' => 1])->assertOk();
        $journal = (new Ledger)->payment($company, $owner, 'urdu-receipt', $party, 'ar', $cash, '2020-01-02', '40000', [$id => '40000'], method: 'bank_transfer');
        $payment = DB::table('payments')->where('company_id', $company->id)->where('journal_entry_id', $journal)->value('id');
        $this->get('/api/v1/invoices/'.$id.'/print')->assertOk()->assertHeader('Content-Language', 'en')->assertSee('INVOICE');
        $this->patchJson('/api/v1/settings', ['document_language' => 'ur'])->assertOk()->assertJsonPath('data.document_language', 'ur');
        $this->withHeader('X-ALMS-Language', 'en');
        $invoice = $this->get('/api/v1/invoices/'.$id.'/print?as_of=2020-01-02')->assertOk()->assertHeader('Content-Language', 'ur')
            ->assertSee('dir="rtl"', false)->assertSee('فروخت کی انوائس')->assertSee('مثالی گاہک')->assertSee('تجارتی خدمات')
            ->assertSee('100,000.00')->assertSee('60,000.00')->assertSee('2020-01-02');
        $this->assertStringContainsString('data:image/png;base64,'.base64_encode($logo), $invoice->getContent());
        $this->assertStringContainsString('font-src data:', $invoice->headers->get('Content-Security-Policy'));
        $this->get('/api/v1/payments/'.$payment.'/print')->assertOk()->assertHeader('Content-Language', 'ur')
            ->assertSee('وصولی کا واؤچر')->assertSee('بینک ٹرانسفر')->assertSee('40,000.00');
        $invoicePdf = $this->get('/api/v1/invoices/'.$id.'/pdf?as_of=2020-01-02')->assertOk()->assertHeader('Content-Language', 'ur')->assertHeader('Content-Type', 'application/pdf')->getContent();
        $voucherPdf = $this->get('/api/v1/payments/'.$payment.'/pdf')->assertOk()->assertHeader('Content-Language', 'ur')->assertHeader('Content-Type', 'application/pdf')->getContent();
        foreach (['Invoice' => $invoicePdf, 'Receipt' => $voucherPdf] as $name => $pdf) {
            $this->assertStringStartsWith('%PDF-', $pdf);
            $this->assertGreaterThan(5000, strlen($pdf));
            if (getenv('ALMS_URDU_PDF_FIXTURE_DIR')) {
                file_put_contents(getenv('ALMS_URDU_PDF_FIXTURE_DIR').'/ALMS-Urdu-'.$name.'.pdf', $pdf);
            }
        }
        $this->getJson('/api/v1/invoices/'.$id.'?as_of=2020-01-02')->assertOk()->assertJsonPath('data.due', '60000.00')->assertJsonPath('data.amount', '100000.00');
        $this->patchJson('/api/v1/settings', ['document_language' => 'en'])->assertOk();
        $this->withHeader('X-ALMS-Language', 'ur')->get('/api/v1/payments/'.$payment.'/print')->assertOk()->assertHeader('Content-Language', 'en')->assertSee('RECEIPT VOUCHER');
        [$foreign, $viewer] = $this->workspace('viewer');
        $this->actingAs($viewer, 'web')->withSession(['company_id' => $foreign->id]);
        $this->patchJson('/api/v1/settings', ['document_language' => 'ur'])->assertForbidden();
        $this->get('/api/v1/invoices/'.$id.'/pdf')->assertForbidden();
    }

    private function workspace(string $role = 'owner'): array
    {
        $company = Company::create(['display_name' => 'Fictional invoice workspace']);
        $actor = User::factory()->create(['email' => Str::uuid().'@example.test']);
        $company->users()->attach($actor);
        Access::inCompany($company, static function () use ($actor, $role): void {
            Access::seedRoles();
            $actor->assignRole($role);
        });
        $party = DB::table('parties')->insertGetId(['company_id' => $company->id, 'name' => 'Original customer',
            'address' => 'Original customer address', 'customer' => true, 'supplier' => true, 'due_terms_days' => 30]);
        $cash = DB::table('accounts')->insertGetId(['company_id' => $company->id, 'code' => 'cash-fixture', 'name' => 'Fixture cash', 'kind' => 'cash']);

        return [$company, $actor, $party, $cash];
    }

    private function invoice(int $party, string $key): array
    {
        return ['party_id' => $party, 'kind' => 'invoice', 'direction' => 'ar', 'business_date' => '2020-01-01', 'reference' => 'Fixture reference',
            'idempotency_key' => $key, 'items' => [['description' => 'Fictional services', 'quantity' => '1', 'unit_price' => '100000']]];
    }
}
