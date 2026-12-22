<?php

namespace Tests\Feature;

use App\Domain\Ledger\Ledger;
use App\Domain\Ledger\LedgerConflict;
use App\Domain\Ledger\Money;
use App\Domain\Workspace\Access;
use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

final class LedgerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_partial_receipt_replay_and_as_of_reversal(): void
    {
        [$company, $owner, $party, $cash] = $this->workspace();
        $ledger = new Ledger;
        $id = $this->invoice($ledger, $company, $owner, $party);
        $this->assertSame('0.00', $ledger->due($company, $owner, $id, '2026-12-22'));
        $entry = $ledger->post($company, $owner, 'invoice-1', $id);
        $this->assertSame($entry, $ledger->post($company, $owner, 'invoice-1', $id));

        $receipt = $ledger->payment($company, $owner, 'receipt-1', $party, 'ar', $cash, '2026-12-23', '40000', [$id => '40000']);
        $this->assertSame($receipt, $ledger->payment($company, $owner, 'receipt-1', $party, 'ar', $cash, '2026-12-23', '40000.00', [$id => '40000.00']));
        $this->conflict(fn () => $ledger->payment($company, $owner, 'receipt-1', $party, 'ar', $cash, '2026-12-23', '50000', [$id => '40000']));
        $this->assertSame('100000.00', $ledger->due($company, $owner, $id, '2026-12-22'));
        $this->assertSame('60000.00', $ledger->due($company, $owner, $id, '2026-12-23'));
        $this->assertSame('40000.00', $ledger->balance($company, $owner, $cash, '2026-12-23'));
        $this->conflict(fn () => $ledger->reverse($company, $owner, 'reverse-invoice', $entry, '2026-12-24', 'Cannot reverse settled invoice'));
        $reverse = $ledger->reverse($company, $owner, 'reverse-receipt', $receipt, '2026-12-24', 'Receipt was entered in error');
        $this->assertSame($reverse, $ledger->reverse($company, $owner, 'reverse-receipt', $receipt, '2026-12-24', 'Receipt was entered in error'));
        $this->conflict(fn () => $ledger->reverse($company, $owner, 'duplicate-reversal', $receipt, '2026-12-25', 'Duplicate'));
        $this->assertSame('60000.00', $ledger->due($company, $owner, $id, '2026-12-23'));
        $this->assertSame('100000.00', $ledger->due($company, $owner, $id, '2026-12-24'));
        $this->assertSame('0.00', $ledger->balance($company, $owner, $cash, '2026-12-24'));
        $void = $this->invoice($ledger, $company, $owner, $party);
        $ledger->voidDraft($company, $owner, $void);
        $this->conflict(fn () => $ledger->post($company, $owner, 'try-void', $void));
        $this->assertSame('0.00', $ledger->due($company, $owner, $void, '2026-12-24'));
        $this->assertSame(3, $this->rows('journal_entries', $company));
        $this->assertSame(3, $this->rows('ledger_idempotency', $company));
        $this->balanced($company);
    }

    public function test_advances_credits_refunds_and_distinct_dual_role_balances(): void
    {
        [$company, $owner, $party, $cash] = $this->workspace();
        $ledger = new Ledger;
        $ar = $this->invoice($ledger, $company, $owner, $party);
        $ledger->post($company, $owner, 'invoice', $ar);
        $ap = $ledger->draft($company, $owner, $party, 'ap', 'bill', '2026-12-22', '2026-12-31', items: [
            ['description' => 'Fictional supplies', 'quantity' => '2', 'unit_price' => '40000'],
        ]);
        $ledger->post($company, $owner, 'bill', $ap);
        $ledger->payment($company, $owner, 'ap-pay', $party, 'ap', $cash, '2026-12-23', '30000', [$ap => '30000']);
        $adv = $ledger->payment($company, $owner, 'ar-pay', $party, 'ar', $cash, '2026-12-23', '120000', [$ar => '40000']);
        $pid = (int) DB::table('payments')->where('journal_entry_id', $adv)->value('id');
        $this->assertSame('60000.00', $ledger->due($company, $owner, $ar, '2026-12-23'));
        $this->assertSame('50000.00', $ledger->due($company, $owner, $ap, '2026-12-23'));
        $this->conflict(fn () => $ledger->allocateAdvance($company, $owner, 'cross-direction', $pid, '2026-12-24', [$ap => '1']));
        $allocation = $ledger->allocateAdvance($company, $owner, 'apply-advance', $pid, '2026-12-25', [$ar => '40000']);
        $this->conflict(fn () => $ledger->allocateAdvance($company, $owner, 'backdate-invalid', $pid, '2026-12-24', [$ar => '30000']));
        $this->assertSame('20000.00', $ledger->due($company, $owner, $ar, '2026-12-25'));
        $this->assertSame('90000.00', $ledger->balance($company, $owner, $cash, '2026-12-25'));
        $this->assertSame('-40000.00', $ledger->balance($company, $owner, $this->account($company, 'system_customer_advance'), '2026-12-25', $party));
        $ledger->reverse($company, $owner, 'undo-advance', $allocation, '2026-12-26', 'Wrong invoice');
        $ledger->refund($company, $owner, 'refund-advance', $pid, $cash, '2026-12-27', '20000');
        $ledger->credit($company, $owner, 'credit-ar', $ar, '2026-12-28', '15000', 'Returned goods');
        $this->assertSame('45000.00', $ledger->due($company, $owner, $ar, '2026-12-28'));
        $this->assertSame('50000.00', $ledger->due($company, $owner, $ap, '2026-12-28'));
        $this->assertSame('70000.00', $ledger->balance($company, $owner, $cash, '2026-12-28'));
        $this->conflict(fn () => $ledger->reverse($company, $owner, 'undo-original', $adv, '2026-12-28', 'Refund remains'));
        $this->balanced($company);
    }

    public function test_openings_and_supplier_advance_post_to_the_right_sides(): void
    {
        [$company, $owner, $party, $cash] = $this->workspace();
        $ledger = new Ledger;
        $ledger->openingCash($company, $owner, 'cash-opening', $cash, '2026-12-20', '50000');
        $this->conflict(fn () => $ledger->openingCash($company, $owner, 'cash-opening-again', $cash, '2026-12-20', '50000'));
        $ap = $ledger->draft($company, $owner, $party, 'ap', 'opening', '2026-12-21', '2026-12-21', '25000');
        $ledger->post($company, $owner, 'opening-payable', $ap);
        $ar = $ledger->draft($company, $owner, $party, 'ar', 'opening', '2026-12-21', '2026-12-21', '5000');
        $ledger->post($company, $owner, 'opening-receivable', $ar);
        $next = $ledger->draft($company, $owner, $party, 'ar', 'opening', '2026-12-21', '2026-12-21', '5000');
        $this->conflict(fn () => $ledger->post($company, $owner, 'opening-receivable-again', $next));
        $advance = $ledger->payment($company, $owner, 'supplier-advance', $party, 'ap', $cash, '2026-12-22', '30000', [$ap => '20000']);
        $supplierPayment = (int) DB::table('payments')->where('journal_entry_id', $advance)->value('id');
        $ledger->allocateAdvance($company, $owner, 'supplier-settlement', $supplierPayment, '2026-12-23', [$ap => '5000']);
        $ledger->refund($company, $owner, 'supplier-refund', $supplierPayment, $cash, '2026-12-24', '5000');
        $this->assertSame('25000.00', $ledger->balance($company, $owner, $cash, '2026-12-24'));
        $this->assertSame('0.00', $ledger->due($company, $owner, $ap, '2026-12-24'));
        $this->assertSame('5000.00', $ledger->due($company, $owner, $ar, '2026-12-24'));
        $this->assertSame('-30000.00', $ledger->balance($company, $owner, $this->account($company, 'system_equity'), '2026-12-24'));
        $this->assertSame('0.00', $ledger->balance($company, $owner, $this->account($company, 'system_supplier_advance'), '2026-12-24'));
        $this->balanced($company);
    }

    public function test_late_failure_rolls_back_posting_lines_sequence_and_replay_key(): void
    {
        [$company, $owner, $party] = $this->workspace();
        $ledger = new Ledger;
        $id = $this->invoice($ledger, $company, $owner, $party);
        $fail = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$fail): void {
            if ($fail && preg_match('/^insert into .audit_logs./i', $sql)) {
                throw new RuntimeException('Injected audit failure');
            }
        });
        try {
            $ledger->post($company, $owner, 'retry-after-rollback', $id);
            $this->fail('Expected the injection to run.');
        } catch (RuntimeException $e) {
            $this->assertSame('Injected audit failure', $e->getMessage());
        } finally {
            $fail = false;
        }
        foreach (['journal_entries', 'journal_entry_lines', 'ledger_sequences', 'ledger_idempotency', 'audit_logs'] as $table) {
            $this->assertSame(0, $this->rows($table, $company), $table);
        }
        $this->assertSame(1, $this->rows('accounts', $company)); // The original test cash account remains.
        $this->assertDatabaseHas('obligations', ['id' => $id, 'status' => 'draft', 'journal_entry_id' => null]);
        $entry = $ledger->post($company, $owner, 'retry-after-rollback', $id);
        $this->assertDatabaseHas('journal_entries', ['id' => $entry, 'sequence' => 1]);
    }

    public function test_cannot_post_foreign_records_or_post_as_viewer(): void
    {
        [$company, $owner, $party, $cash] = $this->workspace();
        [$second, $viewer, $secondParty] = $this->workspace('viewer');
        $ledger = new Ledger;
        $id = $this->invoice($ledger, $company, $owner, $party);
        $ledger->post($company, $owner, 'invoice', $id);
        $this->conflict(fn () => $ledger->payment($company, $owner, 'foreign-party', $secondParty, 'ar', $cash, '2026-12-22', '1'));
        $second->users()->attach($owner);
        Access::inCompany($second, fn () => $owner->assignRole('owner'));
        $this->conflict(fn () => $ledger->post($second, $owner, 'foreign-id', $id));
        $this->expectException(AuthorizationException::class);
        $ledger->post($second, $viewer, 'denied', $id);
    }

    public function test_money_rounds_half_up_per_line_and_rejects_bad_precision(): void
    {
        $this->assertSame('0.01', Money::line('1', '0.005', '0'));
        $this->assertSame('2.01', Money::line('2.5', '1.001', '0.497'));
        $this->assertSame('9999999999999999.99', Money::positive('9999999999999999.99'));
        $this->expectException(InvalidArgumentException::class);
        Money::positive('1.001');
    }

    private function workspace(string $role = 'owner'): array
    {
        $company = Company::create(['display_name' => 'Fictional ledger workspace']);
        $actor = User::factory()->create();
        $company->users()->attach($actor);
        Access::inCompany($company, static function () use ($actor, $role): void {
            Access::seedRoles();
            $actor->assignRole($role);
        });
        $party = DB::table('parties')->insertGetId(['company_id' => $company->id, 'name' => 'Fictional partner', 'customer' => true, 'supplier' => true]);
        $cash = DB::table('accounts')->insertGetId(['company_id' => $company->id, 'code' => 'cash-test', 'name' => 'Test cash', 'kind' => 'cash']);

        return [$company, $actor, $party, $cash];
    }

    private function invoice(Ledger $ledger, Company $company, User $owner, int $party): int
    {
        return $ledger->draft($company, $owner, $party, 'ar', 'invoice', '2026-12-22', '2026-12-31', items: [
            ['description' => 'Fictional order', 'quantity' => '1', 'unit_price' => '100000'],
        ]);
    }

    private function rows(string $table, Company $company): int
    {
        return DB::table($table)->where('company_id', $company->id)->count();
    }

    private function account(Company $company, string $code): int
    {
        return (int) DB::table('accounts')->where('company_id', $company->id)->where('code', $code)->value('id');
    }

    private function balanced(Company $company): void
    {
        foreach (DB::table('journal_entries')->where('company_id', $company->id)->get() as $entry) {
            $dr = $cr = '0.00';
            foreach (DB::table('journal_entry_lines')->where('journal_entry_id', $entry->id)->get() as $line) {
                if ($line->side === 'debit') {
                    $dr = bcadd($dr, (string) $line->amount, 2);
                } else {
                    $cr = bcadd($cr, (string) $line->amount, 2);
                }
            }
            $this->assertSame($dr, $cr);
            $this->assertGreaterThan(0, bccomp($dr, '0', 2));
        }
    }

    private function conflict(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected a ledger conflict.');
        } catch (LedgerConflict $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
    }
}
