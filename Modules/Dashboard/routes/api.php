<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Dashboard\Http\Controllers\DashboardController;

Route::middleware([
    'auth:merchant',
    'resolve.merchant',
    'merchant.active',
    'module:dashboard',
    'role_or_permission:owner|core.dashboard.view',
])->prefix('dashboard')->group(function () {
    Route::get('bootstrap', [DashboardController::class, 'bootstrap']);
    Route::get('sales', [DashboardController::class, 'sales']);
    Route::get('inventory', [DashboardController::class, 'inventory']);
    Route::get('purchase', [DashboardController::class, 'purchase']);
});
