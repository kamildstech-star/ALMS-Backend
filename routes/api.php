<?php

use App\Http\Controllers\DirectoryController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Middleware\CompanyContext;
use Illuminate\Support\Facades\Route;

Route::get('/health', ReadinessController::class);
Route::get('/auth/config', [WorkspaceController::class, 'configuration']);
Route::middleware(['auth:web'])->group(function (): void {
    Route::post('/company', [WorkspaceController::class, 'selectCompany']);
    Route::middleware(CompanyContext::class)->group(function (): void {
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
