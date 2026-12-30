<?php

use Illuminate\Support\Facades\Route;
use Modules\User\Http\Controllers\UserController;

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
])->prefix('users')->group(function () {
    Route::get('options/roles', [UserController::class, 'roleOptions'])
        ->middleware('role_or_permission:owner|core.user.view|core.user.create|core.user.update');

    Route::get('/', [UserController::class, 'index'])
        ->middleware('role_or_permission:owner|core.user.view');

    Route::get('/{user}', [UserController::class, 'show'])
        ->whereNumber('user')
        ->middleware('role_or_permission:owner|core.user.view');

    Route::post('/', [UserController::class, 'store'])
        ->middleware('role_or_permission:owner|core.user.create');

    Route::put('/{user}', [UserController::class, 'update'])
        ->whereNumber('user')
        ->middleware('role_or_permission:owner|core.user.update');

    Route::patch('/{user}', [UserController::class, 'update'])
        ->whereNumber('user')
        ->middleware('role_or_permission:owner|core.user.update');

    Route::delete('/{user}', [UserController::class, 'destroy'])
        ->whereNumber('user')
        ->middleware('role_or_permission:owner|core.user.delete');

    Route::post('/{user}/reset-password', [UserController::class, 'resetPassword'])
        ->whereNumber('user')
        ->middleware('role_or_permission:owner|core.user.update');

    Route::post('/{user}/force-logout', [UserController::class, 'forceLogout'])
        ->whereNumber('user')
        ->middleware('role_or_permission:owner|core.user.update');

    Route::patch('/{user}/pos-pin', [UserController::class, 'updatePosPin'])
        ->whereNumber('user')
        ->middleware('role_or_permission:owner|core.user.update');
});
