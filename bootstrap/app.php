<?php

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Modules\Auth\Http\Middleware\EnsureSingleActiveSession;
use Modules\Merchant\Http\Middleware\CheckMerchantActive;
use Modules\Merchant\Http\Middleware\CheckModuleAccess;
use Modules\Merchant\Http\Middleware\ResolveMerchant;
use Modules\Operational\Http\Middleware\ResolveBranch;
use Modules\Purchase\Exceptions\PurchaseCalculationException;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Sales\Http\Middleware\EnsurePosPinUnlocked;
use Modules\Sales\Http\Middleware\EnsureRegisteredPosDevice;
use Modules\Sales\Services\PosCustomerDisplayService;
use Modules\Sales\Services\PosDeviceResolver;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Spatie\QueryBuilder\Exceptions\InvalidFilterQuery;
use Spatie\QueryBuilder\Exceptions\InvalidSortQuery;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->encryptCookies(except: [
            PosDeviceResolver::COOKIE_NAME,
            PosCustomerDisplayService::COOKIE_NAME,
        ]);
        $middleware->appendToGroup('api', EnsureSingleActiveSession::class);

        $middleware->priority([
            Authenticate::class,
            EnsureSingleActiveSession::class,
            ResolveMerchant::class,
            CheckMerchantActive::class,
            ResolveBranch::class,
            EnsureRegisteredPosDevice::class,
            SubstituteBindings::class,
        ]);

        $middleware->alias([
            'resolve.merchant' => ResolveMerchant::class,
            'resolve.merchant_context' => ResolveMerchant::class,
            'ResolveMerchantContext' => ResolveMerchant::class,
            'merchant.active' => CheckMerchantActive::class,
            'resolve.branch' => ResolveBranch::class,
            'module' => CheckModuleAccess::class,
            'ensure.module' => CheckModuleAccess::class,
            'EnsureModuleEntitled' => CheckModuleAccess::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'single.session' => EnsureSingleActiveSession::class,
            'pos.device.registered' => EnsureRegisteredPosDevice::class,
            'pos.pin.unlocked' => EnsurePosPinUnlocked::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        $exceptions->render(function (InvalidFilterQuery|InvalidSortQuery $e, $request) {
            $details = ['query' => [$e->getMessage()]];

            return response()->json([
                'success' => false,
                'message' => 'Parameter tidak valid.',
                'errors' => $details,
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Parameter tidak valid.',
                    'details' => $details,
                ],
            ], 422);
        });

        $exceptions->render(function (PurchaseRuleException|PurchaseCalculationException $e, $request) {
            $details = ['document' => [$e->getMessage()]];

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $details,
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => $e->getMessage(),
                    'details' => $details,
                ],
            ], 422);
        });

    })->create();
