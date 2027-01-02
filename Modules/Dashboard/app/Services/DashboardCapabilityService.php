<?php

declare(strict_types=1);

namespace Modules\Dashboard\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Modules\User\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DashboardCapabilityService
{
    /**
     * Resolusi kapabilitas, daftar view/tab tersedia, dan cakupan cabang/gudang user secara server-authoritative.
     *
     * @return array{
     *     merchant: array{
     *         id: int,
     *         name: string,
     *         timezone: string,
     *         currency: string,
     *         industry_package_code: string|null,
     *         is_fnb: bool,
     *         branch_count: int
     *     },
     *     capabilities: array{
     *         sales: bool,
     *         sales_profit: bool,
     *         inventory: bool,
     *         inventory_value: bool,
     *         purchase: bool,
     *         purchase_payable: bool,
     *         finance: bool,
     *         fnb_ops: bool
     *     },
     *     module_entitlements: array{
     *         sales: bool,
     *         inventory: bool,
     *         purchase: bool
     *     },
     *     available_views: array<int, string>,
     *     default_view: string|null,
     *     branches: array<int, array{id: int, code: string, name: string, is_main: bool}>,
     *     warehouses: array<int, array{id: int, code: string, name: string, branch_id: int|null, is_system_outlet: bool}>,
     *     allowed_branch_ids: array<int, int>,
     *     allowed_warehouse_ids: array<int, int>
     * }
     */
    public function resolve(User $user): array
    {
        $merchant = MerchantContext::get();
        abort_unless($merchant instanceof Merchant, 403, 'Merchant context is required.');

        $merchantId = (int) $merchant->id;
        $isOwner = $user->hasRole('owner');

        $hasAny = static function (array $permissions) use ($user, $isOwner): bool {
            if ($isOwner) {
                return true;
            }

            foreach ($permissions as $permission) {
                if ($user->can($permission)) {
                    return true;
                }
            }

            return false;
        };

        $hasSalesModule = $merchant->hasModule('sales');
        $hasInventoryModule = $merchant->hasModule('inventory');
        $hasPurchaseModule = $merchant->hasModule('purchase');
        $hasFnbModule = $merchant->hasModule('table_management')
            || $merchant->hasModule('kitchen_display')
            || $merchant->hasModule('reservation');

        $isFnb = $hasFnbModule || (($merchant->industry_package_code ?? null) === 'cafe');

        $canSales = $hasSalesModule && $hasAny([
            'sales.view',
            'sales.create',
            'sales.pos.access',
            'sales.report',
        ]);
        $canSalesProfit = $canSales && $hasAny(['sales.report']);

        $canInventory = $hasInventoryModule && $hasAny([
            'inventory.view',
            'inventory.movement.view',
            'inventory.adjustment.view',
            'inventory.opname.view',
            'inventory.transfer.view',
            'inventory.request.view',
            'inventory.threshold.view',
            'inventory.report',
        ]);
        $canInventoryValue = $canInventory && $hasAny(['inventory.report']);

        $canPurchase = $hasPurchaseModule && $hasAny([
            'purchase.request.view',
            'purchase.order.view',
            'purchase.receipt.view',
            'purchase.invoice.view',
            'purchase.payment.view',
            'purchase.return.view',
        ]);
        $canPurchasePayable = $canPurchase && $hasAny([
            'purchase.invoice.view',
            'purchase.payment.view',
        ]);

        $canFinance = $hasAny([
            'sales.report',
            'purchase.payment.view',
        ]);

        $canFnbOps = $canSales && $isFnb;

        $availableViews = [];
        if ($canSales) {
            $availableViews[] = 'sales';
        }
        if ($canInventory) {
            $availableViews[] = 'inventory';
        }
        if ($canPurchase) {
            $availableViews[] = 'purchase';
        }

        // Tentukan default_view secara cerdas dari kombinasi izin tanpa hardcode nama role.
        $defaultView = null;
        if ($canSales) {
            $defaultView = 'sales';
        } elseif ($canInventory && $canPurchase) {
            $hasDeepInventoryOps = $hasAny([
                'inventory.movement.view',
                'inventory.transfer.view',
                'inventory.opname.view',
                'inventory.request.view',
            ]);
            $hasPurchasingFocus = $hasAny([
                'purchase.invoice.view',
                'purchase.order.create',
                'purchase.payment.view',
            ]);

            $defaultView = ($hasPurchasingFocus && ! $hasDeepInventoryOps)
                ? 'purchase'
                : 'inventory';
        } elseif (count($availableViews) > 0) {
            $defaultView = $availableViews[0];
        }

        // Susun daftar cabang yang boleh diakses user
        $branchesQuery = Branch::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->orderByDesc('is_main')
            ->orderBy('name');

        if (! $isOwner && ! $user->is_all_branches) {
            $assignedBranchIds = DB::table('user_branches')
                ->where('user_id', $user->id)
                ->pluck('branch_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $branchesQuery->whereIn('id', $assignedBranchIds ?: [-1]);
        }

        $branchesCollection = $branchesQuery->get(['id', 'code', 'name', 'is_main', 'primary_warehouse_id']);
        $allowedBranchIds = $branchesCollection->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $branches = $branchesCollection->map(fn (Branch $b) => [
            'id' => (int) $b->id,
            'code' => (string) ($b->code ?? ''),
            'name' => (string) $b->name,
            'is_main' => (bool) $b->is_main,
        ])->values()->all();

        // Pemetaan warehouse -> branch_id (primary link) untuk tampilan label/filter UI
        $branchWarehouseLinks = DB::table('branch_warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->orderByDesc('is_primary')
            ->get(['branch_id', 'warehouse_id']);

        $warehouseToBranch = [];
        foreach ($branchWarehouseLinks as $link) {
            $wId = (int) $link->warehouse_id;
            if (! isset($warehouseToBranch[$wId])) {
                $warehouseToBranch[$wId] = (int) $link->branch_id;
            }
        }

        // Susun daftar lokasi stok / gudang yang boleh diakses user
        $warehousesQuery = Warehouse::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->orderBy('is_system_outlet')
            ->orderBy('name');

        if (! $isOwner && ! $user->is_all_branches) {
            $assignedWarehouseIds = [];

            if (Schema::hasTable('user_warehouses')) {
                $assignedWarehouseIds = DB::table('user_warehouses')
                    ->where('user_id', $user->id)
                    ->pluck('warehouse_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }

            $branchLinkedWarehouseIds = [];
            if (! empty($allowedBranchIds)) {
                $branchLinkedWarehouseIds = DB::table('branch_warehouses')
                    ->where('merchant_id', $merchantId)
                    ->where('is_active', true)
                    ->whereIn('branch_id', $allowedBranchIds)
                    ->pluck('warehouse_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                foreach ($branchesCollection as $b) {
                    if ($b->primary_warehouse_id) {
                        $branchLinkedWarehouseIds[] = (int) $b->primary_warehouse_id;
                    }
                }
            }

            $combinedWarehouseIds = array_values(array_unique(array_merge($assignedWarehouseIds, $branchLinkedWarehouseIds)));
            $warehousesQuery->whereIn('id', $combinedWarehouseIds ?: [-1]);
        }

        $hasSystemOutletCol = Schema::hasColumn('warehouses', 'is_system_outlet');
        $warehouseSelect = ['id', 'code', 'name'];
        if ($hasSystemOutletCol) {
            $warehouseSelect[] = 'is_system_outlet';
        }

        $warehousesCollection = $warehousesQuery->get($warehouseSelect);
        $allowedWarehouseIds = $warehousesCollection->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $warehouses = $warehousesCollection->map(fn (Warehouse $w) => [
            'id' => (int) $w->id,
            'code' => (string) ($w->code ?? ''),
            'name' => (string) $w->name,
            'branch_id' => $warehouseToBranch[(int) $w->id] ?? null,
            'is_system_outlet' => $hasSystemOutletCol ? (bool) ($w->is_system_outlet ?? false) : false,
        ])->values()->all();

        $totalMerchantBranches = Branch::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->count();

        return [
            'merchant' => [
                'id' => $merchantId,
                'name' => (string) $merchant->name,
                'timezone' => $this->resolveTimezone($merchant),
                'currency' => strtoupper((string) ($merchant->currency ?? 'IDR')),
                'industry_package_code' => $merchant->industry_package_code ? (string) $merchant->industry_package_code : null,
                'is_fnb' => $isFnb,
                'branch_count' => $totalMerchantBranches,
            ],
            'capabilities' => [
                'sales' => $canSales,
                'sales_profit' => $canSalesProfit,
                'inventory' => $canInventory,
                'inventory_value' => $canInventoryValue,
                'purchase' => $canPurchase,
                'purchase_payable' => $canPurchasePayable,
                'finance' => $canFinance,
                'fnb_ops' => $canFnbOps,
            ],
            'module_entitlements' => [
                'sales' => $hasSalesModule,
                'inventory' => $hasInventoryModule,
                'purchase' => $hasPurchaseModule,
            ],
            'available_views' => $availableViews,
            'default_view' => $defaultView,
            'branches' => $branches,
            'warehouses' => $warehouses,
            'allowed_branch_ids' => $allowedBranchIds,
            'allowed_warehouse_ids' => $allowedWarehouseIds,
        ];
    }

    /**
     * Validasi filter branch_id secara fail-closed (404 jika milik merchant lain / tidak ada, 403 jika di luar akses user).
     *
     * @param  array<string, mixed>  $context
     * @return array<int, int>
     */
    public function resolveBranchScope(array $context, ?int $requestedBranchId): array
    {
        $merchantId = (int) $context['merchant']['id'];
        /** @var array<int, int> $allowedBranchIds */
        $allowedBranchIds = $context['allowed_branch_ids'];

        if ($requestedBranchId === null) {
            return $allowedBranchIds;
        }

        $existsInMerchant = Branch::query()
            ->where('merchant_id', $merchantId)
            ->where('id', $requestedBranchId)
            ->exists();

        if (! $existsInMerchant) {
            throw new HttpException(404, 'Cabang tidak ditemukan.');
        }

        if (! in_array($requestedBranchId, $allowedBranchIds, true)) {
            throw new HttpException(403, 'Anda tidak memiliki akses ke cabang ini.');
        }

        return [$requestedBranchId];
    }

    /**
     * Validasi filter warehouse_id secara fail-closed (404 jika milik merchant lain / tidak ada, 403 jika di luar akses user).
     *
     * @param  array<string, mixed>  $context
     * @return array<int, int>
     */
    public function resolveWarehouseScope(array $context, ?int $requestedWarehouseId): array
    {
        $merchantId = (int) $context['merchant']['id'];
        /** @var array<int, int> $allowedWarehouseIds */
        $allowedWarehouseIds = $context['allowed_warehouse_ids'];

        if ($requestedWarehouseId === null) {
            return $allowedWarehouseIds;
        }

        $existsInMerchant = Warehouse::query()
            ->where('merchant_id', $merchantId)
            ->where('id', $requestedWarehouseId)
            ->exists();

        if (! $existsInMerchant) {
            throw new HttpException(404, 'Gudang / lokasi stok tidak ditemukan.');
        }

        if (! in_array($requestedWarehouseId, $allowedWarehouseIds, true)) {
            throw new HttpException(403, 'Anda tidak memiliki akses ke gudang ini.');
        }

        return [$requestedWarehouseId];
    }

    private function resolveTimezone(Merchant $merchant): string
    {
        $tz = trim((string) ($merchant->timezone ?? ''));

        return $tz !== '' ? $tz : 'Asia/Jakarta';
    }
}
