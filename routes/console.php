<?php

use App\Domain\Reporting\ReportExport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('alms:exports:prune', function (): void {
    foreach (DB::table('report_exports')->where('expires_at', '<=', now())->orderBy('id')->lazyById(500) as $row) {
        $path = ReportExport::path($row->id, $row->format);
        if (! is_file($path) || unlink($path)) {
            DB::table('report_exports')->where('id', $row->id)->where('expires_at', '<=', now())->delete();
        }
    }
    foreach (glob(ReportExport::directory().'/*') ?: [] as $path) {
        if (preg_match('/\A([a-f0-9-]{36})\.(csv|xlsx|pdf)\z/', basename($path), $match) && is_file($path) && filemtime($path) < time() - 86400
            && ! DB::table('report_exports')->where('id', $match[1])->exists()) {
            unlink($path);
        }
    }
})->purpose('Remove expired and abandoned private report exports');

Schedule::command('alms:exports:prune')->hourly()->withoutOverlapping();
