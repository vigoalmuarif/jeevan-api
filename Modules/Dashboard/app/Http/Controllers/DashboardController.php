<?php

declare(strict_types=1);

namespace Modules\Dashboard\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Abstracts\BaseController;
use Modules\Dashboard\Http\Requests\DashboardFilterRequest;
use Modules\Dashboard\Services\DashboardCapabilityService;
use Modules\Dashboard\Services\DashboardInventoryService;
use Modules\Dashboard\Services\DashboardPurchaseService;
use Modules\Dashboard\Services\DashboardSalesService;
use Modules\User\Models\User;

class DashboardController extends BaseController
{
    private const CACHE_TTL_SECONDS = 30;

    public function __construct(
        private readonly DashboardCapabilityService $capabilityService,
        private readonly DashboardSalesService $salesService,
        private readonly DashboardInventoryService $inventoryService,
        private readonly DashboardPurchaseService $purchaseService,
    ) {}

    public function bootstrap(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('merchant');
        $context = $this->capabilityService->resolve($user);

        return $this->success([
            'merchant' => $context['merchant'],
            'capabilities' => $context['capabilities'],
            'available_views' => $context['available_views'],
            'default_view' => $context['default_view'],
            'branches' => $context['branches'],
            'warehouses' => $context['warehouses'],
        ]);
    }

    public function sales(DashboardFilterRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('merchant');
        $context = $this->capabilityService->resolve($user);

        if (! $context['module_entitlements']['sales']) {
            return $this->error('Modul Penjualan tidak aktif untuk merchant ini.', 403, null, 'MODULE_NOT_ENTITLED');
        }

        if (! $context['capabilities']['sales']) {
            return $this->error('Anda tidak memiliki izin untuk melihat ringkasan penjualan.', 403, null, 'PERMISSION_DENIED');
        }

        $validated = $request->validated();
        $data = $this->rememberView('sales', $user, $context, $validated, fn () => $this->salesService->overview($context, $validated));

        return $this->success($data);
    }

    public function inventory(DashboardFilterRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('merchant');
        $context = $this->capabilityService->resolve($user);

        if (! $context['module_entitlements']['inventory']) {
            return $this->error('Modul Inventori tidak aktif untuk merchant ini.', 403, null, 'MODULE_NOT_ENTITLED');
        }

        if (! $context['capabilities']['inventory']) {
            return $this->error('Anda tidak memiliki izin untuk melihat ringkasan inventori.', 403, null, 'PERMISSION_DENIED');
        }

        $validated = $request->validated();
        $data = $this->rememberView('inventory', $user, $context, $validated, fn () => $this->inventoryService->overview($context, $validated));

        return $this->success($data);
    }

    public function purchase(DashboardFilterRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('merchant');
        $context = $this->capabilityService->resolve($user);

        if (! $context['module_entitlements']['purchase']) {
            return $this->error('Modul Pembelian tidak aktif untuk merchant ini.', 403, null, 'MODULE_NOT_ENTITLED');
        }

        if (! $context['capabilities']['purchase']) {
            return $this->error('Anda tidak memiliki izin untuk melihat ringkasan pembelian.', 403, null, 'PERMISSION_DENIED');
        }

        $validated = $request->validated();
        $data = $this->rememberView('purchase', $user, $context, $validated, fn () => $this->purchaseService->overview($context, $validated));

        return $this->success($data);
    }

    /**
     * Short-lived cache (30s) terisolasi per merchant, user scope, capability, & filter; bypass saat ?fresh=1.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $filters
     * @param  \Closure(): array<string, mixed>  $resolver
     * @return array<string, mixed>
     */
    private function rememberView(string $view, User $user, array $context, array $filters, \Closure $resolver): array
    {
        $isFresh = filter_var($filters['fresh'] ?? false, FILTER_VALIDATE_BOOLEAN);
        unset($filters['fresh']);
        ksort($filters);

        $signature = hash('sha256', json_encode([
            'merchant_id' => $context['merchant']['id'],
            'user_id' => $user->id,
            'capabilities' => $context['capabilities'],
            'branches' => $context['allowed_branch_ids'],
            'warehouses' => $context['allowed_warehouse_ids'],
            'filters' => $filters,
        ]) ?: '');

        $cacheKey = "dashboard:v1:{$context['merchant']['id']}:{$view}:{$signature}";

        if ($isFresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, $resolver);
    }
}
