<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\DailyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\LtController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RuleController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WeeklyController;
use Illuminate\Support\Facades\Route;

Route::pattern('id', '[0-9]{1,18}');
Route::pattern('record', '[0-9]{1,18}');
Route::pattern('entry', '[0-9]{1,18}');
Route::pattern('user', '[0-9]{1,18}');

Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'show'])->name('login');
    Route::post('login', [LoginController::class, 'login']);
});

Route::middleware('app')->group(function () {
    Route::post('logout', [LoginController::class, 'logout'])->name('logout');
    Route::get('account', [AccountController::class, 'show'])->name('account');
    Route::put('account', [AccountController::class, 'update'])->name('account.update');

    Route::get('/', DashboardController::class)->name('dashboard');

    Route::get('employees', [EmployeeController::class, 'index'])->name('employees.index');
    Route::get('employees/new', [EmployeeController::class, 'create'])->name('employees.create');
    Route::post('employees', [EmployeeController::class, 'store'])->name('employees.store');
    Route::get('employees/{id}/edit', [EmployeeController::class, 'edit'])->name('employees.edit');
    Route::put('employees/{id}', [EmployeeController::class, 'update'])->name('employees.update');
    Route::get('employees/{id}/work', [EmployeeController::class, 'work'])->name('employees.work');

    Route::get('lts', [LtController::class, 'index'])->name('lts.index');
    Route::get('lts/new', [LtController::class, 'create'])->name('lts.create');
    Route::post('lts', [LtController::class, 'store'])->name('lts.store');
    Route::get('lts/{id}/edit', [LtController::class, 'edit'])->name('lts.edit');
    Route::put('lts/{id}', [LtController::class, 'update'])->name('lts.update');
    Route::get('lts/{id}/work', [LtController::class, 'work'])->name('lts.work');

    Route::get('stitch-rates', [RuleController::class, 'rates'])->name('rates.index');
    Route::get('bonus-rules', [RuleController::class, 'slabs'])->name('slabs.index');

    Route::get('daily', [DailyController::class, 'index'])->name('daily');
    Route::post('daily/attendance', [DailyController::class, 'attendance'])->name('daily.attendance');
    Route::post('daily/mark-present', [DailyController::class, 'markPresent'])->name('daily.mark-present');
    Route::post('daily/finalize-day', [DailyController::class, 'finalizeDay'])->name('daily.finalize-day');
    Route::delete('daily/{record}/attendance', [DailyController::class, 'clearAttendance'])->name('daily.clear');
    Route::post('daily/{record}/entries', [DailyController::class, 'addEntry'])->name('daily.entries.store');
    Route::put('daily/{record}/entries/{entry}', [DailyController::class, 'updateEntry'])->name('daily.entries.update');
    Route::delete('daily/{record}/entries/{entry}', [DailyController::class, 'deleteEntry'])->name('daily.entries.destroy');
    Route::post('daily/{record}/finalize', [DailyController::class, 'finalize'])->name('daily.finalize');
    Route::get('daily/{record}/confirm', [DailyController::class, 'confirm'])->name('daily.confirm');
    Route::get('daily/{record}/history', [DailyController::class, 'history'])->name('daily.history');

    Route::get('weekly', [WeeklyController::class, 'index'])->name('weekly');

    Route::get('stock', [StockController::class, 'index'])->name('stock.index');
    Route::get('stock/items', [StockController::class, 'items'])->name('stock.items');
    Route::get('stock/items/new', [StockController::class, 'createItem'])->name('stock.items.create');
    Route::post('stock/items', [StockController::class, 'storeItem'])->name('stock.items.store');
    Route::get('stock/items/{id}/edit', [StockController::class, 'editItem'])->name('stock.items.edit');
    Route::put('stock/items/{id}', [StockController::class, 'updateItem'])->name('stock.items.update');
    Route::get('stock/add', [StockController::class, 'addForm'])->name('stock.add');
    Route::post('stock/add', [StockController::class, 'add'])->name('stock.add.store');
    Route::get('stock/give', [StockController::class, 'giveForm'])->name('stock.give');
    Route::post('stock/give', [StockController::class, 'give'])->name('stock.give.store');

    Route::get('reports', [ReportController::class, 'index'])->name('reports');
    Route::get('reports/export', [ReportController::class, 'export'])->name('reports.export');
    Route::get('settings', [SettingsController::class, 'show'])->name('settings');

    // Administrators only: rules and money, corrections, backups and user accounts.
    Route::middleware('can:admin')->group(function () {
        Route::get('stitch-rates/new', [RuleController::class, 'rateForm'])->name('rates.create');
        Route::post('stitch-rates', [RuleController::class, 'saveRate'])->name('rates.store');
        Route::get('stitch-rates/{id}/edit', [RuleController::class, 'rateForm'])->name('rates.edit');
        Route::put('stitch-rates/{id}', [RuleController::class, 'saveRate'])->name('rates.update');
        Route::get('bonus-rules/new', [RuleController::class, 'slabForm'])->name('slabs.create');
        Route::post('bonus-rules', [RuleController::class, 'saveSlab'])->name('slabs.store');
        Route::get('bonus-rules/{id}/edit', [RuleController::class, 'slabForm'])->name('slabs.edit');
        Route::put('bonus-rules/{id}', [RuleController::class, 'saveSlab'])->name('slabs.update');
        Route::post('settings/puffy', [SettingsController::class, 'puffy'])->name('settings.puffy');

        Route::get('daily/{record}/reopen', [DailyController::class, 'reopenForm'])->name('daily.reopen');
        Route::post('daily/{record}/reopen', [DailyController::class, 'reopen']);
        Route::post('weekly/payments', [WeeklyController::class, 'pay'])->name('weekly.pay');

        Route::get('stock/purchases/{id}/edit', [StockController::class, 'editPurchase'])->name('stock.purchases.edit');
        Route::put('stock/purchases/{id}', [StockController::class, 'updatePurchase'])->name('stock.purchases.update');
        Route::delete('stock/purchases/{id}', [StockController::class, 'deletePurchase'])->name('stock.purchases.destroy');
        Route::get('stock/issues/{id}/edit', [StockController::class, 'editIssue'])->name('stock.issues.edit');
        Route::put('stock/issues/{id}', [StockController::class, 'updateIssue'])->name('stock.issues.update');
        Route::delete('stock/issues/{id}', [StockController::class, 'deleteIssue'])->name('stock.issues.destroy');

        Route::get('backup', [BackupController::class, 'index'])->name('backup');
        Route::post('backup', [BackupController::class, 'create'])->name('backup.create');
        Route::get('backup/files/{name}', [BackupController::class, 'download'])->name('backup.download');
        Route::post('backup/inspect', [BackupController::class, 'inspect'])->name('backup.inspect');
        Route::get('backup/confirm', [BackupController::class, 'confirm'])->name('backup.confirm');
        Route::post('backup/restore', [BackupController::class, 'restore'])->name('backup.restore');

        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::get('users/new', [UserController::class, 'create'])->name('users.create');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::get('users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
    });
});
