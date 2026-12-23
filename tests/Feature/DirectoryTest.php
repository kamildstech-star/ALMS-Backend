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

final class DirectoryTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost']]);
        $this->withHeader('Origin', 'http://localhost');
    }

    public function test_dual_party_openings_replay_rename_and_statement_export(): void
    {
        [$company, $owner] = $this->workspace('owner');
        $this->actingAs($owner, 'web');
        $input = $this->party('dual-opening', [
            'supplier' => true, 'opening_ar' => '5000', 'opening_ap' => '25000',
            'opening_date' => '2020-01-01', 'phone' => '123', 'due_terms_days' => 30,
        ]);
        $id = $this->postJson('/api/v1/parties', $input)->assertCreated()
            ->assertJsonPath('data.balances.ar', '5000.00')->assertJsonPath('data.balances.ap', '25000.00')->json('data.id');
        $this->postJson('/api/v1/parties', $input)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/parties', array_replace($input, ['opening_ar' => '5001']))->assertConflict();
        $this->assertSame(1, DB::table('parties')->where('company_id', $company->id)->count());
        $this->assertSame(2, DB::table('journal_entries')->where('company_id', $company->id)->count());
        $this->patchJson('/api/v1/parties/'.$id, $this->party('ignored', ['name' => 'Renamed partner', 'supplier' => true]))
            ->assertOk()->assertJsonPath('data.balances.ar', '5000.00')->assertJsonPath('data.balances.ap', '25000.00');
        $this->getJson('/api/v1/parties?search=Renamed&type=both&per_page=1')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/parties?search=%25')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/parties/'.$id)->assertOk()->assertJsonPath('data.documents.data.0.amount', '25000.00');
        $this->getJson('/api/v1/parties/'.$id.'/ledger?as_of=2019-12-31')->assertOk()->assertJsonPath('balances.ar', '0.00');
        $this->getJson('/api/v1/parties/'.$id.'/ledger?as_of=2020-01-01&per_page=1')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.running', '5000.00')->assertJsonPath('balances.ap', '25000.00');
        $this->getJson('/api/v1/parties/'.$id.'/ledger?as_of=2020-01-01&per_page=1&page=2')->assertOk()->assertJsonPath('data.0.running', '25000.00');
        $export = $this->get('/api/v1/parties/'.$id.'/ledger/export?as_of=2020-01-01')->assertOk();
        $this->assertStringContainsString('5000.00', $export->streamedContent());
        $this->assertDatabaseHas('audit_logs', ['company_id' => $company->id, 'event' => 'directory.statement_exported']);
        $this->patchJson('/api/v1/parties/'.$id.'/status', ['archived' => true])->assertConflict()->assertJsonPath('message', 'Settle the balance or advance before archiving.');
        $this->patchJson('/api/v1/parties/'.$id, $this->party('ignored', ['name' => 'Renamed partner', 'customer' => false, 'supplier' => true]))->assertConflict();
        $this->patchJson('/api/v1/parties/'.$id, $this->party('ignored', ['supplier' => true, 'opening_ar' => '1']))->assertUnprocessable();
    }

    public function test_account_history_nonzero_archive_guard_and_read_only_control_accounts(): void
    {
        [$company, $owner] = $this->workspace('owner');
        $this->actingAs($owner, 'web');
        $input = ['name' => 'Fictional bank', 'code' => 'BANK-01', 'kind' => 'bank', 'idempotency_key' => 'bank-one',
            'opening_cash' => '50000', 'opening_date' => '2020-01-01'];
        $id = $this->postJson('/api/v1/accounts', $input)->assertCreated()->assertJsonPath('data.balances.cash', '50000.00')->json('data.id');
        $this->postJson('/api/v1/accounts', $input)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/accounts', array_replace($input, ['idempotency_key' => 'new-key']))->assertUnprocessable();
        $this->postJson('/api/v1/accounts', array_replace($input, ['code' => 'SYSTEM_ar', 'idempotency_key' => 'reserved']))->assertUnprocessable();
        $this->getJson('/api/v1/accounts?type=bank')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
        $equity = DB::table('accounts')->where('company_id', $company->id)->where('code', 'system_equity')->value('id');
        $this->getJson('/api/v1/accounts/'.$equity)->assertNotFound();
        $this->getJson('/api/v1/accounts/'.$id.'/ledger')->assertOk()->assertJsonPath('data.0.running', '50000.00');
        $this->patchJson('/api/v1/accounts/'.$id.'/status', ['archived' => true])->assertConflict();
        $entry = DB::table('journal_entries')->where('company_id', $company->id)->where('operation', 'opening_cash')->value('id');
        (new Ledger)->reverse($company, $owner, 'reverse-opening', $entry, '2020-01-02', 'Fictional correction to zero');
        $this->patchJson('/api/v1/accounts/'.$id.'/status', ['archived' => true])->assertOk()->assertJsonPath('data.balances.cash', '0.00');
        $this->getJson('/api/v1/accounts?status=archived')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/accounts/'.$id.'/ledger')->assertOk()->assertJsonPath('meta.total', 2);
        $this->patchJson('/api/v1/accounts/'.$id.'/status', ['archived' => false])->assertOk()->assertJsonPath('data.archived_at', null);
    }

    public function test_roles_company_scope_and_accounting_authority(): void
    {
        [$company, $owner] = $this->workspace('owner');
        [$other, $viewer] = $this->workspace('viewer');
        $staff = User::factory()->create();
        $company->users()->attach($staff);
        Access::inCompany($company, fn () => $staff->assignRole('staff'));
        $this->actingAs($owner, 'web');
        $id = $this->postJson('/api/v1/parties', $this->party('new-party'))->assertCreated()->json('data.id');
        $this->actingAs($viewer, 'web')->withSession(['company_id' => $other->id]);
        $this->getJson('/api/v1/parties/'.$id)->assertNotFound();
        $this->getJson('/api/v1/parties/'.$id.'/ledger')->assertNotFound();
        $this->postJson('/api/v1/parties', $this->party('viewer-cannot'))->assertForbidden();
        $this->actingAs($staff, 'web')->withSession(['company_id' => $company->id]);
        $this->postJson('/api/v1/parties', $this->party('staff-opening', ['opening_ar' => '10', 'opening_date' => '2020-01-01']))->assertForbidden();
        $this->postJson('/api/v1/parties', $this->party('staff-no-opening', ['name' => 'Staff record']))->assertCreated();
        $this->patchJson('/api/v1/parties/'.$id.'/status', ['archived' => true])->assertForbidden();
        $this->get('/api/v1/parties/'.$id.'/ledger/export')->assertForbidden();
        $this->getJson('/api/v1/parties/'.$id)->assertOk();
        $this->actingAs($owner, 'web')->withSession(['company_id' => $company->id]);
        $this->patchJson('/api/v1/parties/'.$id.'/status', ['archived' => true])->assertOk();
        $this->getJson('/api/v1/parties/'.$id.'/ledger')->assertOk()->assertJsonPath('balances.ar', '0.00');
        $this->patchJson('/api/v1/parties/'.$id.'/status', ['archived' => false])->assertOk()->assertJsonPath('data.archived_at', null);
    }

    public function test_opening_create_rolls_back_as_a_unit_and_future_obligations_block_archive(): void
    {
        [$company, $owner] = $this->workspace('owner');
        $this->actingAs($owner, 'web');
        $this->postJson('/api/v1/parties', $this->party('invalid', ['opening_ap' => '100', 'opening_date' => '2020-01-01']))->assertUnprocessable();
        $this->assertSame(0, DB::table('parties')->where('company_id', $company->id)->count());

        $enable = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$enable): void {
            if ($enable && preg_match('/^insert into .directory_requests./i', $sql)) {
                throw new \RuntimeException('Injected directory replay persistence failure.');
            }
        });
        $input = $this->party('rollback-key', ['supplier' => true, 'opening_ar' => '5', 'opening_ap' => '25', 'opening_date' => '2020-01-01']);
        try {
            $this->postJson('/api/v1/parties', $input)->assertStatus(500);
        } finally {
            $enable = false;
        }
        foreach (['parties', 'obligations', 'journal_entries', 'directory_requests', 'ledger_idempotency', 'ledger_sequences'] as $table) {
            $this->assertSame(0, DB::table($table)->where('company_id', $company->id)->count(), $table);
        }
        $this->postJson('/api/v1/parties', $input)->assertCreated();
        $id = $this->postJson('/api/v1/parties', $this->party('future', ['name' => 'Future partner', 'opening_ar' => '10', 'opening_date' => '2090-01-01']))->assertCreated()
            ->assertJsonPath('data.balances.ar', '0.00')->json('data.id');
        $this->patchJson('/api/v1/parties/'.$id.'/status', ['archived' => true])->assertConflict();
    }

    public function test_archive_retains_settled_party_history_and_advance_alone_blocks_it(): void
    {
        [$company, $owner] = $this->workspace('owner');
        $this->actingAs($owner, 'web');
        $id = $this->postJson('/api/v1/parties', $this->party('retained', ['opening_ar' => '50', 'opening_date' => '2020-01-01']))
            ->assertCreated()->json('data.id');
        $cash = $this->postJson('/api/v1/accounts', ['name' => 'Fixture cash', 'code' => 'fixture', 'kind' => 'cash', 'idempotency_key' => 'new-cash'])
            ->assertCreated()->json('data.id');
        $ledger = new Ledger;
        $opening = DB::table('obligations')->where('company_id', $company->id)->where('party_id', $id)->value('journal_entry_id');
        $ledger->reverse($company, $owner, 'reverse-before-archive', $opening, '2020-01-02', 'Fictional reversal');
        $entry = $ledger->payment($company, $owner, 'unapplied', $id, 'ar', $cash, '2020-01-03', '10');
        $this->patchJson('/api/v1/parties/'.$id.'/status', ['archived' => true])->assertConflict();
        $payment = DB::table('payments')->where('journal_entry_id', $entry)->value('id');
        $ledger->refund($company, $owner, 'refund-before-archive', $payment, $cash, '2020-01-04', '10');
        $this->patchJson('/api/v1/parties/'.$id.'/status', ['archived' => true])->assertOk()->assertJsonPath('data.balances.ar', '0.00');
        $this->getJson('/api/v1/parties/'.$id.'/ledger?as_of=2020-01-01')->assertOk()->assertJsonPath('balances.ar', '50.00');
        $this->getJson('/api/v1/parties/'.$id.'/ledger')->assertOk()->assertJsonPath('meta.total', 4);
    }

    private function workspace(string $role): array
    {
        $company = Company::create(['display_name' => 'Fictional directory workspace']);
        $actor = User::factory()->create(['email' => Str::uuid().'@example.test']);
        $company->users()->attach($actor);
        Access::inCompany($company, static function () use ($actor, $role): void {
            Access::seedRoles();
            $actor->assignRole($role);
        });

        return [$company, $actor];
    }

    private function party(string $key, array $overrides = []): array
    {
        return array_replace(['name' => 'Fictional partner', 'customer' => true, 'supplier' => false,
            'due_terms_days' => 0, 'idempotency_key' => $key], $overrides);
    }
}
