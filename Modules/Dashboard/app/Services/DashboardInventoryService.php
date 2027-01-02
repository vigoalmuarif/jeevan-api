<?php

declare(strict_types=1);

namespace Modules\Dashboard\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Dashboard\Support\DashboardPeriod;
use Modules\Inventory\Enums\StockOpnameStatus;
use Modules\Inventory\Enums\StockRequestStatus;
use Modules\Inventory\Enums\StockTransferStatus;

class DashboardInventoryService
{
    public function __construct(
        private readonly DashboardCapabilityService $capabilityService,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function overview(array $context, array $filters): array
    {
        $merchantId = (int) $context['merchant']['id'];
        $timezone = (string) $context['merchant']['timezone'];
        $canValue = (bool) $context['capabilities']['inventory_value'];

        $requestedWarehouseId = isset($filters['warehouse_id']) && $filters['warehouse_id'] !== ''
            ? (int) $filters['warehouse_id']
            : null;
        $warehouseIds = $this->capabilityService->resolveWarehouseScope($context, $requestedWarehouseId);

        $period = DashboardPeriod::resolve($filters, $timezone, '7d');

        // 1. KPI Kesehatan & Valuasi Stok
        $stockAgg = $this->aggregateWarehouseStocks($merchantId, $warehouseIds);
        $lowStockSummary = $this->getLowStockSummary($merchantId, $warehouseIds, 10);
        $expiringSummary = $this->getExpiringBatchesSummary($merchantId, $warehouseIds, $timezone, 10);
        $queues = $this->fetchWarehouseQueues($merchantId, $warehouseIds);

        // 2. Charts (Mutasi In/Out, Kesehatan Stok, Top Fast-Moving)
        $stockMovements = $this->buildStockMovements($merchantId, $warehouseIds, $period);
        $stockHealth = $this->buildStockHealth(
            $stockAgg['active_sku_count'],
            $lowStockSummary['low_only_count'],
            $lowStockSummary['out_of_stock_count']
        );
        $fastMoving = $this->buildFastMoving($merchantId, $warehouseIds, $period, 5);

        return [
            'period' => $period->toArray(),
            'kpis' => [
                'active_sku_count' => $stockAgg['active_sku_count'],
                'total_stock_quantity' => $stockAgg['total_quantity'],
                'total_stock_value' => $canValue ? $stockAgg['total_value'] : null,
                'low_stock_count' => $lowStockSummary['low_only_count'],
                'out_of_stock_count' => $lowStockSummary['out_of_stock_count'],
                'expiring_batches_count' => $expiringSummary['total_count'],
                'pending_requests_count' => $queues['counts']['pending_requests'],
                'in_transit_transfers_count' => $queues['counts']['in_transit_transfers'],
                'active_opnames_count' => $queues['counts']['active_opnames'],
            ],
            'charts' => [
                'stock_movements' => $stockMovements,
                'stock_health' => $stockHealth,
                'fast_moving' => $fastMoving,
            ],
            'alerts' => [
                'low_stocks' => $lowStockSummary['items'],
                'expiring_batches' => $expiringSummary['items'],
            ],
            'queues' => [
                'pending_transfers' => $queues['pending_transfers'],
                'pending_requests' => $queues['pending_requests'],
                'active_opnames' => $queues['active_opnames'],
            ],
        ];
    }

    /**
     * Dipakai bersama oleh DashboardInventoryService dan preview pada DashboardSalesService.
     *
     * @param  array<int, int>  $warehouseIds
     * @return array{
     *     total_count: int,
     *     low_only_count: int,
     *     out_of_stock_count: int,
     *     items: array<int, array<string, mixed>>
     * }
     */
    public function getLowStockSummary(int $merchantId, array $warehouseIds, int $limit = 10): array
    {
        if (empty($warehouseIds) || ! Schema::hasTable('warehouse_stock_thresholds')) {
            return [
                'total_count' => 0,
                'low_only_count' => 0,
                'out_of_stock_count' => 0,
                'items' => [],
            ];
        }

        $hasSystemOutlet = Schema::hasColumn('warehouses', 'is_system_outlet');
        $outletSelect = $hasSystemOutlet ? 'w.is_system_outlet' : '0 as is_system_outlet';

        $baseQuery = DB::table('warehouse_stock_thresholds as wst')
            ->join('warehouses as w', 'w.id', '=', 'wst.warehouse_id')
            ->join('product_variants as pv', 'pv.id', '=', 'wst.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('warehouse_stocks as ws', function ($join) use ($merchantId) {
                $join->on('ws.warehouse_id', '=', 'wst.warehouse_id')
                    ->on('ws.product_variant_id', '=', 'wst.product_variant_id')
                    ->where('ws.merchant_id', '=', $merchantId);
            })
            ->where('wst.merchant_id', $merchantId)
            ->where('wst.is_active', true)
            ->where('wst.min_quantity', '>', 0)
            ->whereIn('wst.warehouse_id', $warehouseIds)
            ->where('w.is_active', true)
            ->whereNull('w.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereRaw('COALESCE(ws.quantity, 0) <= wst.min_quantity');

        $counts = (clone $baseQuery)
            ->selectRaw(
                'COUNT(*) as total_count,
                 COALESCE(SUM(CASE WHEN COALESCE(ws.quantity, 0) <= 0 THEN 1 ELSE 0 END), 0) as out_count,
                 COALESCE(SUM(CASE WHEN COALESCE(ws.quantity, 0) > 0 THEN 1 ELSE 0 END), 0) as low_count'
            )
            ->first();

        $rows = (clone $baseQuery)
            ->selectRaw(
                "wst.warehouse_id,
                 w.name as warehouse_name,
                 {$outletSelect},
                 wst.product_variant_id,
                 p.name as product_name,
                 pv.name as variant_name,
                 pv.sku,
                 COALESCE(ws.quantity, 0) as quantity,
                 wst.min_quantity"
            )
            ->orderByRaw('CASE WHEN COALESCE(ws.quantity, 0) <= 0 THEN 0 ELSE 1 END ASC')
            ->orderByRaw('(COALESCE(ws.quantity, 0) - wst.min_quantity) ASC')
            ->limit($limit)
            ->get();

        $variantIds = $rows->pluck('product_variant_id')->map(fn ($id) => (int) $id)->unique()->all();
        $unitNames = $this->resolveBaseUnitNames($merchantId, $variantIds);

        $items = $rows->map(static function ($row) use ($unitNames): array {
            $qty = round((float) $row->quantity, 4);
            $minQty = round((float) $row->min_quantity, 4);
            $variantId = (int) $row->product_variant_id;

            return [
                'warehouse_id' => (int) $row->warehouse_id,
                'warehouse_name' => (string) $row->warehouse_name,
                'is_system_outlet' => (bool) $row->is_system_outlet,
                'product_variant_id' => $variantId,
                'product_name' => (string) $row->product_name,
                'variant_name' => $row->variant_name ? (string) $row->variant_name : null,
                'sku' => $row->sku ? (string) $row->sku : null,
                'quantity' => $qty,
                'min_quantity' => $minQty,
                'unit_name' => $unitNames[$variantId] ?? 'Unit',
                'status' => $qty <= 0 ? 'out_of_stock' : 'low_stock',
            ];
        })->values()->all();

        return [
            'total_count' => (int) ($counts->total_count ?? 0),
            'low_only_count' => (int) ($counts->low_count ?? 0),
            'out_of_stock_count' => (int) ($counts->out_count ?? 0),
            'items' => $items,
        ];
    }

    /**
     * @param  array<int, int>  $warehouseIds
     * @return array{active_sku_count: int, total_quantity: float, total_value: float}
     */
    private function aggregateWarehouseStocks(int $merchantId, array $warehouseIds): array
    {
        if (empty($warehouseIds)) {
            return [
                'active_sku_count' => 0,
                'total_quantity' => 0.0,
                'total_value' => 0.0,
            ];
        }

        $row = DB::table('warehouse_stocks as ws')
            ->join('product_variants as pv', 'pv.id', '=', 'ws.product_variant_id')
            ->where('ws.merchant_id', $merchantId)
            ->whereIn('ws.warehouse_id', $warehouseIds)
            ->whereNull('pv.deleted_at')
            ->selectRaw(
                'COUNT(DISTINCT ws.product_variant_id) as active_sku_count,
                 COALESCE(SUM(CASE WHEN ws.quantity > 0 THEN ws.quantity ELSE 0 END), 0) as total_qty,
                 COALESCE(SUM(CASE WHEN ws.quantity > 0 THEN ws.quantity * ws.avg_cost ELSE 0 END), 0) as total_value'
            )
            ->first();

        return [
            'active_sku_count' => (int) ($row->active_sku_count ?? 0),
            'total_quantity' => round((float) ($row->total_qty ?? 0), 4),
            'total_value' => round((float) ($row->total_value ?? 0), 2),
        ];
    }

    /**
     * @param  array<int, int>  $warehouseIds
     * @return array{total_count: int, items: array<int, array<string, mixed>>}
     */
    private function getExpiringBatchesSummary(int $merchantId, array $warehouseIds, string $timezone, int $limit): array
    {
        if (empty($warehouseIds) || ! Schema::hasTable('stock_batches')) {
            return ['total_count' => 0, 'items' => []];
        }

        $todayLocal = Carbon::now($timezone)->startOfDay();
        $thresholdDate = $todayLocal->copy()->addDays(30)->toDateString();

        $baseQuery = DB::table('stock_batches as sb')
            ->join('warehouses as w', 'w.id', '=', 'sb.warehouse_id')
            ->join('product_variants as pv', 'pv.id', '=', 'sb.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('sb.merchant_id', $merchantId)
            ->whereIn('sb.warehouse_id', $warehouseIds)
            ->where('sb.qty_remaining', '>', 0)
            ->whereNotNull('sb.expiry_date')
            ->where('sb.expiry_date', '<=', $thresholdDate)
            ->whereNull('w.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at');

        $totalCount = (int) (clone $baseQuery)->count();

        $rows = (clone $baseQuery)
            ->select([
                'sb.id',
                'sb.batch_number',
                'sb.warehouse_id',
                'w.name as warehouse_name',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'sb.expiry_date',
                'sb.qty_remaining',
            ])
            ->orderBy('sb.expiry_date')
            ->limit($limit)
            ->get();

        $items = $rows->map(static function ($row) use ($todayLocal, $timezone): array {
            $expiry = Carbon::parse((string) $row->expiry_date, $timezone)->startOfDay();
            $daysRemaining = (int) $todayLocal->diffInDays($expiry, false);

            return [
                'id' => (int) $row->id,
                'batch_number' => (string) ($row->batch_number ?? '—'),
                'warehouse_id' => (int) $row->warehouse_id,
                'warehouse_name' => (string) $row->warehouse_name,
                'product_name' => (string) $row->product_name,
                'variant_name' => $row->variant_name ? (string) $row->variant_name : null,
                'sku' => $row->sku ? (string) $row->sku : null,
                'expiry_date' => $expiry->toDateString(),
                'days_remaining' => $daysRemaining,
                'qty_remaining' => round((float) $row->qty_remaining, 4),
                'status' => $daysRemaining < 0 ? 'expired' : 'expiring_soon',
            ];
        })->values()->all();

        return [
            'total_count' => $totalCount,
            'items' => $items,
        ];
    }

    /**
     * @param  array<int, int>  $warehouseIds
     * @return array<int, array{bucket: string, label: string, stock_in: float, stock_out: float}>
     */
    private function buildStockMovements(int $merchantId, array $warehouseIds, DashboardPeriod $period): array
    {
        $buckets = $period->buckets();
        $map = [];
        foreach ($buckets as $b) {
            $map[$b['key']] = [
                'bucket' => $b['key'],
                'label' => $b['label'],
                'stock_in' => 0.0,
                'stock_out' => 0.0,
            ];
        }

        if (! empty($warehouseIds) && Schema::hasTable('stock_mutations')) {
            if (DB::getDriverName() === 'pgsql') {
                $bucketFormat = $period->granularity === 'hour' ? 'HH24' : 'YYYY-MM-DD';

                $rows = DB::table('stock_mutations')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('warehouse_id', $warehouseIds)
                    ->whereBetween('mutated_at', [$period->startUtc, $period->endUtc])
                    ->selectRaw(
                        "TO_CHAR((mutated_at AT TIME ZONE 'UTC') AT TIME ZONE ?, '{$bucketFormat}') as bucket_key,
                         COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END), 0) as stock_in,
                         COALESCE(SUM(CASE WHEN quantity < 0 THEN ABS(quantity) ELSE 0 END), 0) as stock_out",
                        [$period->timezone]
                    )
                    ->groupByRaw('1')
                    ->get();

                foreach ($rows as $row) {
                    $key = (string) $row->bucket_key;
                    if (! isset($map[$key])) {
                        continue;
                    }
                    $map[$key]['stock_in'] += (float) $row->stock_in;
                    $map[$key]['stock_out'] += (float) $row->stock_out;
                }
            } else {
                $rows = DB::table('stock_mutations')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('warehouse_id', $warehouseIds)
                    ->whereBetween('mutated_at', [$period->startUtc, $period->endUtc])
                    ->get(['mutated_at', 'quantity']);

                foreach ($rows as $row) {
                    if (! $row->mutated_at) {
                        continue;
                    }
                    $key = $period->bucketKeyForTimestamp($row->mutated_at);
                    if (! isset($map[$key])) {
                        continue;
                    }
                    $qty = (float) $row->quantity;
                    if ($qty > 0) {
                        $map[$key]['stock_in'] += $qty;
                    } elseif ($qty < 0) {
                        $map[$key]['stock_out'] += abs($qty);
                    }
                }
            }
        }

        return array_values(array_map(static fn (array $e) => [
            'bucket' => $e['bucket'],
            'label' => $e['label'],
            'stock_in' => round($e['stock_in'], 2),
            'stock_out' => round($e['stock_out'], 2),
        ], $map));
    }

    /**
     * @return array<int, array{key: string, label: string, count: int, percentage: float}>
     */
    private function buildStockHealth(int $activeSkuCount, int $lowOnlyCount, int $outOfStockCount): array
    {
        $total = max($activeSkuCount, $lowOnlyCount + $outOfStockCount);
        $healthyCount = max(0, $total - $lowOnlyCount - $outOfStockCount);

        if ($total === 0) {
            return [];
        }

        $entries = [
            ['key' => 'healthy', 'label' => 'Stok Aman', 'count' => $healthyCount],
            ['key' => 'low', 'label' => 'Menipis', 'count' => $lowOnlyCount],
            ['key' => 'out', 'label' => 'Habis', 'count' => $outOfStockCount],
        ];

        return array_values(array_map(static fn (array $e) => [
            'key' => $e['key'],
            'label' => $e['label'],
            'count' => $e['count'],
            'percentage' => round(($e['count'] / $total) * 100, 1),
        ], array_filter($entries, static fn (array $e) => $e['count'] > 0)));
    }

    /**
     * @param  array<int, int>  $warehouseIds
     * @return array<int, array{product_variant_id: int, product_name: string, variant_name: string|null, sku: string|null, quantity_out: float, unit_name: string}>
     */
    private function buildFastMoving(int $merchantId, array $warehouseIds, DashboardPeriod $period, int $limit): array
    {
        if (empty($warehouseIds) || ! Schema::hasTable('stock_mutations')) {
            return [];
        }

        $rows = DB::table('stock_mutations as sm')
            ->join('product_variants as pv', 'pv.id', '=', 'sm.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('sm.merchant_id', $merchantId)
            ->whereIn('sm.warehouse_id', $warehouseIds)
            ->where('sm.quantity', '<', 0)
            ->whereBetween('sm.mutated_at', [$period->startUtc, $period->endUtc])
            ->groupBy('sm.product_variant_id', 'p.name', 'pv.name', 'pv.sku')
            ->selectRaw('sm.product_variant_id, p.name as product_name, pv.name as variant_name, pv.sku, COALESCE(SUM(ABS(sm.quantity)), 0) as qty_out')
            ->orderByDesc('qty_out')
            ->limit($limit)
            ->get();

        $variantIds = $rows->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all();
        $unitNames = $this->resolveBaseUnitNames($merchantId, $variantIds);

        return $rows->map(static function ($row) use ($unitNames): array {
            $variantId = (int) $row->product_variant_id;

            return [
                'product_variant_id' => $variantId,
                'product_name' => (string) $row->product_name,
                'variant_name' => $row->variant_name ? (string) $row->variant_name : null,
                'sku' => $row->sku ? (string) $row->sku : null,
                'quantity_out' => round((float) $row->qty_out, 4),
                'unit_name' => $unitNames[$variantId] ?? 'Unit',
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, int>  $warehouseIds
     * @return array{
     *     counts: array{pending_requests: int, in_transit_transfers: int, active_opnames: int},
     *     pending_transfers: array<int, array<string, mixed>>,
     *     pending_requests: array<int, array<string, mixed>>,
     *     active_opnames: array<int, array<string, mixed>>
     * }
     */
    private function fetchWarehouseQueues(int $merchantId, array $warehouseIds): array
    {
        if (empty($warehouseIds)) {
            return [
                'counts' => ['pending_requests' => 0, 'in_transit_transfers' => 0, 'active_opnames' => 0],
                'pending_transfers' => [],
                'pending_requests' => [],
                'active_opnames' => [],
            ];
        }

        // Transfers (draft / shipped)
        $transferStatuses = [StockTransferStatus::Draft->value, StockTransferStatus::Shipped->value];
        $transferBase = DB::table('stock_transfers as st')
            ->join('warehouses as fw', 'fw.id', '=', 'st.from_warehouse_id')
            ->join('warehouses as tw', 'tw.id', '=', 'st.to_warehouse_id')
            ->where('st.merchant_id', $merchantId)
            ->whereNull('st.deleted_at')
            ->whereIn('st.status', $transferStatuses)
            ->where(function ($sub) use ($warehouseIds) {
                $sub->whereIn('st.from_warehouse_id', $warehouseIds)
                    ->orWhereIn('st.to_warehouse_id', $warehouseIds);
            });

        $inTransitCount = (int) (clone $transferBase)
            ->where('st.status', StockTransferStatus::Shipped->value)
            ->count();

        $pendingTransfers = (clone $transferBase)
            ->select([
                'st.id',
                'st.document_number',
                'fw.name as from_warehouse_name',
                'tw.name as to_warehouse_name',
                'st.status',
                'st.transfer_date',
            ])
            ->orderByRaw('CASE WHEN st.status = ? THEN 0 ELSE 1 END ASC', [StockTransferStatus::Shipped->value])
            ->orderByDesc('st.id')
            ->limit(8)
            ->get()
            ->map(static function ($r): array {
                $status = (string) $r->status;

                return [
                    'id' => (int) $r->id,
                    'document_number' => (string) $r->document_number,
                    'from_warehouse_name' => (string) $r->from_warehouse_name,
                    'to_warehouse_name' => (string) $r->to_warehouse_name,
                    'status' => $status,
                    'status_label' => StockTransferStatus::tryFrom($status)?->label() ?? ucfirst($status),
                    'transfer_date' => $r->transfer_date ? (string) $r->transfer_date : null,
                ];
            })
            ->values()
            ->all();

        // Stock Requests (submitted / approved / partial_transferred)
        $requestStatuses = [
            StockRequestStatus::Submitted->value,
            StockRequestStatus::Approved->value,
            StockRequestStatus::PartialTransferred->value,
        ];
        $pendingRequests = [];
        $pendingRequestsCount = 0;

        if (Schema::hasTable('stock_requests')) {
            $reqBase = DB::table('stock_requests as sr')
                ->leftJoin('branches as b', 'b.id', '=', 'sr.branch_id')
                ->leftJoin('warehouses as dw', 'dw.id', '=', 'sr.destination_warehouse_id')
                ->where('sr.merchant_id', $merchantId)
                ->whereNull('sr.deleted_at')
                ->whereIn('sr.status', $requestStatuses)
                ->where(function ($sub) use ($warehouseIds) {
                    $sub->whereIn('sr.destination_warehouse_id', $warehouseIds)
                        ->orWhereIn('sr.source_warehouse_id', $warehouseIds);
                });

            $pendingRequestsCount = (int) (clone $reqBase)->count();
            $pendingRequests = (clone $reqBase)
                ->select([
                    'sr.id',
                    'sr.document_number',
                    'b.name as branch_name',
                    'dw.name as destination_warehouse_name',
                    'sr.status',
                    'sr.request_date',
                ])
                ->orderByDesc('sr.id')
                ->limit(8)
                ->get()
                ->map(static function ($r): array {
                    $status = (string) $r->status;

                    return [
                        'id' => (int) $r->id,
                        'document_number' => (string) $r->document_number,
                        'branch_name' => $r->branch_name ? (string) $r->branch_name : '—',
                        'destination_warehouse_name' => $r->destination_warehouse_name ? (string) $r->destination_warehouse_name : '—',
                        'status' => $status,
                        'status_label' => StockRequestStatus::tryFrom($status)?->label() ?? ucfirst($status),
                        'request_date' => $r->request_date ? (string) $r->request_date : null,
                    ];
                })
                ->values()
                ->all();
        }

        // Active Stock Opnames (draft / in_progress / in_review)
        $activeOpnames = [];
        $activeOpnamesCount = 0;

        if (Schema::hasTable('stock_opnames')) {
            $opnameStatuses = [
                StockOpnameStatus::Draft->value,
                StockOpnameStatus::InProgress->value,
                StockOpnameStatus::InReview->value,
            ];

            $opBase = DB::table('stock_opnames as so')
                ->join('warehouses as w', 'w.id', '=', 'so.warehouse_id')
                ->where('so.merchant_id', $merchantId)
                ->whereNull('so.deleted_at')
                ->whereIn('so.warehouse_id', $warehouseIds)
                ->whereIn('so.status', $opnameStatuses);

            $activeOpnamesCount = (int) (clone $opBase)->count();
            $activeOpnames = (clone $opBase)
                ->select([
                    'so.id',
                    'so.document_number',
                    'w.name as warehouse_name',
                    'so.status',
                    'so.opname_date',
                ])
                ->orderByDesc('so.id')
                ->limit(5)
                ->get()
                ->map(static function ($r): array {
                    $status = (string) $r->status;

                    return [
                        'id' => (int) $r->id,
                        'document_number' => (string) $r->document_number,
                        'warehouse_name' => (string) $r->warehouse_name,
                        'status' => $status,
                        'status_label' => StockOpnameStatus::tryFrom($status)?->label() ?? ucfirst($status),
                        'opname_date' => $r->opname_date ? (string) $r->opname_date : null,
                    ];
                })
                ->values()
                ->all();
        }

        return [
            'counts' => [
                'pending_requests' => $pendingRequestsCount,
                'in_transit_transfers' => $inTransitCount,
                'active_opnames' => $activeOpnamesCount,
            ],
            'pending_transfers' => $pendingTransfers,
            'pending_requests' => $pendingRequests,
            'active_opnames' => $activeOpnames,
        ];
    }

    /**
     * @param  array<int, int>  $variantIds
     * @return array<int, string>
     */
    private function resolveBaseUnitNames(int $merchantId, array $variantIds): array
    {
        if (empty($variantIds) || ! Schema::hasTable('product_variant_units') || ! Schema::hasTable('units')) {
            return [];
        }

        $rows = DB::table('product_variant_units as pvu')
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->where('pvu.merchant_id', $merchantId)
            ->whereIn('pvu.product_variant_id', $variantIds)
            ->where('pvu.is_base', true)
            ->whereNull('pvu.deleted_at')
            ->get(['pvu.product_variant_id', 'u.code', 'u.name']);

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->product_variant_id] = (string) ($row->code ?: $row->name);
        }

        return $map;
    }
}
