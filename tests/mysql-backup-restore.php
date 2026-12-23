<?php

use App\Domain\Directory\Statements;
use App\Domain\Ledger\Ledger;
use App\Domain\Reporting\ReportRead;
use App\Domain\Workspace\Access;
use App\Models\Company;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->environment('testing') || getenv('ALMS_LEDGER_DISPOSABLE_MYSQL') !== '1' || DB::getDriverName() !== 'mysql'
    || ! str_starts_with((string) DB::selectOne('SELECT VERSION() AS version')->version, '8.4.')) {
    throw new RuntimeException('Only run against disposable MySQL 8.4.');
}

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function logo(int $color): string
{
    $image = imagecreatetruecolor(48, 20);
    imagefill($image, 0, 0, $color);
    ob_start();
    imagepng($image);

    return ob_get_clean();
}

$ledger = new Ledger;
$disk = Storage::disk('local');
$exportId = 'de121212-1212-4212-8212-121212121212';
if (($argv[1] ?? '') === 'seed') {
    $company = Company::create(['display_name' => 'Fictional backup drill']);
    $owner = User::factory()->create(['email' => 'backup-drill@example.test']);
    $company->users()->attach($owner);
    Access::inCompany($company, function () use ($owner): void {
        Access::seedRoles();
        $owner->assignRole('owner');
    });
    $party = DB::table('parties')->insertGetId(['company_id' => $company->id, 'name' => 'Fictional client', 'customer' => true]);
    $cash = DB::table('accounts')->insertGetId(['company_id' => $company->id, 'name' => 'Fictional bank', 'kind' => 'bank', 'code' => 'drill-bank']);
    $path = 'companies/'.$company->id.'/logos/current.png';
    check($disk->put($path, logo(0x110022)), 'Store logo A');
    $company->forceFill(['logo_path' => $path])->save();
    $doc = $ledger->draft($company, $owner, $party, 'ar', 'invoice', '2020-01-01', '2020-01-31', items: [
        ['description' => 'Backup drill invoice', 'quantity' => '1', 'unit_price' => '100000'],
    ]);
    $ledger->post($company, $owner, 'drill-post', $doc);
    $ledger->payment($company, $owner, 'drill-receipt', $party, 'ar', $cash, '2020-01-02', '40000', [$doc => '40000']);
    check($disk->put($path, logo(0x330044)), 'Store replacement logo B');
    DB::table('report_exports')->insert(['id' => $exportId, 'company_id' => $company->id, 'actor_id' => $owner->id, 'report' => 'receivables', 'format' => 'csv', 'filters' => '{}', 'totals' => '{}', 'snapshot_hash' => str_repeat('a', 64), 'row_count' => 1, 'created_at' => now(), 'expires_at' => now()->subMinute()]);
    check($disk->put('report-exports/'.$exportId.'.csv', 'Fictional expired report'), 'Store export fixture');
    DB::table('sessions')->insert(['id' => 'drill-session', 'user_id' => $owner->id, 'payload' => 'fixture', 'last_activity' => time()]);
    echo "Backup fixture seeded.\n";
    exit(0);
}

check(($argv[1] ?? '') === 'verify', 'Specify verify');
$owner = User::where('email', 'backup-drill@example.test')->sole();
$company = $owner->companies()->sole();
$doc = DB::table('obligations')->where('company_id', $company->id)->sole();
$party = $doc->party_id;
$cash = DB::table('accounts')->where('company_id', $company->id)->where('code', 'drill-bank')->value('id');
check($disk->get($company->logo_path) === logo(0x330044), 'Current logo B restored');
check($doc->issued_logo === 'data:image/png;base64,'.base64_encode(logo(0x110022)), 'Frozen logo A restored');
check($ledger->due($company, $owner, $doc->id, '2020-01-01') === '100000.00', 'Historical due restored');
check($ledger->due($company, $owner, $doc->id, '2020-01-02') === '60000.00', 'Partial receipt restored');
$before = DB::table('journal_entries')->where('company_id', $company->id)->count();
$receipt = $ledger->payment($company, $owner, 'drill-receipt', $party, 'ar', $cash, '2020-01-02', '40000', [$doc->id => '40000']);
check(DB::table('payments')->where('company_id', $company->id)->where('journal_entry_id', $receipt)->exists(), 'Receipt replay returns original');
check(DB::table('journal_entries')->where('company_id', $company->id)->count() === $before, 'No duplicate receipt');
foreach (app(ReportRead::class)->read($company, 'reconciliation', ['to' => '2020-01-02'])['rows'] as $row) {
    check($row['difference'] === '0.00', 'Restored reconciliation mismatch');
}
check(! DB::table('sessions')->exists(), 'Old sessions invalidated');
check(! DB::table('report_exports')->exists() && ! $disk->exists('report-exports/'.$exportId.'.csv'), 'Old export invalidated');
$new = $ledger->draft($company, $owner, $party, 'ar', 'invoice', '2020-01-03', '2020-01-31', items: [
    ['description' => 'New invoice after recovery', 'quantity' => '1', 'unit_price' => '50'],
]);
$newEntry = $ledger->post($company, $owner, 'drill-new-post', $new);
$journal = DB::table('journal_entries')->where('id', $newEntry)->sole();
check($journal->sequence > DB::table('journal_entries')->where('id', $doc->journal_entry_id)->value('sequence'), 'Sequence continuity');
check(DB::table('obligations')->where('id', $new)->value('issued_logo') === 'data:image/png;base64,'.base64_encode(logo(0x330044)), 'New issue uses logo B');
$statements = new Statements;
check($statements->balancesForPage($company->id, 'parties', [$party], '2020-01-03')[$party] === $statements->balances($company->id, 'parties', $party, '2020-01-03'), 'Bulk balance matches chronological statement');
$plan = DB::select('EXPLAIN SELECT l.party_id, SUM(l.amount) FROM journal_entry_lines l JOIN journal_entries j ON j.id = l.journal_entry_id AND j.company_id = l.company_id WHERE l.company_id = ? AND l.party_id = ? AND j.business_date <= ? GROUP BY l.party_id', [$company->id, $party, '2020-01-03']);
echo 'MySQL EXPLAIN: '.json_encode($plan, JSON_THROW_ON_ERROR)."\n";
echo "Restore verified: frozen and current logos, historical due, idempotency, reconciliation, export/session invalidation, new posting and bulk balances.\n";
