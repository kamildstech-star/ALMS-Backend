<?php

use App\Domain\Workspace\Access;
use App\Models\Company;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->environment('testing') || ! getenv('ALMS_BROWSER_OWNER_PASSWORD')) {
    throw new RuntimeException('Only run in disposable browser CI.');
}
DB::transaction(function (): void {
    if (Company::query()->exists() || User::query()->exists()) {
        throw new RuntimeException('The disposable test database is not empty.');
    }
    $company = Company::create(['display_name' => 'CI Workspace']);
    $owner = User::create([
        'name' => 'CI Owner',
        'email' => 'ci-owner@example.test',
        'password' => getenv('ALMS_BROWSER_OWNER_PASSWORD'),
    ]);
    $company->users()->attach($owner);
    $reportOwner = User::create([
        'name' => 'CI Reports Owner',
        'email' => 'ci-report-owner@example.test',
        'password' => getenv('ALMS_BROWSER_OWNER_PASSWORD'),
    ]);
    $company->users()->attach($reportOwner);
    Access::inCompany($company, function () use ($owner, $reportOwner): void {
        Access::seedRoles();
        $owner->assignRole('owner');
        $reportOwner->assignRole('owner');
    });
});
