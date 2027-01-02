<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Operational\Models\Warehouse;
use Modules\User\Models\User;

class InventoryReportService
{
    /**
     * Laporan Valuasi Persediaan, Stok Mati (Dead Stock) & Ringkasan Stock Loss.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function valuation(array $filters = []): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);
        $canViewValue = $this->canViewValue();

        $requestedWarehouseId = isset($filters['warehouse_id']) && $filters['warehouse_id'] !== ''
            ? (int) $filters['warehouse_id']
            : null;
        $scope = $this->resolveWarehouseScope($merchantId, $requestedWarehouseId);
        $deadStockDays = in_array((int) ($filters['dead_stock_days'] ?? 30), [30, 60, 90, 180], true)
            ? (int) ($filters['dead_stock_days'] ?? 30)
            : 30;
        $search = trim((string) ($filters['search'] ?? ''));

        $nowLocal = Carbon::now($timezone);
        $dateFrom = is_string($filters['date_from'] ?? null) && $filters['date_from'] !== ''
            ? $filters['date_from']
            : $nowLocal->copy()->startOfMonth()->format('Y-m-d');
        $dateTo = is_string($filters['date_to'] ?? null) && $filters['date_to'] !== ''
            ? $filters['date_to']
            : $nowLocal->format('Y-m-d');

        $startUtc = Carbon::createFromFormat('Y-m-d', $dateFrom, $timezone)->startOfDay()->utc();
        $endUtc = Carbon::createFromFormat('Y-m-d', $dateTo, $timezone)->endOfDay()->utc();
        $deadCutoffUtc = Carbon::now($timezone)->subDays($deadStockDays)->startOfDay()->utc();

        $byWarehouse = [];
        $byCategory = [];
        $items = [];
        $deadStocks = [];
        $stockLosses = [];

        $totalQty = 0.0;
        $totalValuation = 0.0;
        $deadStockValue = 0.0;
        $stockLossQty = 0.0;
        $stockLossValue = 0.0;

        if (! empty($scope['warehouse_ids']) && Schema::hasTable('warehouse_stocks')) {
            // 1. Ambil daftar (warehouse_id, product_variant_id) yang bergerak keluar (penjualan/resep) dalam X hari terakhir
            $activeKeys = [];
            if (Schema::hasTable('stock_mutations')) {
                $movedRows = DB::table('stock_mutations')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('warehouse_id', $scope['warehouse_ids'])
                    ->whereIn('mutation_type', ['sales_out', 'recipe_out', 'pos_sale'])
                    ->where('mutated_at', '>=', $deadCutoffUtc)
                    ->select(['warehouse_id', 'product_variant_id'])
                    ->distinct()
                    ->get();

                foreach ($movedRows as $mr) {
                    $activeKeys[$mr->warehouse_id.':'.$mr->product_variant_id] = true;
                }
            }

            // 2. Query valuasi stok aktif (quantity > 0) dengan kategori utama via pivot product_categories
            $hasProductCategories = Schema::hasTable('product_categories') && Schema::hasTable('categories');
            $query = DB::table('warehouse_stocks as ws')
                ->join('warehouses as w', 'w.id', '=', 'ws.warehouse_id')
                ->join('product_variants as pv', 'pv.id', '=', 'ws.product_variant_id')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('ws.merchant_id', $merchantId)
                ->whereIn('ws.warehouse_id', $scope['warehouse_ids'])
                ->where('ws.quantity', '>', 0);

            if ($hasProductCategories) {
                $primaryCatSub = DB::table('product_categories')
                    ->selectRaw('product_id, COALESCE(MAX(CASE WHEN is_primary THEN category_id END), MIN(category_id)) as category_id')
                    ->groupBy('product_id');

                $query->leftJoinSub($primaryCatSub, 'pc', 'pc.product_id', '=', 'p.id')
                    ->leftJoin('categories as c', 'c.id', '=', 'pc.category_id');
            }

            if ($search !== '') {
                $like = '%'.strtolower($search).'%';
                $query->where(function ($q) use ($like, $hasProductCategories): void {
                    $q->whereRaw('LOWER(p.name) LIKE ?', [$like])
                        ->orWhereRaw("LOWER(COALESCE(pv.sku, '')) LIKE ?", [$like]);
                    if ($hasProductCategories) {
                        $q->orWhereRaw("LOWER(COALESCE(c.name, '')) LIKE ?", [$like]);
                    }
                });
            }

            $selectCols = [
                'ws.id',
                'ws.warehouse_id',
                'ws.product_variant_id',
                'ws.quantity',
                'ws.avg_cost',
                'ws.last_mutated_at',
                'w.name as warehouse_name',
                'w.is_system_outlet',
                'pv.sku',
                'p.name as product_name',
            ];
            if ($hasProductCategories) {
                $selectCols[] = DB::raw('COALESCE(pc.category_id, 0) as category_id');
                $selectCols[] = DB::raw("COALESCE(c.name, 'Tanpa Kategori') as category_name");
            } else {
                $selectCols[] = DB::raw('0 as category_id');
                $selectCols[] = DB::raw("'Tanpa Kategori' as category_name");
            }

            $stockRows = $query->select($selectCols)->get();

            $whMap = [];
            $catMap = [];

            foreach ($stockRows as $row) {
                $qty = round((float) $row->quantity, 4);
                $avgCost = round((float) $row->avg_cost, 4);
                $val = round($qty * $avgCost, 2);
                $whId = (int) $row->warehouse_id;
                $catId = (int) $row->category_id;
                $catName = (string) $row->category_name;
                $isDead = ! isset($activeKeys[$whId.':'.$row->product_variant_id]);

                $totalQty += $qty;
                $totalValuation += $val;

                if (! isset($whMap[$whId])) {
                    $whMap[$whId] = [
                        'warehouse_id' => $whId,
                        'warehouse_name' => (string) $row->warehouse_name,
                        'is_system_outlet' => (bool) ($row->is_system_outlet ?? false),
                        'sku_count' => 0,
                        'total_quantity' => 0.0,
                        'total_valuation' => 0.0,
                    ];
                }
                $whMap[$whId]['sku_count']++;
                $whMap[$whId]['total_quantity'] += $qty;
                $whMap[$whId]['total_valuation'] += $val;

                if (! isset($catMap[$catId])) {
                    $catMap[$catId] = [
                        'category_id' => $catId,
                        'category_name' => $catName,
                        'sku_count' => 0,
                        'total_quantity' => 0.0,
                        'total_valuation' => 0.0,
                    ];
                }
                $catMap[$catId]['sku_count']++;
                $catMap[$catId]['total_quantity'] += $qty;
                $catMap[$catId]['total_valuation'] += $val;

                $lastMutated = $row->last_mutated_at
                    ? Carbon::parse((string) $row->last_mutated_at, 'UTC')->setTimezone($timezone)->format('Y-m-d')
                    : null;

                $itemPayload = [
                    'warehouse_id' => $whId,
                    'warehouse_name' => (string) $row->warehouse_name,
                    'product_variant_id' => (int) $row->product_variant_id,
                    'product_name' => (string) $row->product_name,
                    'sku' => (string) ($row->sku ?? ''),
                    'category_name' => $catName,
                    'quantity' => $qty,
                    'avg_cost' => $canViewValue ? round($avgCost, 2) : null,
                    'stock_value' => $canViewValue ? $val : null,
                    'last_mutated_at' => $lastMutated,
                    'is_dead_stock' => $isDead,
                    '_sort_value' => $val,
                ];

                $items[] = $itemPayload;

                if ($isDead) {
                    $deadStockValue += $val;
                    $deadStocks[] = $itemPayload;
                }
            }

            $totalValuation = round($totalValuation, 2);

            foreach ($whMap as $w) {
                $wVal = round($w['total_valuation'], 2);
                $byWarehouse[] = [
                    'warehouse_id' => $w['warehouse_id'],
                    'warehouse_name' => $w['warehouse_name'],
                    'is_system_outlet' => $w['is_system_outlet'],
                    'sku_count' => $w['sku_count'],
                    'total_quantity' => round($w['total_quantity'], 4),
                    'total_valuation' => $canViewValue ? $wVal : null,
                    'share_pct' => $totalValuation > 0 ? round(($wVal / $totalValuation) * 100, 1) : 0.0,
                ];
            }
            usort($byWarehouse, static fn (array $a, array $b): int => ($b['total_valuation'] ?? $b['total_quantity']) <=> ($a['total_valuation'] ?? $a['total_quantity']));

            foreach ($catMap as $c) {
                $cVal = round($c['total_valuation'], 2);
                $byCategory[] = [
                    'category_id' => $c['category_id'],
                    'category_name' => $c['category_name'],
                    'sku_count' => $c['sku_count'],
                    'total_quantity' => round($c['total_quantity'], 4),
                    'total_valuation' => $canViewValue ? $cVal : null,
                    'share_pct' => $totalValuation > 0 ? round(($cVal / $totalValuation) * 100, 1) : 0.0,
                ];
            }
            usort($byCategory, static fn (array $a, array $b): int => ($b['total_valuation'] ?? $b['total_quantity']) <=> ($a['total_valuation'] ?? $a['total_quantity']));

            usort($items, static fn (array $a, array $b): int => $b['_sort_value'] <=> $a['_sort_value']);
            usort($deadStocks, static fn (array $a, array $b): int => $b['_sort_value'] <=> $a['_sort_value']);

            $items = array_map(static function (array $r): array {
                unset($r['_sort_value']);

                return $r;
            }, $items);

            $deadStocks = array_map(static function (array $r): array {
                unset($r['_sort_value']);

                return $r;
            }, $deadStocks);

            // 3. Ringkasan Stock Loss pada rentang tanggal (opname negatif, expiry write-off, adjustment out)
            if (Schema::hasTable('stock_mutations')) {
                $lossTypes = [
                    'stock_opname' => 'Selisih Stock Opname (-)',
                    'expiry_writeoff' => 'Hapus Buku Kedaluwarsa',
                    'adjustment_out' => 'Penyesuaian Stok Keluar',
                ];

                $rawLosses = DB::table('stock_mutations')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('warehouse_id', $scope['warehouse_ids'])
                    ->whereIn('mutation_type', array_keys($lossTypes))
                    ->where('quantity', '<', 0)
                    ->whereBetween('mutated_at', [$startUtc, $endUtc])
                    ->selectRaw('
                        mutation_type,
                        COUNT(id) as event_count,
                        COALESCE(SUM(ABS(quantity)), 0) as loss_qty,
                        COALESCE(SUM(ABS(total_cost)), 0) as loss_value
                    ')
                    ->groupBy('mutation_type')
                    ->get();

                foreach ($rawLosses as $rl) {
                    $type = (string) $rl->mutation_type;
                    $lQty = round((float) $rl->loss_qty, 4);
                    $lVal = round((float) $rl->loss_value, 2);
                    $stockLossQty += $lQty;
                    $stockLossValue += $lVal;

                    $stockLosses[] = [
                        'mutation_type' => $type,
                        'label' => $lossTypes[$type] ?? ucfirst(str_replace('_', ' ', $type)),
                        'event_count' => (int) $rl->event_count,
                        'loss_qty' => $lQty,
                        'loss_value' => $canViewValue ? $lVal : null,
                    ];
                }
            }
        }

        return [
            'merchant_name' => (string) $merchant->name,
            'period' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'timezone' => $timezone,
            ],
            'filters' => [
                'warehouse_id' => $scope['requested_warehouse_id'],
                'warehouse_name' => $this->resolveWarehouseName($scope['warehouses'], $scope['requested_warehouse_id']),
                'dead_stock_days' => $deadStockDays,
                'search' => $search,
            ],
            'can_view_value' => $canViewValue,
            'warehouses' => $scope['warehouses'],
            'summary' => [
                'total_sku_count' => count($items),
                'total_quantity' => round($totalQty, 4),
                'total_valuation' => $canViewValue ? round($totalValuation, 2) : null,
                'dead_stock_sku_count' => count($deadStocks),
                'dead_stock_value' => $canViewValue ? round($deadStockValue, 2) : null,
                'stock_loss_qty' => round($stockLossQty, 4),
                'stock_loss_value' => $canViewValue ? round($stockLossValue, 2) : null,
            ],
            'by_warehouse' => $byWarehouse,
            'by_category' => $byCategory,
            'stock_losses' => $stockLosses,
            'dead_stocks' => array_slice($deadStocks, 0, 200),
            'items' => array_slice($items, 0, 500),
        ];
    }

    /**
     * @return array{
     *     requested_warehouse_id: int|null,
     *     warehouse_ids: array<int, int>,
     *     warehouses: array<int, array{id: int, code: string, name: string, is_system_outlet: bool}>
     * }
     */
    private function resolveWarehouseScope(int $merchantId, ?int $requestedWarehouseId): array
    {
        $user = Auth::guard('merchant')->user();
        $isOwner = $user instanceof User && $user->hasRole('owner');
        $isAll = $isOwner || ($user instanceof User && (bool) ($user->is_all_warehouses ?? $user->is_all_branches ?? false));

        $query = Warehouse::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->orderBy('name');

        if (! $isAll && $user instanceof User && Schema::hasTable('user_warehouses')) {
            $assignedIds = DB::table('user_warehouses')
                ->where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $query->whereIn('id', $assignedIds ?: [-1]);
        }

        $rows = $query->get(['id', 'code', 'name', 'is_system_outlet']);
        $allowedIds = $rows->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();

        $warehouses = $rows->map(static fn (Warehouse $w): array => [
            'id' => (int) $w->id,
            'code' => (string) ($w->code ?? ''),
            'name' => (string) $w->name,
            'is_system_outlet' => (bool) ($w->is_system_outlet ?? false),
        ])->values()->all();

        if ($requestedWarehouseId !== null) {
            if (! in_array($requestedWarehouseId, $allowedIds, true)) {
                abort(403, 'Anda tidak memiliki akses ke gudang/outlet yang diminta.');
            }

            return [
                'requested_warehouse_id' => $requestedWarehouseId,
                'warehouse_ids' => [$requestedWarehouseId],
                'warehouses' => $warehouses,
            ];
        }

        return [
            'requested_warehouse_id' => null,
            'warehouse_ids' => $allowedIds,
            'warehouses' => $warehouses,
        ];
    }

    /**
     * @param  array<int, array{id: int, code: string, name: string, is_system_outlet: bool}>  $warehouses
     */
    private function resolveWarehouseName(array $warehouses, ?int $warehouseId): string
    {
        if ($warehouseId === null) {
            return 'Semua Gudang & Outlet';
        }

        foreach ($warehouses as $w) {
            if ($w['id'] === $warehouseId) {
                return $w['name'];
            }
        }

        return 'Lokasi #'.$warehouseId;
    }

    private function canViewValue(): bool
    {
        $user = Auth::guard('merchant')->user();
        if (! $user instanceof User) {
            return false;
        }

        return $user->hasRole('owner') || $user->can('inventory.report');
    }

    private function resolveMerchantTimezone(int $merchantId, ?string $merchantTimezone): string
    {
        if (Schema::hasTable('merchant_settings')) {
            $settingTz = DB::table('merchant_settings')
                ->where('merchant_id', $merchantId)
                ->where('key', 'general.timezone')
                ->value('value');

            if (is_string($settingTz) && trim($settingTz, '" ') !== '') {
                return trim($settingTz, '" ');
            }
        }

        return is_string($merchantTimezone) && trim($merchantTimezone) !== ''
            ? trim($merchantTimezone)
            : 'Asia/Jakarta';
    }
}
