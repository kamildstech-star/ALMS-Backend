<?php

use App\Http\Controllers\DirectoryController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\FinancialReportController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\ReportingController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Middleware\CompanyContext;
use Illuminate\Support\Facades\Route;

Route::get('/health', ReadinessController::class);
Route::get('/auth/config', [WorkspaceController::class, 'configuration']);
Route::middleware(['auth:web'])->group(function (): void {
    Route::post('/company', [WorkspaceController::class, 'selectCompany']);
    Route::middleware(CompanyContext::class)->group(function (): void {
        Route::get('/report-options', [FinancialReportController::class, 'options']);
        Route::get('/reports/{report}', [FinancialReportController::class, 'index'])->middleware('throttle:60,1');
        Route::get('/reports/{report}/print', [FinancialReportController::class, 'print'])->middleware('throttle:30,1');
        Route::post('/exports', [FinancialReportController::class, 'createExport'])->middleware('throttle:10,1');
        Route::get('/exports/{id}', [FinancialReportController::class, 'exportStatus'])->whereUuid('id');
        Route::get('/exports/{id}/download', [FinancialReportController::class, 'download'])->whereUuid('id');
        Route::get('/dashboard', [ReportingController::class, 'dashboard']);
        Route::get('/journal/{record}', [ReportingController::class, 'journal'])->whereNumber('record');
        foreach (['parties', 'accounts'] as $directory) {
            Route::prefix($directory)->name('directory.'.$directory.'.')->group(function (): void {
                Route::get('/', [DirectoryController::class, 'index'])->name('index');
                Route::post('/', [DirectoryController::class, 'create'])->name('create');
                Route::get('/{record}', [DirectoryController::class, 'show'])->whereNumber('record')->name('show');
                Route::patch('/{record}', [DirectoryController::class, 'update'])->whereNumber('record')->name('update');
                Route::patch('/{record}/status', [DirectoryController::class, 'status'])->whereNumber('record')->name('status');
                Route::get('/{record}/ledger', [DirectoryController::class, 'statement'])->whereNumber('record')->name('ledger');
                Route::get('/{record}/ledger/export', [DirectoryController::class, 'export'])->whereNumber('record')->name('export');
            });
        }
        foreach (['invoices', 'bills', 'obligations'] as $documents) {
            Route::prefix($documents)->name('documents.'.$documents.'.')->group(function (): void {
                Route::get('/', [DocumentController::class, 'index'])->name('index');
                Route::post('/', [DocumentController::class, 'create'])->name('create');
                Route::get('/{record}', [DocumentController::class, 'show'])->whereNumber('record')->name('show');
                Route::patch('/{record}', [DocumentController::class, 'update'])->whereNumber('record')->name('update');
                Route::post('/{record}/void', [DocumentController::class, 'void'])->whereNumber('record')->name('void');
                Route::post('/{record}/post', [DocumentController::class, 'post'])->whereNumber('record')->name('post');
                Route::post('/{record}/credit', [DocumentController::class, 'credit'])->whereNumber('record')->name('credit');
                Route::post('/{record}/reverse', [DocumentController::class, 'reverse'])->whereNumber('record')->name('reverse');
                Route::post('/{record}/credits/{credit}/reverse', [DocumentController::class, 'reverseCredit'])->whereNumber(['record', 'credit'])->name('reverseCredit');
                Route::get('/{record}/pdf', [DocumentController::class, 'paper'])->whereNumber('record')->name('pdf');
                Route::get('/{record}/print', [DocumentController::class, 'paper'])->whereNumber('record')->name('print');
            });
        }
        Route::prefix('payments')->name('payments.')->group(function (): void {
            Route::get('/', [PaymentController::class, 'index'])->name('index');
            Route::post('/', [PaymentController::class, 'create'])->name('create');
            Route::get('/eligible', [PaymentController::class, 'eligible'])->name('eligible');
            Route::get('/{record}', [PaymentController::class, 'show'])->whereNumber('record')->name('show');
            Route::post('/{record}/allocate', [PaymentController::class, 'allocate'])->whereNumber('record')->name('allocate');
            Route::post('/{record}/refund', [PaymentController::class, 'refund'])->whereNumber('record')->name('refund');
            Route::post('/{record}/reverse', [PaymentController::class, 'reverse'])->whereNumber('record')->name('reverse');
            Route::post('/{record}/allocations/{allocation}/reverse', [PaymentController::class, 'reverseAllocation'])->whereNumber(['record', 'allocation'])->name('reverseAllocation');
            Route::get('/{record}/pdf', [PaymentController::class, 'paper'])->whereNumber('record')->name('pdf');
            Route::get('/{record}/print', [PaymentController::class, 'paper'])->whereNumber('record')->name('print');
        });
        Route::get('/me', [WorkspaceController::class, 'me']);
        Route::get('/settings', [WorkspaceController::class, 'settings']);
        Route::patch('/settings', [WorkspaceController::class, 'updateSettings']);
        Route::get('/settings/logo', [WorkspaceController::class, 'logo']);
        Route::post('/settings/logo', [WorkspaceController::class, 'uploadLogo']);
        Route::get('/users', [WorkspaceController::class, 'users']);
        Route::post('/users', [WorkspaceController::class, 'createUser']);
        Route::patch('/users/{member}/role', [WorkspaceController::class, 'updateRole'])->whereNumber('member');
    });
});
