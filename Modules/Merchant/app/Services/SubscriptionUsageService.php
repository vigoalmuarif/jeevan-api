<?php

declare(strict_types=1);

namespace Modules\Merchant\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Abstracts\BaseService;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\Plan;

class SubscriptionUsageService extends BaseService
{
    public const LIMIT_LABELS = [
        'max_users' => 'Staf / Pengguna',
        'max_branches' => 'Cabang / Outlet',
        'max_warehouses' => 'Gudang Fisik',
        'max_pos_devices' => 'Perangkat Kasir (POS)',
        'max_products' => 'Produk',
        'max_transactions_per_month' => 'Transaksi Bulan Ini',
    ];

    public function __construct(
        private readonly LimitResolver $limitResolver,
        private readonly AddonService $addonService,
    ) {}

    /**
     * Live usage vs. effective plan limits for the merchant.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getUsageSummary(Merchant $merchant): array
    {
        $plan = $merchant->activeSubscription?->plan;
        $usageMap = $this->computeUsageCounts($merchant);
        $hasAddonTables = Schema::hasTable('merchant_addons') && Schema::hasTable('addons');

        $rows = [];
        foreach (self::LIMIT_LABELS as $key => $label) {
            $used = $usageMap[$key] ?? 0;
            $baseLimit = $plan ? (int) $plan->getLimit($key) : -1;
            $extraLimit = ($baseLimit !== -1 && $hasAddonTables)
                ? (int) $this->addonService->getExtraLimit($merchant, $key)
                : 0;
            $effectiveLimit = $this->limitResolver->getEffectiveLimit($merchant, $key);
            $isUnlimited = $effectiveLimit === -1;

            $percentage = 0;
            if (! $isUnlimited && $effectiveLimit > 0) {
                $percentage = (int) min(100, round(($used / $effectiveLimit) * 100));
            } elseif (! $isUnlimited && $effectiveLimit === 0 && $used > 0) {
                $percentage = 100;
            }

            $rows[] = [
                'key' => $key,
                'label' => $label,
                'used' => $used,
                'base_limit' => $baseLimit,
                'extra_limit' => $extraLimit,
                'effective_limit' => $effectiveLimit,
                'is_unlimited' => $isUnlimited,
                'percentage' => $percentage,
                'is_exceeded' => ! $isUnlimited && $used > $effectiveLimit,
            ];
        }

        return $rows;
    }

    /**
     * Check which quotas exceed a target plan's effective limits (base + current active addons).
     * Never throws; returns structured warning items for UI & operator review.
     *
     * @return array<int, array<string, mixed>>
     */
    public function checkTargetPlanCompatibility(Merchant $merchant, Plan $targetPlan): array
    {
        $usageMap = $this->computeUsageCounts($merchant);
        $hasAddonTables = Schema::hasTable('merchant_addons') && Schema::hasTable('addons');
        $warnings = [];

        foreach (self::LIMIT_LABELS as $key => $label) {
            $baseLimit = (int) $targetPlan->getLimit($key);
            if ($baseLimit === -1) {
                continue;
            }

            $extraLimit = $hasAddonTables
                ? (int) $this->addonService->getExtraLimit($merchant, $key)
                : 0;
            $targetLimit = $baseLimit + $extraLimit;
            $used = $usageMap[$key] ?? 0;

            if ($used > $targetLimit) {
                $warnings[] = [
                    'key' => $key,
                    'label' => $label,
                    'used' => $used,
                    'target_limit' => $targetLimit,
                    'severity' => $key === 'max_transactions_per_month' ? 'info' : 'warning',
                ];
            }
        }

        return $warnings;
    }

    /**
     * @return array<string, int>
     */
    private function computeUsageCounts(Merchant $merchant): array
    {
        $merchantId = $merchant->id;

        $usersCount = Schema::hasTable('users')
            ? DB::table('users')
                ->where('merchant_id', $merchantId)
                ->when(Schema::hasColumn('users', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->count()
            : 0;

        $branchesCount = Schema::hasTable('branches')
            ? DB::table('branches')
                ->where('merchant_id', $merchantId)
                ->when(Schema::hasColumn('branches', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->count()
            : 0;

        // DEC-11: max_warehouses counts physical warehouses only (is_system_outlet = false)
        $warehousesCount = Schema::hasTable('warehouses')
            ? DB::table('warehouses')
                ->where('merchant_id', $merchantId)
                ->when(Schema::hasColumn('warehouses', 'is_system_outlet'), fn ($q) => $q->where('is_system_outlet', false))
                ->when(Schema::hasColumn('warehouses', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->count()
            : 0;

        $posDevicesCount = Schema::hasTable('pos_devices')
            ? DB::table('pos_devices')
                ->where('merchant_id', $merchantId)
                ->when(Schema::hasColumn('pos_devices', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->when(Schema::hasColumn('pos_devices', 'status'), fn ($q) => $q->whereIn('status', ['pending', 'active', 'suspended']))
                ->count()
            : 0;

        $productsCount = Schema::hasTable('products')
            ? DB::table('products')
                ->where('merchant_id', $merchantId)
                ->when(Schema::hasColumn('products', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->count()
            : 0;

        // DEC-06: Monthly transactions in merchant timezone converted to UTC bounds
        $transactionsCount = 0;
        if (Schema::hasTable('sales_transactions')) {
            $tz = $merchant->timezone ?: 'Asia/Jakarta';
            $nowLocal = Carbon::now($tz);
            $monthStartUtc = $nowLocal->copy()->startOfMonth()->utc();
            $monthEndUtc = $nowLocal->copy()->endOfMonth()->utc();

            $dateCol = Schema::hasColumn('sales_transactions', 'sold_at') ? 'sold_at' : 'created_at';

            $transactionsCount = DB::table('sales_transactions')
                ->where('merchant_id', $merchantId)
                ->when(Schema::hasColumn('sales_transactions', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->when(Schema::hasColumn('sales_transactions', 'voided_at'), fn ($q) => $q->whereNull('voided_at'))
                ->when(Schema::hasColumn('sales_transactions', 'status'), fn ($q) => $q->where('status', '!=', 'voided'))
                ->whereBetween($dateCol, [$monthStartUtc, $monthEndUtc])
                ->count();
        }

        return [
            'max_users' => $usersCount,
            'max_branches' => $branchesCount,
            'max_warehouses' => $warehousesCount,
            'max_pos_devices' => $posDevicesCount,
            'max_products' => $productsCount,
            'max_transactions_per_month' => $transactionsCount,
        ];
    }
}
