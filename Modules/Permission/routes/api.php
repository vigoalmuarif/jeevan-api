<?php

use Illuminate\Support\Facades\Route;
use Modules\Permission\Http\Controllers\MenuController;
use Modules\Permission\Http\Controllers\PermissionController;
use Modules\Permission\Http\Controllers\RoleController;

Route::prefix('menus')->group(function () {
    Route::get('', [MenuController::class, 'index'])->name('menu');
});

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
])->group(function () {
    // Role
    Route::prefix('roles')->group(function () {
        Route::get('/', [RoleController::class, 'index'])
            ->middleware('role_or_permission:owner|core.role.view');

        Route::get('/{role}', [RoleController::class, 'show'])
            ->whereNumber('role')
            ->middleware('role_or_permission:owner|core.role.view');

        Route::post('/', [RoleController::class, 'store'])
            ->middleware('role_or_permission:owner|core.role.create');

        Route::put('/{role}', [RoleController::class, 'update'])
            ->whereNumber('role')
            ->middleware('role_or_permission:owner|core.role.update');

        Route::patch('/{role}', [RoleController::class, 'update'])
            ->whereNumber('role')
            ->middleware('role_or_permission:owner|core.role.update');

        Route::post('/{role}/duplicate', [RoleController::class, 'duplicate'])
            ->whereNumber('role')
            ->middleware('role_or_permission:owner|core.role.create');

        Route::delete('/{role}', [RoleController::class, 'destroy'])
            ->whereNumber('role')
            ->middleware('role_or_permission:owner|core.role.delete');
    });

    // Permission Catalog
    Route::get('permissions', [PermissionController::class, 'index'])
        ->middleware('role_or_permission:owner|core.role.view|core.role.create|core.role.update');
});
