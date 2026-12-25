<?php

use Illuminate\Support\Facades\Route;
use Modules\Merchant\Http\Controllers\IndustryPackageController;
use Modules\Merchant\Http\Controllers\MerchantController;
use Modules\Merchant\Http\Controllers\MerchantSettingController;
use Modules\Merchant\Http\Controllers\ModuleController;
use Modules\Merchant\Http\Controllers\SubscriptionController;

Route::get('industry-packages', [IndustryPackageController::class, 'index']);

/*
|------------------------------------------------------------------
| Employee Panel — app.jeevan.com
| Hanya employee yang bisa manage merchant
|------------------------------------------------------------------
*/
Route::middleware(['auth:employee'])
    ->prefix('api/employee')
    ->group(function () {

        Route::get('merchants',
            [MerchantController::class, 'index']
        );

        Route::get('merchants/{merchant}',
            [MerchantController::class, 'show']
        );

        Route::post('merchants',
            [MerchantController::class, 'store']
        );

        Route::put('merchants/{merchant}',
            [MerchantController::class, 'update']
        );

        Route::patch('merchants/{merchant}/suspend',
            [MerchantController::class, 'suspend']
        );

        Route::patch('merchants/{merchant}/activate',
            [MerchantController::class, 'activate']
        );

        Route::delete('merchants/{merchant}',
            [MerchantController::class, 'destroy']
        );
    });

foreach (['v1/merchants/{merchant}', 'merchants/{merchant}'] as $prefix) {
    Route::middleware([
        'resolve.merchant',
        'merchant.active',
        'auth:merchant',
    ])->prefix($prefix)->group(function () {
        Route::get('context', [MerchantController::class, 'context']);
    });
}

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
])->prefix('subscription')->group(function () {
    Route::get('/', [SubscriptionController::class, 'overview'])
        ->middleware('role_or_permission:owner|core.setting.view');

    Route::get('/catalog', [SubscriptionController::class, 'catalog'])
        ->middleware('role_or_permission:owner|core.setting.view');

    Route::get('/modules', [SubscriptionController::class, 'modules'])
        ->middleware('role_or_permission:owner|core.setting.view');

    Route::get('/requests', [SubscriptionController::class, 'requests'])
        ->middleware('role_or_permission:owner|core.setting.view');

    Route::post('/requests/plan', [SubscriptionController::class, 'requestPlanChange'])
        ->middleware('role_or_permission:owner|core.setting.update');

    Route::post('/requests/addon', [SubscriptionController::class, 'requestAddonChange'])
        ->middleware('role_or_permission:owner|core.setting.update');

    Route::post('/requests/industry-package', [SubscriptionController::class, 'requestIndustryPackageChange'])
        ->middleware('role_or_permission:owner|core.setting.update');

    Route::post('/requests/{subscriptionChange}/cancel', [SubscriptionController::class, 'cancelRequest'])
        ->whereNumber('subscriptionChange')
        ->middleware('role_or_permission:owner|core.setting.update');
});

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
])->prefix('settings')->group(function () {

    Route::get('modules', [ModuleController::class, 'index'])
        ->middleware('role_or_permission:owner|core.setting.view');

    Route::put('industry-package',
        [MerchantSettingController::class, 'updateBIndustryPackage']
    )->middleware('role_or_permission:owner|core.setting.update');
});
