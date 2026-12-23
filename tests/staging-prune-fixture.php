<?php

use App\Domain\Reporting\ReportExport;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->environment('testing') || getenv('ALMS_STAGE_DISPOSABLE') !== '1' || DB::getDriverName() !== 'mysql') {
    throw new RuntimeException('Only run against the disposable staging database.');
}
if (($argv[1] ?? '') === 'expire') {
    $export = DB::table('report_exports')->where('format', 'xlsx')->sole();
    if (! is_file(ReportExport::path($export->id, $export->format))) {
        throw new RuntimeException('Expected the generated staging report file.');
    }
    DB::table('report_exports')->where('id', $export->id)->update(['expires_at' => now()->subMinute()]);
    file_put_contents(sys_get_temp_dir().'/alms-stage-expired-id', $export->id);
    echo "Expired fictional export for scheduler check.\n";
} elseif (($argv[1] ?? '') === 'verify') {
    $id = file_get_contents(sys_get_temp_dir().'/alms-stage-expired-id');
    if (DB::table('report_exports')->where('id', $id)->exists() || is_file(ReportExport::path($id, 'xlsx'))) {
        throw new RuntimeException('Export cleanup failed.');
    }
    echo "Expired export metadata and file pruned by scheduler service.\n";
} else {
    throw new RuntimeException('Specify expire or verify.');
}
