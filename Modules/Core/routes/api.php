<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\AccountingExportController;
use Modules\Core\Http\Controllers\CashBankAccountController;
use Modules\Core\Http\Controllers\CashCategoryController;
use Modules\Core\Http\Controllers\CashLedgerController;
use Modules\Core\Http\Controllers\DocumentNumberSeriesController;
use Modules\Core\Http\Controllers\GeneralSettingController;
use Modules\Core\Http\Controllers\PaymentMethodController;
use Modules\Core\Http\Controllers\PrintTemplateController;
use Modules\Core\Http\Controllers\ProfitLossReportController;
use Modules\Core\Http\Controllers\ReasonCodeController;
use Modules\Core\Http\Controllers\TaxController;
use Modules\Core\Http\Controllers\WilayahController;

Route::middleware(['auth'])->prefix('wilayah')->group(function () {
    Route::get('/', [WilayahController::class, 'index']);
    Route::get('/search', [WilayahController::class, 'search']);
    Route::get('/ancestors', [WilayahController::class, 'ancestors']);

    Route::get('/regency/search', [WilayahController::class, 'getRegency']);
});

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
])->get('taxes/options', [TaxController::class, 'options']);

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
    'module:setting',
])->prefix('taxes')->group(function () {
    Route::get('/', [TaxController::class, 'index'])
        ->middleware('role_or_permission:owner|core.setting.view');
    Route::post('/seed-defaults', [TaxController::class, 'seedDefaults'])
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::get('/{tax}', [TaxController::class, 'show'])
        ->whereNumber('tax')
        ->middleware('role_or_permission:owner|core.setting.view');
    Route::post('/', [TaxController::class, 'store'])
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::patch('/{tax}', [TaxController::class, 'update'])
        ->whereNumber('tax')
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::post('/{tax}/set-default', [TaxController::class, 'setDefault'])
        ->whereNumber('tax')
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::delete('/{tax}', [TaxController::class, 'destroy'])
        ->whereNumber('tax')
        ->middleware('role_or_permission:owner|core.setting.update');
});

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
])->group(function () {
    Route::get('cash-bank-accounts/options', [CashBankAccountController::class, 'options']);
    Route::get('cash-categories/options', [CashCategoryController::class, 'options']);
    Route::get('payment-methods/options', [PaymentMethodController::class, 'options']);
    Route::get('reason-codes/options', [ReasonCodeController::class, 'options']);
    Route::get('settings/pricing-defaults', [GeneralSettingController::class, 'pricingDefaults']);
    Route::get('print-templates/catalog', [PrintTemplateController::class, 'catalog']);
    Route::get('print-templates/resolve', [PrintTemplateController::class, 'resolve']);
});

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
])->prefix('cash-transactions')->group(function () {
    Route::get('/', [CashLedgerController::class, 'index'])
        ->middleware('role_or_permission:owner|core.setting.view|sales.view|purchase.payment.view');
    Route::get('/export', [CashLedgerController::class, 'export'])
        ->middleware('role_or_permission:owner|core.setting.view|sales.view|purchase.payment.view');
    Route::post('/', [CashLedgerController::class, 'store'])
        ->middleware('role_or_permission:owner|core.setting.update|sales.shift.manage|purchase.payment.create');
    Route::post('/transfer', [CashLedgerController::class, 'transfer'])
        ->middleware('role_or_permission:owner|core.setting.update|sales.shift.manage|purchase.payment.create');
    Route::post('/{transaction}/void', [CashLedgerController::class, 'void'])
        ->whereNumber('transaction')
        ->middleware('role_or_permission:owner|core.setting.update|sales.void|purchase.payment.void');
    Route::get('/{transaction}/pdf', [CashLedgerController::class, 'pdf'])
        ->whereNumber('transaction')
        ->middleware('role_or_permission:owner|core.setting.view|sales.view|purchase.payment.view');
});

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
])->prefix('cash-categories')->group(function () {
    Route::get('/', [CashCategoryController::class, 'index'])
        ->middleware('role_or_permission:owner|core.setting.view|sales.view|purchase.payment.view');
    Route::post('/seed-defaults', [CashCategoryController::class, 'seedDefaults'])
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::post('/', [CashCategoryController::class, 'store'])
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::patch('/{category}', [CashCategoryController::class, 'update'])
        ->whereNumber('category')
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::delete('/{category}', [CashCategoryController::class, 'destroy'])
        ->whereNumber('category')
        ->middleware('role_or_permission:owner|core.setting.update');
});

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
])->prefix('finance')->group(function () {
    Route::get('/profit-loss', [ProfitLossReportController::class, 'show'])
        ->middleware('role_or_permission:owner|sales.report|core.setting.view');
    Route::get('/profit-loss/export', [ProfitLossReportController::class, 'export'])
        ->middleware('role_or_permission:owner|sales.report|core.setting.view');

    Route::prefix('accounting-export')->group(function () {
        Route::get('/preview', [AccountingExportController::class, 'preview'])
            ->middleware('role_or_permission:owner|sales.report|core.setting.view');
        Route::get('/download', [AccountingExportController::class, 'download'])
            ->middleware('role_or_permission:owner|sales.report|core.setting.view');
        Route::get('/history', [AccountingExportController::class, 'history'])
            ->middleware('role_or_permission:owner|sales.report|core.setting.view');
    });
});

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
    'module:setting',
])->prefix('cash-bank-accounts')->group(function () {
    Route::get('/', [CashBankAccountController::class, 'index'])
        ->middleware('role_or_permission:owner|core.setting.view');
    Route::post('/seed-defaults', [CashBankAccountController::class, 'seedDefaults'])
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::get('/{account}', [CashBankAccountController::class, 'show'])
        ->whereNumber('account')
        ->middleware('role_or_permission:owner|core.setting.view');
    Route::post('/', [CashBankAccountController::class, 'store'])
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::patch('/{account}', [CashBankAccountController::class, 'update'])
        ->whereNumber('account')
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::post('/{account}/set-default', [CashBankAccountController::class, 'setDefault'])
        ->whereNumber('account')
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::delete('/{account}', [CashBankAccountController::class, 'destroy'])
        ->whereNumber('account')
        ->middleware('role_or_permission:owner|core.setting.update');
});

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
    'module:setting',
])->prefix('payment-methods')->group(function () {
    Route::get('/', [PaymentMethodController::class, 'index'])
        ->middleware('role_or_permission:owner|core.setting.view');
    Route::post('/seed-defaults', [PaymentMethodController::class, 'seedDefaults'])
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::get('/{paymentMethod}', [PaymentMethodController::class, 'show'])
        ->whereNumber('paymentMethod')
        ->middleware('role_or_permission:owner|core.setting.view');
    Route::post('/', [PaymentMethodController::class, 'store'])
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::patch('/{paymentMethod}', [PaymentMethodController::class, 'update'])
        ->whereNumber('paymentMethod')
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::post('/{paymentMethod}/set-default', [PaymentMethodController::class, 'setDefault'])
        ->whereNumber('paymentMethod')
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::delete('/{paymentMethod}', [PaymentMethodController::class, 'destroy'])
        ->whereNumber('paymentMethod')
        ->middleware('role_or_permission:owner|core.setting.update');
});

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
    'module:setting',
])->prefix('reason-codes')->group(function () {
    Route::get('/', [ReasonCodeController::class, 'index'])
        ->middleware('role_or_permission:owner|core.setting.view');
    Route::post('/seed-defaults', [ReasonCodeController::class, 'seedDefaults'])
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::get('/{reasonCode}', [ReasonCodeController::class, 'show'])
        ->whereNumber('reasonCode')
        ->middleware('role_or_permission:owner|core.setting.view');
    Route::post('/', [ReasonCodeController::class, 'store'])
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::patch('/{reasonCode}', [ReasonCodeController::class, 'update'])
        ->whereNumber('reasonCode')
        ->middleware('role_or_permission:owner|core.setting.update');
    Route::delete('/{reasonCode}', [ReasonCodeController::class, 'destroy'])
        ->whereNumber('reasonCode')
        ->middleware('role_or_permission:owner|core.setting.update');
});

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
    'module:setting',
])->group(function () {
    Route::get('settings/general', [GeneralSettingController::class, 'show'])
        ->middleware('role_or_permission:owner|core.setting.view');
    Route::patch('settings/general', [GeneralSettingController::class, 'update'])
        ->middleware('role_or_permission:owner|core.setting.update');

    Route::prefix('document-series')->group(function () {
        Route::get('/', [DocumentNumberSeriesController::class, 'index'])
            ->middleware('role_or_permission:owner|core.setting.view');
        Route::post('/seed-defaults', [DocumentNumberSeriesController::class, 'seedDefaults'])
            ->middleware('role_or_permission:owner|core.setting.update');
        Route::patch('/{series}', [DocumentNumberSeriesController::class, 'update'])
            ->whereNumber('series')
            ->middleware('role_or_permission:owner|core.setting.update');
    });

    Route::prefix('print-templates')->group(function () {
        Route::get('/', [PrintTemplateController::class, 'index'])
            ->middleware('role_or_permission:owner|core.setting.view');
        Route::post('/seed-defaults', [PrintTemplateController::class, 'seedDefaults'])
            ->middleware('role_or_permission:owner|core.setting.update');
        Route::post('/logo', [PrintTemplateController::class, 'uploadLogo'])
            ->middleware('role_or_permission:owner|core.setting.update');
        Route::get('/signers', [PrintTemplateController::class, 'listSigners'])
            ->middleware('role_or_permission:owner|core.setting.view');
        Route::put('/signers/location', [PrintTemplateController::class, 'updateLocationSigner'])
            ->middleware('role_or_permission:owner|core.setting.update');
        Route::post('/signers/staff/{user}', [PrintTemplateController::class, 'updateStaffSignature'])
            ->whereNumber('user')
            ->middleware('role_or_permission:owner|core.setting.update|core.user.update');
        Route::get('/assignments', [PrintTemplateController::class, 'listAssignments'])
            ->middleware('role_or_permission:owner|core.setting.view');
        Route::put('/assignments', [PrintTemplateController::class, 'upsertAssignment'])
            ->middleware('role_or_permission:owner|core.setting.update');
        Route::delete('/assignments/{assignment}', [PrintTemplateController::class, 'destroyAssignment'])
            ->whereNumber('assignment')
            ->middleware('role_or_permission:owner|core.setting.update');
        Route::get('/{printTemplate}', [PrintTemplateController::class, 'show'])
            ->whereNumber('printTemplate')
            ->middleware('role_or_permission:owner|core.setting.view');
        Route::post('/', [PrintTemplateController::class, 'store'])
            ->middleware('role_or_permission:owner|core.setting.update');
        Route::patch('/{printTemplate}', [PrintTemplateController::class, 'update'])
            ->whereNumber('printTemplate')
            ->middleware('role_or_permission:owner|core.setting.update');
        Route::post('/{printTemplate}/duplicate', [PrintTemplateController::class, 'duplicate'])
            ->whereNumber('printTemplate')
            ->middleware('role_or_permission:owner|core.setting.update');
        Route::post('/{printTemplate}/set-default', [PrintTemplateController::class, 'setDefault'])
            ->whereNumber('printTemplate')
            ->middleware('role_or_permission:owner|core.setting.update');
        Route::delete('/{printTemplate}', [PrintTemplateController::class, 'destroy'])
            ->whereNumber('printTemplate')
            ->middleware('role_or_permission:owner|core.setting.update');
    });
});
