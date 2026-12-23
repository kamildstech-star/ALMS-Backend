<?php

use App\Domain\Ledger\Ledger;
use App\Domain\Ledger\LedgerConflict;
use App\Domain\Workspace\Access;
use App\Models\Company;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->environment('testing') || getenv('ALMS_LEDGER_DISPOSABLE_MYSQL') !== '1' || DB::getDriverName() !== 'mysql'
    || ! str_starts_with((string) DB::selectOne('SELECT VERSION() AS version')->version, '8.4.')) {
    throw new RuntimeException('Run only against a disposable MySQL 8.4 CI database.');
}

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$ledger = new Ledger;
if (($argv[1] ?? '') === 'number-worker') {
    [, , $companyId, $ownerId, $document, $ready] = $argv;
    $company = Company::query()->findOrFail((int) $companyId);
    $owner = User::query()->findOrFail((int) $ownerId);
    DB::connection()->beforeExecuting(static function (string $sql) use ($ready): void {
        if (str_contains(strtolower($sql), 'from '.chr(96).'companies'.chr(96)) && str_contains(strtolower($sql), 'for update')) {
            touch($ready);
        }
    });
    $ledger->post($company, $owner, 'number-worker-post', (int) $document, 1);
    exit(0);
}
if (($argv[1] ?? '') === 'payment-worker') {
    [, , $companyId, $ownerId, $partyId, $cashId, $document, $ready] = $argv;
    $company = Company::query()->findOrFail((int) $companyId);
    $owner = User::query()->findOrFail((int) $ownerId);
    DB::connection()->beforeExecuting(static function (string $sql) use ($ready): void {
        if (str_contains(strtolower($sql), 'from '.chr(96).'companies'.chr(96)) && str_contains(strtolower($sql), 'for update')) {
            touch($ready);
        }
    });
    try {
        $ledger->payment($company, $owner, 'cash-race-loser', (int) $partyId, 'ar', (int) $cashId, '2026-12-28', '40000', [(int) $document => '40000'], method: 'cash');
        throw new RuntimeException('Concurrent receipt over-allocated.');
    } catch (LedgerConflict $e) {
        check(str_contains($e->getMessage(), 'outstanding obligation'), 'Concurrent receipt failed for the wrong reason.');
    }
    exit(0);
}
if (($argv[1] ?? '') === 'worker') {
    [, , $companyId, $ownerId, $payment, $obligation, $ready] = $argv;
    $company = Company::query()->findOrFail((int) $companyId);
    $owner = User::query()->findOrFail((int) $ownerId);
    DB::connection()->beforeExecuting(static function (string $sql) use ($ready): void {
        if (str_contains(strtolower($sql), 'from '.chr(96).'companies'.chr(96)) && str_contains(strtolower($sql), 'for update')) {
            touch($ready);
        }
    });
    try {
        $ledger->allocateAdvance($company, $owner, 'race-loser', (int) $payment, '2026-12-24', [(int) $obligation => '40000']);
        throw new RuntimeException('Concurrent losing request over-allocated.');
    } catch (LedgerConflict $e) {
        check(str_contains($e->getMessage(), 'outstanding obligation'), 'Worker failed for the wrong reason: '.$e->getMessage());
        echo "Concurrent allocation rejected as expected.\n";
    }

    exit(0);
}

$company = Company::create(['display_name' => 'Fictional MySQL concurrency fixture']);
$owner = User::factory()->create(['email' => 'race-'.Str::lower(Str::random(16)).'@example.test']);
$company->users()->attach($owner);
Access::inCompany($company, static function () use ($owner): void {
    Access::seedRoles();
    $owner->assignRole('owner');
});
$c = $company->id;
$party = DB::table('parties')->insertGetId(['company_id' => $c, 'name' => 'Fictional customer', 'customer' => true]);
$cash = DB::table('accounts')->insertGetId(['company_id' => $c, 'code' => 'test-cash', 'name' => 'Fictional cash', 'kind' => 'cash']);
$doc = $ledger->draft($company, $owner, $party, 'ar', 'invoice', '2026-12-22', '2026-12-31', items: [
    ['description' => 'Fictional item', 'quantity' => '1', 'unit_price' => '100000'],
]);
$ledger->post($company, $owner, 'invoice', $doc);
$ledger->payment($company, $owner, 'partial', $party, 'ar', $cash, '2026-12-23', '40000', [$doc => '40000']);
$advance = $ledger->payment($company, $owner, 'advance', $party, 'ar', $cash, '2026-12-23', '80000');
$payment = (int) DB::table('payments')->where('journal_entry_id', $advance)->value('id');
$tmp = sys_get_temp_dir().'/alms-lock-'.Str::random(16);
$worker = new Process([PHP_BINARY, __FILE__, 'worker', (string) $c, (string) $owner->id, (string) $payment, (string) $doc, $tmp], timeout: 25);
try {
    $winning = DB::transaction(function () use ($c, $ledger, $company, $owner, $payment, $doc, $worker, $tmp): int {
        // Session A has the exclusive row lock. Session B starts the same
        // locking SELECT while A still holds it; then A posts and commits.
        DB::table('companies')->where('id', $c)->lockForUpdate()->first();
        $worker->start();
        $deadline = microtime(true) + 12;
        while (! is_file($tmp) && $worker->isRunning() && microtime(true) < $deadline) {
            clearstatcache(true, $tmp);
            usleep(10000);
        }
        check(is_file($tmp), 'Worker did not reach the company lock: '.$worker->getErrorOutput());
        usleep(150000);
        check($worker->isRunning(), 'Worker passed the lock while another transaction held it.');

        return $ledger->allocateAdvance($company, $owner, 'race-winner', $payment, '2026-12-24', [$doc => '40000']);
    });
    check($worker->wait() === 0, $worker->getOutput().$worker->getErrorOutput());
    $advanceAccount = (int) DB::table('accounts')->where('company_id', $c)->where('code', 'system_customer_advance')->value('id');
    check($ledger->due($company, $owner, $doc, '2026-12-24') === '20000.00', 'Expected PKR 20,000 receivable.');
    check($ledger->balance($company, $owner, $advanceAccount, '2026-12-24') === '-40000.00', 'Expected PKR 40,000 customer advance liability.');
    check($ledger->balance($company, $owner, $cash, '2026-12-24') === '120000.00', 'Advance application must not move cash.');
    check($ledger->allocateAdvance($company, $owner, 'race-winner', $payment, '2026-12-24', [$doc => '40000']) === $winning, 'Replay must return the committed journal.');
    check(DB::table('journal_entries')->where('company_id', $c)->count() === 4, 'A duplicate journal was written.');
    check(DB::table('payment_allocations')->where('company_id', $c)->count() === 2, 'A duplicate allocation was written.');
    check(! DB::table('ledger_idempotency')->where('company_id', $c)->where('request_key', 'race-loser')->exists(), 'Losing request leaked a success marker.');

    $ledger->reverse($company, $owner, 'undo-winner', $winning, '2026-12-25', 'Fictional allocation correction');
    check($ledger->due($company, $owner, $doc, '2026-12-24') === '20000.00', 'Prior as-of receivable changed.');
    check($ledger->due($company, $owner, $doc, '2026-12-25') === '60000.00', 'Receivable must be restored.');
    check($ledger->balance($company, $owner, $advanceAccount, '2026-12-25') === '-80000.00', 'Advance liability must be restored.');
    check($ledger->balance($company, $owner, $cash, '2026-12-25') === '120000.00', 'Allocation reversal must not move cash.');
    check(DB::table('journal_entries')->where('company_id', $c)->count() === 5, 'Unexpected journal count.');

    $precisionCash = DB::table('accounts')->insertGetId(['company_id' => $c, 'code' => 'precision-cash', 'name' => 'Fictional precision check', 'kind' => 'cash']);
    $ledger->openingCash($company, $owner, 'precision-opening', $precisionCash, '2026-12-22', '9999999999999999.99');
    check($ledger->balance($company, $owner, $precisionCash, '2026-12-22') === '9999999999999999.99', 'MySQL decimal precision lost.');
    echo "MySQL 8.4: overlapping allocation, replay, dated reversal and exact DECIMAL precision passed.\n";
} finally {
    if ($worker->isRunning()) {
        $worker->stop();
    }
    if (is_file($tmp)) {
        unlink($tmp);
    }
}

$first = $ledger->draft($company, $owner, $party, 'ar', 'invoice', '2026-12-26', '2026-12-31', items: [
    ['description' => 'Numbering fixture A', 'quantity' => '1', 'unit_price' => '10'],
]);
$second = $ledger->draft($company, $owner, $party, 'ar', 'invoice', '2026-12-26', '2026-12-31', items: [
    ['description' => 'Numbering fixture B', 'quantity' => '1', 'unit_price' => '20'],
]);
$ready = sys_get_temp_dir().'/alms-number-'.Str::random(16);
$numberWorker = new Process([PHP_BINARY, __FILE__, 'number-worker', (string) $c, (string) $owner->id, (string) $second, $ready], timeout: 25);
try {
    $firstEntry = DB::transaction(function () use ($c, $ledger, $company, $owner, $first, $numberWorker, $ready): int {
        DB::table('companies')->where('id', $c)->lockForUpdate()->first();
        $numberWorker->start();
        $deadline = microtime(true) + 12;
        while (! is_file($ready) && $numberWorker->isRunning() && microtime(true) < $deadline) {
            clearstatcache(true, $ready);
            usleep(10000);
        }
        check(is_file($ready), 'Second invoice did not reach company lock.');
        usleep(150000);
        check($numberWorker->isRunning(), 'Second invoice bypassed the company lock.');

        return $ledger->post($company, $owner, 'number-parent-post', $first, 1);
    });
    check($numberWorker->wait() === 0, $numberWorker->getErrorOutput());
    $secondEntry = (int) DB::table('obligations')->where('id', $second)->value('journal_entry_id');
    $a = DB::table('journal_entries')->where('id', $firstEntry)->first();
    $b = DB::table('journal_entries')->where('id', $secondEntry)->first();
    check($a->number !== $b->number && $b->sequence === $a->sequence + 1, 'Concurrent issue numbers are not unique and sequential.');
    check($ledger->post($company, $owner, 'number-parent-post', $first, 1) === $firstEntry, 'Numbering replay failed.');
    check($ledger->post($company, $owner, 'number-worker-post', $second, 1) === $secondEntry, 'Worker numbering replay failed.');
    echo 'MySQL 8.4: concurrent invoice numbering and posting replay passed.\\n';
} finally {
    if ($numberWorker->isRunning()) {
        $numberWorker->stop();
    }
    if (is_file($ready)) {
        unlink($ready);
    }
}

$raceDoc = $ledger->draft($company, $owner, $party, 'ar', 'invoice', '2026-12-27', '2026-12-31', items: [
    ['description' => 'Concurrent cash fixture', 'quantity' => '1', 'unit_price' => '60000'],
]);
$ledger->post($company, $owner, 'cash-race-doc', $raceDoc);
$beforeCash = $ledger->balance($company, $owner, $cash, '2026-12-28');
$ready = sys_get_temp_dir().'/alms-receipt-'.Str::random(16);
$cashWorker = new Process([PHP_BINARY, __FILE__, 'payment-worker', (string) $c, (string) $owner->id, (string) $party, (string) $cash, (string) $raceDoc, $ready], timeout: 25);
try {
    $winner = DB::transaction(function () use ($c, $ledger, $company, $owner, $party, $cash, $raceDoc, $cashWorker, $ready): int {
        DB::table('companies')->where('id', $c)->lockForUpdate()->first();
        $cashWorker->start();
        $deadline = microtime(true) + 12;
        while (! is_file($ready) && $cashWorker->isRunning() && microtime(true) < $deadline) {
            clearstatcache(true, $ready);
            usleep(10000);
        }
        check(is_file($ready), 'Second receipt did not reach the company lock.');
        usleep(150000);
        check($cashWorker->isRunning(), 'Second receipt bypassed the lock.');

        return $ledger->payment($company, $owner, 'cash-race-winner', $party, 'ar', $cash, '2026-12-28', '40000', [$raceDoc => '40000'], method: 'cash');
    });
    check($cashWorker->wait() === 0, $cashWorker->getErrorOutput());
    check($ledger->due($company, $owner, $raceDoc, '2026-12-28') === '20000.00', 'Concurrent receipt due is wrong.');
    check($ledger->balance($company, $owner, $cash, '2026-12-28') === bcadd($beforeCash, '40000', 2), 'Losing receipt corrupted cash.');
    check($ledger->payment($company, $owner, 'cash-race-winner', $party, 'ar', $cash, '2026-12-28', '40000', [$raceDoc => '40000'], method: 'cash') === $winner, 'Receipt replay failed.');
    check(! DB::table('ledger_idempotency')->where('company_id', $c)->where('request_key', 'cash-race-loser')->exists(), 'Losing receipt leaked replay marker.');
    check(DB::table('payment_allocations')->where('company_id', $c)->where('obligation_id', $raceDoc)->count() === 1, 'Concurrent receipt duplicated allocation.');
    echo "MySQL 8.4: overlapping direct receipts and payment replay passed.\n";
} finally {
    if ($cashWorker->isRunning()) {
        $cashWorker->stop();
    }
    if (is_file($ready)) {
        unlink($ready);
    }
}
