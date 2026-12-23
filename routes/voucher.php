<?php

use App\Http\Controllers\PageController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\VoucherController;
use App\Http\Controllers\VoucherEditController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/check/login/page', [PageController::class, 'check_login_display'])
        ->name('display.check_login');

    Route::post('/check/login/page', [VoucherController::class, 'check_login_store'])
        ->name('check_login.store');
});

Route::middleware('auth')->group(function () {

    // ── Employee & Admin Pages────────────────────────────────────────────────
    Route::controller(PageController::class)->group(function () {
        Route::get('/employee/home/page',  'employee_homepage_display')  ->name('display.employee_homepage');
    });

    Route::controller(VoucherController::class)->group(function () {
        Route::post('/vouchers/{voucher}/status',  'updateStatus')  ->name('vouchers.status');
        Route::post('/vouchers/status-batch',      'updateStatusBatch')->name('vouchers.status_batch');
        Route::post('/vouchers/check-numbers',     'saveCheckNumbers')->name('vouchers.check_numbers');
        Route::post('/vouchers/amounts',           'saveNewAmounts')->name('vouchers.amounts');
        Route::post('/vouchers/{voucher}/cancel',  'cancel')        ->name('vouchers.cancel');
    });

    // ── Edit voucher dialog ──────────────────────────────────────────────────
    Route::put('/vouchers/{voucher}', [VoucherEditController::class, 'update'])->name('vouchers.update');

    // ── Report of Checks Issued (Excel) ──────────────────────────────────────
    Route::controller(ReportController::class)->group(function () {
        Route::get('/reports/checks-issued/check',    'check')   ->name('reports.checks_issued.check');
        Route::get('/reports/checks-issued/download', 'download')->name('reports.checks_issued.download');
    });
});
