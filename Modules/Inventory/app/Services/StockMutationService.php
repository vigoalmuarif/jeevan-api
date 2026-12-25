<?php

namespace Modules\Inventory\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Support\DataTableConfig;
use Modules\Core\Support\ServerSideTable;
use Modules\Inventory\Enums\MutationType;
use Modules\Inventory\Models\StockMutation;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockMutationService
{
    public function __construct(
        protected StockMutation $model,
        protected WarehouseStockService $warehouseStockService,
    ) {}

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $tz = $this->resolveMerchantTimezone();

        $config = new DataTableConfig(
            allowedFields: [
                'id', 'product_id', 'product_name', 'product_type', 'product_variant_id', 'variant_name', 'sku',
                'warehouse_id', 'warehouse_name', 'warehouse_code', 'mutation_type',
                'quantity', 'quantity_before', 'quantity_after', 'unit_cost', 'total_cost',
                'avg_cost_after', 'reference_type', 'reference_id', 'reference_number', 'notes', 'mutated_at',
            ],
            allowedFilters: $this->buildAllowedFilters($merchantId, $tz),
            allowedSorts: $this->buildAllowedSorts($canViewCost),
            searchableColumns: [],
            defaultSort: '-mutated_at',
        );

        $query = $this->buildBaseQuery($merchantId, $accessibleBranchIds);
        $paginator = ServerSideTable::paginate($query, $config, $request);

        $branchFilterId = $request->input('filter.branch_id');
        $selectedBranchId = is_numeric($branchFilterId) ? (int) $branchFilterId : null;
        $this->hydrateMutationRows($paginator->getCollection(), $merchantId, $canViewCost, $selectedBranchId);

        return $paginator;
    }

    public function getSummary(Request $request): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $tz = $this->resolveMerchantTimezone();

        $baseQuery = $this->buildBaseQuery($merchantId, $accessibleBranchIds);
        $filtered = QueryBuilder::for($baseQuery, $request)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId, $tz))
            ->getEloquentBuilder();

        $row = (clone $filtered)
            ->reorder()
            ->select([])
            ->selectRaw('
                COUNT(*) as total_mutations,
                COALESCE(SUM(CASE WHEN stock_mutations.quantity > 0 THEN 1 ELSE 0 END), 0) as in_count,
                COALESCE(SUM(CASE WHEN stock_mutations.quantity < 0 THEN 1 ELSE 0 END), 0) as out_count,
                COALESCE(SUM(CASE WHEN stock_mutations.quantity > 0 THEN stock_mutations.quantity ELSE 0 END), 0) as total_in_qty,
                COALESCE(SUM(CASE WHEN stock_mutations.quantity < 0 THEN ABS(stock_mutations.quantity) ELSE 0 END), 0) as total_out_qty,
                COALESCE(SUM(stock_mutations.quantity), 0) as net_qty,
                COALESCE(SUM(CASE WHEN stock_mutations.quantity > 0 THEN ABS(stock_mutations.total_cost) ELSE 0 END), 0) as total_in_value,
                COALESCE(SUM(CASE WHEN stock_mutations.quantity < 0 THEN ABS(stock_mutations.total_cost) ELSE 0 END), 0) as total_out_value,
                COALESCE(SUM(stock_mutations.total_cost), 0) as net_value
            ')
            ->first();

        return [
            'total_mutations' => (int) ($row->total_mutations ?? 0),
            'in_count' => (int) ($row->in_count ?? 0),
            'out_count' => (int) ($row->out_count ?? 0),
            'total_in_qty' => round((float) ($row->total_in_qty ?? 0), 4),
            'total_out_qty' => round((float) ($row->total_out_qty ?? 0), 4),
            'net_qty' => round((float) ($row->net_qty ?? 0), 4),
            'can_view_cost' => $canViewCost,
            'total_in_value' => $canViewCost ? round((float) ($row->total_in_value ?? 0), 2) : null,
            'total_out_value' => $canViewCost ? round((float) ($row->total_out_value ?? 0), 2) : null,
            'net_value' => $canViewCost ? round((float) ($row->net_value ?? 0), 2) : null,
        ];
    }

    public function getFilterOptions(): array
    {
        $this->requireMerchant();
        $base = $this->warehouseStockService->getFilterOptions();

        return [
            'branches' => $base['branches'] ?? [],
            'warehouses' => $base['warehouses'] ?? [],
            'mutation_types' => MutationType::options(),
            'can_view_cost' => $this->canViewCost(),
            'merchant_timezone' => $this->resolveMerchantTimezone(),
        ];
    }

    /**
     * Pencarian cepat varian produk untuk selektor Kartu Stok (ringan untuk ribuan SKU).
     */
    public function getVariantOptions(Request $request): array
    {
        $merchantId = $this->requireMerchant();
        $warehouseId = $request->filled('warehouse_id') && is_numeric($request->input('warehouse_id'))
            ? (int) $request->input('warehouse_id')
            : null;
        $search = trim((string) $request->input('search', ''));
        $limit = max(1, min((int) $request->integer('limit', 30), 100));

        if ($warehouseId !== null) {
            $this->assertCanAccessWarehouse($merchantId, $warehouseId);
        }

        $query = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('product_variant_units as bu', function ($join) use ($merchantId) {
                $join->on('bu.product_variant_id', '=', 'pv.id')
                    ->where('bu.merchant_id', '=', $merchantId)
                    ->where('bu.is_base', '=', true)
                    ->whereNull('bu.deleted_at');
            })
            ->leftJoin('units as u', 'u.id', '=', 'bu.unit_id')
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
            ->where('p.track_stock', true)
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at');

        if ($warehouseId !== null) {
            $query->leftJoin('warehouse_stocks as ws', function ($join) use ($merchantId, $warehouseId) {
                $join->on('ws.product_variant_id', '=', 'pv.id')
                    ->where('ws.merchant_id', '=', $merchantId)
                    ->where('ws.warehouse_id', '=', $warehouseId);
            });
        }

        if ($search !== '') {
            $likeOp = $this->likeOperator();
            $pattern = '%'.$this->escapeLike($search).'%';
            $query->where(function ($sub) use ($likeOp, $pattern, $merchantId) {
                $sub->whereRaw("p.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("pv.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("pv.sku {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereExists(function ($bSub) use ($likeOp, $pattern, $merchantId) {
                        $bSub->selectRaw('1')
                            ->from('product_variant_units as pvu_search')
                            ->whereColumn('pvu_search.product_variant_id', 'pv.id')
                            ->where('pvu_search.merchant_id', $merchantId)
                            ->whereNull('pvu_search.deleted_at')
                            ->whereRaw("pvu_search.barcode {$likeOp} ? ESCAPE '\\'", [$pattern]);
                    });
            });
        }

        $selects = [
            'pv.id as product_variant_id',
            'p.id as product_id',
            'p.name as product_name',
            'p.type as product_type',
            'pv.name as variant_name',
            'pv.sku',
            'u.name as base_unit_name',
            'u.code as base_unit_code',
        ];

        if ($warehouseId !== null) {
            $selects[] = 'ws.quantity as current_quantity';
            $query->orderByRaw('CASE WHEN ws.id IS NOT NULL THEN 0 ELSE 1 END ASC');
        }

        $rows = $query
            ->orderBy('p.name')
            ->orderBy('pv.name')
            ->limit($limit)
            ->get($selects);

        return $rows->map(fn ($row) => [
            'product_variant_id' => (int) $row->product_variant_id,
            'product_id' => (int) $row->product_id,
            'product_name' => $row->product_name,
            'product_type' => $row->product_type,
            'variant_name' => $row->variant_name,
            'sku' => $row->sku,
            'base_unit_name' => $row->base_unit_name ?? '',
            'base_unit_code' => $row->base_unit_code ?? '',
            'current_quantity' => isset($row->current_quantity) && $row->current_quantity !== null
                ? round((float) $row->current_quantity, 4)
                : null,
        ])->values()->all();
    }

    public function getDetail(int $mutationId): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $row = $this->buildBaseQuery($merchantId, null)
            ->where('stock_mutations.id', $mutationId)
            ->first();

        if (! $row) {
            abort(404, 'Data mutasi stok tidak ditemukan.');
        }

        if ($accessibleBranchIds !== null) {
            $this->assertCanAccessWarehouse($merchantId, (int) $row->warehouse_id);
        }

        $collection = collect([$row]);
        $this->hydrateMutationRows($collection, $merchantId, $canViewCost, null);
        $hydrated = $collection->first();

        $quantity = (float) $hydrated->quantity;

        return [
            'id' => (int) $hydrated->id,
            'product_id' => (int) $hydrated->product_id,
            'product_name' => $hydrated->product_name,
            'product_type' => $hydrated->product_type ?? 'product',
            'is_product_deleted' => (bool) ($hydrated->is_product_deleted ?? false),
            'product_variant_id' => (int) $hydrated->product_variant_id,
            'variant_name' => $hydrated->variant_name,
            'sku' => $hydrated->sku,
            'branch_id' => $hydrated->branch_id !== null ? (int) $hydrated->branch_id : null,
            'branch_name' => $hydrated->branch_name ?? null,
            'branches' => $hydrated->branches ?? [],
            'warehouse_id' => (int) $hydrated->warehouse_id,
            'warehouse_name' => $hydrated->warehouse_name,
            'warehouse_code' => $hydrated->warehouse_code ?? null,
            'warehouse_type' => $hydrated->warehouse_type ?? 'storage',
            'warehouse_role' => $hydrated->warehouse_role ?? 'backroom',
            'is_warehouse_deleted' => (bool) ($hydrated->is_warehouse_deleted ?? false),
            'mutation_type' => $hydrated->mutation_type,
            'mutation_type_label' => MutationType::labelFor((string) $hydrated->mutation_type),
            'direction' => $quantity >= 0 ? 'in' : 'out',
            'quantity' => $quantity,
            'quantity_before' => (float) $hydrated->quantity_before,
            'quantity_after' => (float) $hydrated->quantity_after,
            'base_unit_name' => $hydrated->base_unit_name ?? '',
            'base_unit_code' => $hydrated->base_unit_code ?? '',
            'can_view_cost' => $canViewCost,
            'unit_cost' => $canViewCost ? (float) $hydrated->unit_cost : null,
            'total_cost' => $canViewCost ? (float) $hydrated->total_cost : null,
            'avg_cost_after' => $canViewCost ? (float) $hydrated->avg_cost_after : null,
            'reference_type' => $hydrated->reference_type,
            'reference_id' => $hydrated->reference_id !== null ? (int) $hydrated->reference_id : null,
            'reference_number' => $hydrated->reference_number,
            'notes' => $hydrated->notes,
            'actor_name' => $hydrated->actor_name ?? null,
            'batches' => $hydrated->batches ?? [],
            'mutated_at' => $hydrated->mutated_at
                ? Carbon::parse($hydrated->mutated_at)->toIso8601String()
                : null,
        ];
    }

    /**
     * Kartu Stok (Bin Card / Stock Card) untuk 1 gudang + 1 varian produk + rentang tanggal.
     * Menyediakan Saldo Awal, Rincian Kronologis (paginated ASC), Total Periode, Saldo Akhir,
     * Lot Traceability, serta pemeriksaan integritas (drift) terhadap warehouse_stocks.
     */
    public function getStockCard(array $params): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $tz = $this->resolveMerchantTimezone();

        $warehouseId = (int) $params['warehouse_id'];
        $variantId = (int) $params['product_variant_id'];
        $dateFrom = isset($params['date_from']) && $params['date_from'] !== '' ? (string) $params['date_from'] : null;
        $dateTo = isset($params['date_to']) && $params['date_to'] !== '' ? (string) $params['date_to'] : null;
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = max(1, min((int) ($params['per_page'] ?? 50), 200));

        $context = $this->resolveStockCardHeader($merchantId, $warehouseId, $variantId);

        $fromUtc = $dateFrom !== null
            ? Carbon::createFromFormat('Y-m-d', $dateFrom, $tz)->startOfDay()->utc()->format('Y-m-d H:i:s')
            : null;
        $toUtc = $dateTo !== null
            ? Carbon::createFromFormat('Y-m-d', $dateTo, $tz)->endOfDay()->utc()->format('Y-m-d H:i:s')
            : null;

        // 1. Saldo Awal Periode: baris mutasi terakhir SEBELUM date_from
        $openingQty = 0.0;
        $openingAvgCost = 0.0;
        $openingValue = 0.0;
        if ($fromUtc !== null) {
            $beforeRow = DB::table('stock_mutations')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $variantId)
                ->where('mutated_at', '<', $fromUtc)
                ->orderByDesc('mutated_at')
                ->orderByDesc('id')
                ->first(['quantity_after', 'avg_cost_after']);

            if ($beforeRow) {
                $openingQty = round((float) $beforeRow->quantity_after, 4);
                $openingAvgCost = round((float) $beforeRow->avg_cost_after, 4);
                $openingValue = round($openingQty * $openingAvgCost, 2);
            }
        }

        // 2. Query dasar dalam periode
        $periodBase = DB::table('stock_mutations as sm')
            ->where('sm.merchant_id', $merchantId)
            ->where('sm.warehouse_id', $warehouseId)
            ->where('sm.product_variant_id', $variantId);

        if ($fromUtc !== null) {
            $periodBase->where('sm.mutated_at', '>=', $fromUtc);
        }
        if ($toUtc !== null) {
            $periodBase->where('sm.mutated_at', '<=', $toUtc);
        }

        // 3. Agregasi periode (1 SQL query)
        $agg = (clone $periodBase)
            ->selectRaw('
                COUNT(*) as total_mutations,
                COALESCE(SUM(CASE WHEN sm.quantity > 0 THEN 1 ELSE 0 END), 0) as in_count,
                COALESCE(SUM(CASE WHEN sm.quantity < 0 THEN 1 ELSE 0 END), 0) as out_count,
                COALESCE(SUM(CASE WHEN sm.quantity > 0 THEN sm.quantity ELSE 0 END), 0) as total_in_qty,
                COALESCE(SUM(CASE WHEN sm.quantity < 0 THEN ABS(sm.quantity) ELSE 0 END), 0) as total_out_qty,
                COALESCE(SUM(sm.quantity), 0) as net_qty,
                COALESCE(SUM(CASE WHEN sm.quantity > 0 THEN ABS(sm.total_cost) ELSE 0 END), 0) as total_in_value,
                COALESCE(SUM(CASE WHEN sm.quantity < 0 THEN ABS(sm.total_cost) ELSE 0 END), 0) as total_out_value,
                COALESCE(SUM(sm.total_cost), 0) as net_value
            ')
            ->first();

        $totalMutations = (int) ($agg->total_mutations ?? 0);

        // 4. Saldo Akhir Periode: baris mutasi terakhir <= toUtc (atau keseluruhan jika toUtc null)
        $closingQuery = DB::table('stock_mutations')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $variantId);

        if ($toUtc !== null) {
            $closingQuery->where('mutated_at', '<=', $toUtc);
        }

        $closingRow = $closingQuery
            ->orderByDesc('mutated_at')
            ->orderByDesc('id')
            ->first(['quantity_after', 'avg_cost_after']);

        if ($closingRow) {
            $closingQty = round((float) $closingRow->quantity_after, 4);
            $closingAvgCost = round((float) $closingRow->avg_cost_after, 4);
            $closingValue = round($closingQty * $closingAvgCost, 2);
        } else {
            $closingQty = $openingQty;
            $closingAvgCost = $openingAvgCost;
            $closingValue = $openingValue;
        }

        // 5. Daftar kronologis (ORDER BY mutated_at ASC, id ASC) dengan pagination
        $rows = (clone $periodBase)
            ->leftJoin('users as actors', 'actors.id', '=', 'sm.created_by')
            ->orderBy('sm.mutated_at', 'asc')
            ->orderBy('sm.id', 'asc')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get([
                'sm.id',
                'sm.mutation_type',
                'sm.quantity',
                'sm.quantity_before',
                'sm.quantity_after',
                'sm.unit_cost',
                'sm.total_cost',
                'sm.avg_cost_after',
                'sm.reference_type',
                'sm.reference_id',
                'sm.reference_number',
                'sm.notes',
                'sm.mutated_at',
                'actors.name as actor_name',
            ]);

        $batchesByMutation = $this->loadBatchesByMutationIds($merchantId, $rows->pluck('id')->all());

        $items = $rows->map(function ($row) use ($canViewCost, $batchesByMutation) {
            $qty = round((float) $row->quantity, 4);
            $qtyAfter = round((float) $row->quantity_after, 4);
            $avgCostAfter = round((float) $row->avg_cost_after, 4);

            return [
                'id' => (int) $row->id,
                'mutated_at' => $row->mutated_at ? Carbon::parse($row->mutated_at)->toIso8601String() : null,
                'mutation_type' => $row->mutation_type,
                'mutation_type_label' => MutationType::labelFor((string) $row->mutation_type),
                'direction' => $qty >= 0 ? 'in' : 'out',
                'in_qty' => $qty > 0 ? $qty : 0.0,
                'out_qty' => $qty < 0 ? round(abs($qty), 4) : 0.0,
                'quantity' => $qty,
                'quantity_before' => round((float) $row->quantity_before, 4),
                'quantity_after' => $qtyAfter,
                'can_view_cost' => $canViewCost,
                'unit_cost' => $canViewCost ? round((float) $row->unit_cost, 4) : null,
                'total_cost' => $canViewCost ? round((float) $row->total_cost, 2) : null,
                'avg_cost_after' => $canViewCost ? $avgCostAfter : null,
                'balance_value' => $canViewCost ? round($qtyAfter * $avgCostAfter, 2) : null,
                'reference_type' => $row->reference_type,
                'reference_id' => $row->reference_id !== null ? (int) $row->reference_id : null,
                'reference_number' => $row->reference_number,
                'notes' => $row->notes,
                'actor_name' => $row->actor_name,
                'batches' => $batchesByMutation->get((int) $row->id, []),
            ];
        })->values()->all();

        // 6. Pemeriksaan integritas real-time: saldo mutasi terakhir sepanjang masa vs warehouse_stocks.quantity
        $latestLedgerRow = DB::table('stock_mutations')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $variantId)
            ->orderByDesc('mutated_at')
            ->orderByDesc('id')
            ->first(['quantity_after']);

        $currentStockRow = DB::table('warehouse_stocks')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $variantId)
            ->first(['quantity', 'avg_cost']);

        $ledgerLatestQty = $latestLedgerRow ? round((float) $latestLedgerRow->quantity_after, 4) : 0.0;
        $currentStockQty = $currentStockRow ? round((float) $currentStockRow->quantity, 4) : 0.0;
        $driftQty = round($currentStockQty - $ledgerLatestQty, 4);
        $hasDrift = abs($driftQty) > 0.0001;

        $lastPage = max(1, (int) ceil($totalMutations / $perPage));

        return [
            'warehouse' => $context['warehouse'],
            'product' => $context['product'],
            'period' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'timezone' => $tz,
            ],
            'can_view_cost' => $canViewCost,
            'opening' => [
                'quantity' => $openingQty,
                'avg_cost' => $canViewCost ? $openingAvgCost : null,
                'value' => $canViewCost ? $openingValue : null,
            ],
            'summary' => [
                'total_mutations' => $totalMutations,
                'in_count' => (int) ($agg->in_count ?? 0),
                'out_count' => (int) ($agg->out_count ?? 0),
                'total_in_qty' => round((float) ($agg->total_in_qty ?? 0), 4),
                'total_out_qty' => round((float) ($agg->total_out_qty ?? 0), 4),
                'net_qty' => round((float) ($agg->net_qty ?? 0), 4),
                'total_in_value' => $canViewCost ? round((float) ($agg->total_in_value ?? 0), 2) : null,
                'total_out_value' => $canViewCost ? round((float) ($agg->total_out_value ?? 0), 2) : null,
                'net_value' => $canViewCost ? round((float) ($agg->net_value ?? 0), 2) : null,
            ],
            'closing' => [
                'quantity' => $closingQty,
                'avg_cost' => $canViewCost ? $closingAvgCost : null,
                'value' => $canViewCost ? $closingValue : null,
            ],
            'integrity' => [
                'has_drift' => $hasDrift,
                'ledger_latest_qty' => $ledgerLatestQty,
                'current_stock_qty' => $currentStockQty,
                'drift_qty' => $driftQty,
            ],
            'items' => $items,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $totalMutations,
                'last_page' => $lastPage,
            ],
        ];
    }

    public function streamExportCsv(Request $request): StreamedResponse
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $tz = $this->resolveMerchantTimezone();

        $branchFilterId = $request->input('filter.branch_id');
        $selectedBranchId = is_numeric($branchFilterId) ? (int) $branchFilterId : null;

        $baseQuery = $this->buildBaseQuery($merchantId, $accessibleBranchIds);
        $query = QueryBuilder::for($baseQuery, $request)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId, $tz))
            ->allowedSorts(...$this->buildAllowedSorts($canViewCost))
            ->defaultSort('-mutated_at')
            ->getEloquentBuilder();

        $filename = 'mutasi-stok-'.now($tz)->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query, $merchantId, $canViewCost, $selectedBranchId, $tz) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");

            $headers = [
                'Waktu ('.$tz.')',
                'SKU',
                'Produk',
                'Varian',
                'Jenis Item',
                'Gudang',
                'Kode Gudang',
                'Peran Lokasi',
                'Cabang',
                'Tipe Mutasi',
                'Arah',
                'No. Referensi',
                'Perubahan Qty',
                'Stok Sebelum',
                'Stok Sesudah',
                'Satuan Dasar',
            ];

            if ($canViewCost) {
                $headers[] = 'HPP / Unit';
                $headers[] = 'Total Nilai Mutasi';
                $headers[] = 'HPP Rata-rata Sesudah';
            }

            $headers[] = 'Batch / Lot';
            $headers[] = 'Petugas';
            $headers[] = 'Catatan';

            fputcsv($out, $headers);

            $query->chunk(500, function (Collection $chunk) use ($out, $merchantId, $canViewCost, $selectedBranchId, $tz) {
                $this->hydrateMutationRows($chunk, $merchantId, $canViewCost, $selectedBranchId);

                foreach ($chunk as $row) {
                    $qty = (float) $row->quantity;
                    $branchNames = collect($row->branches ?? [])->pluck('name')->implode('; ');
                    $batchSummary = collect($row->batches ?? [])
                        ->map(fn ($b) => ($b['batch_number'] ?: '-').' ('.($b['quantity'] > 0 ? '+' : '').$b['quantity'].')')
                        ->implode('; ');

                    $csvRow = [
                        $row->mutated_at ? Carbon::parse($row->mutated_at)->setTimezone($tz)->format('Y-m-d H:i:s') : '',
                        $this->csvSafe((string) $row->sku),
                        $this->csvSafe((string) $row->product_name),
                        $this->csvSafe((string) ($row->variant_name ?: 'Default')),
                        $this->productTypeLabel((string) ($row->product_type ?? 'product')),
                        $this->csvSafe((string) $row->warehouse_name),
                        $this->csvSafe((string) ($row->warehouse_code ?? '')),
                        $this->warehouseRoleLabel((string) ($row->warehouse_role ?? 'backroom')),
                        $this->csvSafe($branchNames ?: 'Gudang Pusat (DC)'),
                        MutationType::labelFor((string) $row->mutation_type),
                        $qty >= 0 ? 'Masuk' : 'Keluar',
                        $this->csvSafe((string) ($row->reference_number ?? '')),
                        number_format($qty, 4, '.', ''),
                        number_format((float) $row->quantity_before, 4, '.', ''),
                        number_format((float) $row->quantity_after, 4, '.', ''),
                        $this->csvSafe((string) ($row->base_unit_code ?: $row->base_unit_name ?: '')),
                    ];

                    if ($canViewCost) {
                        $csvRow[] = number_format((float) $row->unit_cost, 2, '.', '');
                        $csvRow[] = number_format((float) $row->total_cost, 2, '.', '');
                        $csvRow[] = number_format((float) $row->avg_cost_after, 2, '.', '');
                    }

                    $csvRow[] = $this->csvSafe($batchSummary);
                    $csvRow[] = $this->csvSafe((string) ($row->actor_name ?? ''));
                    $csvRow[] = $this->csvSafe((string) ($row->notes ?? ''));

                    fputcsv($out, $csvRow);
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function streamStockCardExportCsv(array $params): StreamedResponse
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $tz = $this->resolveMerchantTimezone();

        $warehouseId = (int) $params['warehouse_id'];
        $variantId = (int) $params['product_variant_id'];
        $dateFrom = isset($params['date_from']) && $params['date_from'] !== '' ? (string) $params['date_from'] : null;
        $dateTo = isset($params['date_to']) && $params['date_to'] !== '' ? (string) $params['date_to'] : null;

        // Ambil header + opening + closing via getStockCard (per_page = 1 agar ringan, baris di-stream chunk 500)
        $cardMeta = $this->getStockCard([
            'warehouse_id' => $warehouseId,
            'product_variant_id' => $variantId,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'page' => 1,
            'per_page' => 1,
        ]);

        $fromUtc = $dateFrom !== null
            ? Carbon::createFromFormat('Y-m-d', $dateFrom, $tz)->startOfDay()->utc()->format('Y-m-d H:i:s')
            : null;
        $toUtc = $dateTo !== null
            ? Carbon::createFromFormat('Y-m-d', $dateTo, $tz)->endOfDay()->utc()->format('Y-m-d H:i:s')
            : null;

        $skuSlug = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $cardMeta['product']['sku']) ?: 'item';
        $filename = 'kartu-stok-'.strtolower($skuSlug).'-'.now($tz)->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use (
            $merchantId,
            $warehouseId,
            $variantId,
            $fromUtc,
            $toUtc,
            $canViewCost,
            $tz,
            $cardMeta
        ) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");

            $unit = (string) ($cardMeta['product']['base_unit_code'] ?: $cardMeta['product']['base_unit_name'] ?: '');
            $periodLabel = ($cardMeta['period']['date_from'] ?? 'Awal').' s/d '.($cardMeta['period']['date_to'] ?? 'Sekarang');

            // Metadata header kartu stok
            fputcsv($out, ['KARTU STOK (BIN CARD)']);
            fputcsv($out, ['Produk', $this->csvSafe($cardMeta['product']['product_name'].($cardMeta['product']['variant_name'] ? ' - '.$cardMeta['product']['variant_name'] : ''))]);
            fputcsv($out, ['SKU', $this->csvSafe((string) $cardMeta['product']['sku'])]);
            fputcsv($out, ['Gudang', $this->csvSafe($cardMeta['warehouse']['name'].($cardMeta['warehouse']['code'] ? ' ('.$cardMeta['warehouse']['code'].')' : ''))]);
            fputcsv($out, ['Periode', $periodLabel.' ('.$tz.')']);
            fputcsv($out, ['Satuan Dasar', $this->csvSafe($unit)]);
            fputcsv($out, []);

            $headers = [
                'Waktu ('.$tz.')',
                'Tipe Mutasi',
                'No. Referensi',
                'Batch / Lot',
                'Masuk',
                'Keluar',
                'Saldo',
            ];
            if ($canViewCost) {
                $headers[] = 'HPP / Unit';
                $headers[] = 'Nilai Mutasi';
                $headers[] = 'HPP Rata-rata';
                $headers[] = 'Nilai Saldo';
            }
            $headers[] = 'Petugas';
            $headers[] = 'Catatan';
            fputcsv($out, $headers);

            // Baris Saldo Awal
            $openingRow = [
                $cardMeta['period']['date_from'] ? $cardMeta['period']['date_from'].' 00:00:00' : '-',
                'SALDO AWAL PERIODE',
                '',
                '',
                '',
                '',
                number_format((float) $cardMeta['opening']['quantity'], 4, '.', ''),
            ];
            if ($canViewCost) {
                $openingRow[] = '';
                $openingRow[] = '';
                $openingRow[] = number_format((float) ($cardMeta['opening']['avg_cost'] ?? 0), 2, '.', '');
                $openingRow[] = number_format((float) ($cardMeta['opening']['value'] ?? 0), 2, '.', '');
            }
            $openingRow[] = '';
            $openingRow[] = '';
            fputcsv($out, $openingRow);

            // Stream baris mutasi kronologis (ASC)
            $query = DB::table('stock_mutations as sm')
                ->leftJoin('users as actors', 'actors.id', '=', 'sm.created_by')
                ->where('sm.merchant_id', $merchantId)
                ->where('sm.warehouse_id', $warehouseId)
                ->where('sm.product_variant_id', $variantId);

            if ($fromUtc !== null) {
                $query->where('sm.mutated_at', '>=', $fromUtc);
            }
            if ($toUtc !== null) {
                $query->where('sm.mutated_at', '<=', $toUtc);
            }

            $query->orderBy('sm.mutated_at', 'asc')
                ->orderBy('sm.id', 'asc')
                ->select([
                    'sm.id',
                    'sm.mutation_type',
                    'sm.quantity',
                    'sm.quantity_after',
                    'sm.unit_cost',
                    'sm.total_cost',
                    'sm.avg_cost_after',
                    'sm.reference_number',
                    'sm.notes',
                    'sm.mutated_at',
                    'actors.name as actor_name',
                ])
                ->chunk(500, function (Collection $chunk) use ($out, $merchantId, $canViewCost, $tz) {
                    $batchesMap = $this->loadBatchesByMutationIds($merchantId, $chunk->pluck('id')->all());

                    foreach ($chunk as $row) {
                        $qty = (float) $row->quantity;
                        $qtyAfter = (float) $row->quantity_after;
                        $avgAfter = (float) $row->avg_cost_after;
                        $batchStr = collect($batchesMap->get((int) $row->id, []))
                            ->map(fn ($b) => ($b['batch_number'] ?: '-').' ('.($b['quantity'] > 0 ? '+' : '').$b['quantity'].')')
                            ->implode('; ');

                        $csvRow = [
                            $row->mutated_at ? Carbon::parse($row->mutated_at)->setTimezone($tz)->format('Y-m-d H:i:s') : '',
                            MutationType::labelFor((string) $row->mutation_type),
                            $this->csvSafe((string) ($row->reference_number ?? '')),
                            $this->csvSafe($batchStr),
                            $qty > 0 ? number_format($qty, 4, '.', '') : '0.0000',
                            $qty < 0 ? number_format(abs($qty), 4, '.', '') : '0.0000',
                            number_format($qtyAfter, 4, '.', ''),
                        ];
                        if ($canViewCost) {
                            $csvRow[] = number_format((float) $row->unit_cost, 2, '.', '');
                            $csvRow[] = number_format((float) $row->total_cost, 2, '.', '');
                            $csvRow[] = number_format($avgAfter, 2, '.', '');
                            $csvRow[] = number_format($qtyAfter * $avgAfter, 2, '.', '');
                        }
                        $csvRow[] = $this->csvSafe((string) ($row->actor_name ?? ''));
                        $csvRow[] = $this->csvSafe((string) ($row->notes ?? ''));

                        fputcsv($out, $csvRow);
                    }
                });

            // Baris Saldo Akhir
            $closingRow = [
                $cardMeta['period']['date_to'] ? $cardMeta['period']['date_to'].' 23:59:59' : '-',
                'SALDO AKHIR PERIODE',
                '',
                '',
                number_format((float) $cardMeta['summary']['total_in_qty'], 4, '.', ''),
                number_format((float) $cardMeta['summary']['total_out_qty'], 4, '.', ''),
                number_format((float) $cardMeta['closing']['quantity'], 4, '.', ''),
            ];
            if ($canViewCost) {
                $closingRow[] = '';
                $closingRow[] = number_format((float) ($cardMeta['summary']['net_value'] ?? 0), 2, '.', '');
                $closingRow[] = number_format((float) ($cardMeta['closing']['avg_cost'] ?? 0), 2, '.', '');
                $closingRow[] = number_format((float) ($cardMeta['closing']['value'] ?? 0), 2, '.', '');
            }
            $closingRow[] = '';
            $closingRow[] = '';
            fputcsv($out, $closingRow);

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    // =========================================================================
    // Query Builders & Hydration (0 N+1, Warehouse-Centric, Branch Isolated)
    // =========================================================================

    private function buildBaseQuery(int $merchantId, ?array $accessibleBranchIds): Builder
    {
        $query = $this->model->newQuery()
            ->join('warehouses', function ($join) use ($merchantId) {
                $join->on('warehouses.id', '=', 'stock_mutations.warehouse_id')
                    ->where('warehouses.merchant_id', '=', $merchantId);
            })
            ->join('product_variants', function ($join) use ($merchantId) {
                $join->on('product_variants.id', '=', 'stock_mutations.product_variant_id')
                    ->where('product_variants.merchant_id', '=', $merchantId);
            })
            ->join('products', function ($join) use ($merchantId) {
                $join->on('products.id', '=', 'product_variants.product_id')
                    ->where('products.merchant_id', '=', $merchantId);
            })
            ->leftJoin('product_variant_units as base_units', function ($join) use ($merchantId) {
                $join->on('base_units.product_variant_id', '=', 'product_variants.id')
                    ->where('base_units.merchant_id', '=', $merchantId)
                    ->where('base_units.is_base', '=', true)
                    ->whereNull('base_units.deleted_at');
            })
            ->leftJoin('units as base_unit', 'base_unit.id', '=', 'base_units.unit_id')
            ->leftJoin('users as actors', 'actors.id', '=', 'stock_mutations.created_by')
            ->where('stock_mutations.merchant_id', $merchantId)
            ->select([
                'stock_mutations.id',
                'products.id as product_id',
                'products.name as product_name',
                'products.type as product_type',
                DB::raw('CASE WHEN products.deleted_at IS NOT NULL OR product_variants.deleted_at IS NOT NULL THEN 1 ELSE 0 END as is_product_deleted'),
                'product_variants.id as product_variant_id',
                'product_variants.name as variant_name',
                'product_variants.sku',
                'warehouses.id as warehouse_id',
                'warehouses.name as warehouse_name',
                'warehouses.code as warehouse_code',
                'warehouses.type as warehouse_type',
                DB::raw('CASE WHEN warehouses.deleted_at IS NOT NULL THEN 1 ELSE 0 END as is_warehouse_deleted'),
                'base_unit.name as base_unit_name',
                'base_unit.code as base_unit_code',
                'actors.name as actor_name',
                'stock_mutations.mutation_type',
                'stock_mutations.quantity',
                'stock_mutations.quantity_before',
                'stock_mutations.quantity_after',
                'stock_mutations.unit_cost',
                'stock_mutations.total_cost',
                'stock_mutations.avg_cost_after',
                'stock_mutations.reference_type',
                'stock_mutations.reference_id',
                'stock_mutations.reference_number',
                'stock_mutations.notes',
                'stock_mutations.mutated_at',
            ]);

        // Isolasi cabang user (fail-closed jika user terbatas namun tidak punya cabang)
        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereExists(function ($sub) use ($merchantId, $accessibleBranchIds) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as ubw')
                        ->join('branches as ub', 'ub.id', '=', 'ubw.branch_id')
                        ->whereColumn('ubw.warehouse_id', 'stock_mutations.warehouse_id')
                        ->where('ubw.merchant_id', $merchantId)
                        ->where('ubw.is_active', true)
                        ->where('ub.merchant_id', $merchantId)
                        ->whereNull('ub.deleted_at')
                        ->whereIn('ub.id', $accessibleBranchIds);
                });
            }
        }

        return $query;
    }

    /**
     * @return array<int, AllowedFilter>
     */
    private function buildAllowedFilters(int $merchantId, string $tz): array
    {
        return [
            AllowedFilter::callback('branch_id', function (Builder $query, mixed $value) use ($merchantId) {
                if (! is_numeric($value)) {
                    return;
                }
                $branchId = (int) $value;
                $query->whereExists(function ($sub) use ($merchantId, $branchId) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as fbw')
                        ->join('branches as fb', 'fb.id', '=', 'fbw.branch_id')
                        ->whereColumn('fbw.warehouse_id', 'stock_mutations.warehouse_id')
                        ->where('fbw.merchant_id', $merchantId)
                        ->where('fbw.is_active', true)
                        ->where('fb.merchant_id', $merchantId)
                        ->whereNull('fb.deleted_at')
                        ->where('fb.id', $branchId);
                });
            }),
            AllowedFilter::exact('warehouse_id', 'stock_mutations.warehouse_id'),
            AllowedFilter::callback('warehouse_role', function (Builder $query, mixed $value) use ($merchantId) {
                $role = is_string($value) ? trim($value) : '';
                if ($role === 'pos_primary') {
                    $query->whereExists(function ($sub) use ($merchantId) {
                        $sub->selectRaw('1')
                            ->from('branch_warehouses as rbw')
                            ->join('branches as rb', 'rb.id', '=', 'rbw.branch_id')
                            ->whereColumn('rbw.warehouse_id', 'stock_mutations.warehouse_id')
                            ->where('rbw.merchant_id', $merchantId)
                            ->where('rbw.is_active', true)
                            ->where('rbw.is_primary', true)
                            ->where('rb.merchant_id', $merchantId)
                            ->whereNull('rb.deleted_at');
                    });
                } elseif ($role === 'distribution_center') {
                    $query->whereNotExists(function ($sub) use ($merchantId) {
                        $sub->selectRaw('1')
                            ->from('branch_warehouses as rbw')
                            ->join('branches as rb', 'rb.id', '=', 'rbw.branch_id')
                            ->whereColumn('rbw.warehouse_id', 'stock_mutations.warehouse_id')
                            ->where('rbw.merchant_id', $merchantId)
                            ->where('rbw.is_active', true)
                            ->where('rb.merchant_id', $merchantId)
                            ->whereNull('rb.deleted_at');
                    });
                } elseif ($role === 'backroom') {
                    $query->whereExists(function ($sub) use ($merchantId) {
                        $sub->selectRaw('1')
                            ->from('branch_warehouses as rbw')
                            ->join('branches as rb', 'rb.id', '=', 'rbw.branch_id')
                            ->whereColumn('rbw.warehouse_id', 'stock_mutations.warehouse_id')
                            ->where('rbw.merchant_id', $merchantId)
                            ->where('rbw.is_active', true)
                            ->where('rb.merchant_id', $merchantId)
                            ->whereNull('rb.deleted_at');
                    })->whereNotExists(function ($sub) use ($merchantId) {
                        $sub->selectRaw('1')
                            ->from('branch_warehouses as rbw2')
                            ->join('branches as rb2', 'rb2.id', '=', 'rbw2.branch_id')
                            ->whereColumn('rbw2.warehouse_id', 'stock_mutations.warehouse_id')
                            ->where('rbw2.merchant_id', $merchantId)
                            ->where('rbw2.is_active', true)
                            ->where('rbw2.is_primary', true)
                            ->where('rb2.merchant_id', $merchantId)
                            ->whereNull('rb2.deleted_at');
                    });
                }
            }),
            AllowedFilter::exact('product_id', 'products.id'),
            AllowedFilter::exact('product_variant_id', 'stock_mutations.product_variant_id'),
            AllowedFilter::exact('product_type', 'products.type'),
            AllowedFilter::exact('mutation_type', 'stock_mutations.mutation_type'),
            AllowedFilter::callback('direction', function (Builder $query, mixed $value) {
                $dir = is_string($value) ? strtolower(trim($value)) : '';
                if ($dir === 'in') {
                    $query->where('stock_mutations.quantity', '>', 0);
                } elseif ($dir === 'out') {
                    $query->where('stock_mutations.quantity', '<', 0);
                }
            }),
            AllowedFilter::callback('date_from', function (Builder $query, mixed $value) use ($tz) {
                $raw = is_string($value) ? trim($value) : '';
                if ($raw === '') {
                    return;
                }
                $fromUtc = Carbon::createFromFormat('Y-m-d', $raw, $tz)->startOfDay()->utc()->format('Y-m-d H:i:s');
                $query->where('stock_mutations.mutated_at', '>=', $fromUtc);
            }),
            AllowedFilter::callback('date_to', function (Builder $query, mixed $value) use ($tz) {
                $raw = is_string($value) ? trim($value) : '';
                if ($raw === '') {
                    return;
                }
                $toUtc = Carbon::createFromFormat('Y-m-d', $raw, $tz)->endOfDay()->utc()->format('Y-m-d H:i:s');
                $query->where('stock_mutations.mutated_at', '<=', $toUtc);
            }),
            AllowedFilter::callback('search', function (Builder $query, mixed $value) use ($merchantId) {
                $term = is_string($value) ? trim($value) : '';
                if ($term === '') {
                    return;
                }
                $likeOp = $this->likeOperator();
                $pattern = '%'.$this->escapeLike($term).'%';

                $query->where(function ($sub) use ($likeOp, $pattern, $merchantId) {
                    $sub->whereRaw("products.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("product_variants.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("product_variants.sku {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("warehouses.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("warehouses.code {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("stock_mutations.reference_number {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("stock_mutations.notes {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereExists(function ($bSub) use ($likeOp, $pattern, $merchantId) {
                            $bSub->selectRaw('1')
                                ->from('product_variant_units as pvu_search')
                                ->whereColumn('pvu_search.product_variant_id', 'stock_mutations.product_variant_id')
                                ->where('pvu_search.merchant_id', $merchantId)
                                ->whereNull('pvu_search.deleted_at')
                                ->whereRaw("pvu_search.barcode {$likeOp} ? ESCAPE '\\'", [$pattern]);
                        });
                });
            }),
        ];
    }

    /**
     * @return array<int, AllowedSort|string>
     */
    private function buildAllowedSorts(bool $canViewCost): array
    {
        $sorts = [
            AllowedSort::callback('mutated_at', function (Builder $query, bool $descending) {
                $dir = $descending ? 'desc' : 'asc';
                $query->orderBy('stock_mutations.mutated_at', $dir)
                    ->orderBy('stock_mutations.id', $dir);
            }),
            AllowedSort::field('product_name', 'products.name'),
            AllowedSort::field('sku', 'product_variants.sku'),
            AllowedSort::field('warehouse_name', 'warehouses.name'),
            AllowedSort::field('mutation_type', 'stock_mutations.mutation_type'),
            AllowedSort::field('quantity', 'stock_mutations.quantity'),
        ];

        if ($canViewCost) {
            $sorts[] = AllowedSort::field('unit_cost', 'stock_mutations.unit_cost');
            $sorts[] = AllowedSort::field('total_cost', 'stock_mutations.total_cost');
        }

        return $sorts;
    }

    private function hydrateMutationRows(Collection $rows, int $merchantId, bool $canViewCost, ?int $selectedBranchId): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $warehouseIds = $rows->pluck('warehouse_id')->unique()->values()->all();
        $mutationIds = $rows->pluck('id')->unique()->values()->all();

        $branchesByWarehouse = $this->loadBranchesByWarehouseIds($merchantId, $warehouseIds);
        $batchesByMutation = $this->loadBatchesByMutationIds($merchantId, $mutationIds);

        foreach ($rows as $row) {
            $whId = (int) $row->warehouse_id;
            $branches = $branchesByWarehouse->get($whId, []);
            $primaryBranch = null;

            if ($selectedBranchId !== null) {
                $primaryBranch = collect($branches)->firstWhere('id', $selectedBranchId);
            }
            if ($primaryBranch === null) {
                $primaryBranch = collect($branches)->firstWhere('is_primary', true) ?? ($branches[0] ?? null);
            }

            $row->branches = $branches;
            $row->branch_id = $primaryBranch['id'] ?? null;
            $row->branch_name = $primaryBranch['name'] ?? null;
            $row->warehouse_role = $this->resolveWarehouseRole($branches);
            $row->batches = $batchesByMutation->get((int) $row->id, []);
            $row->can_view_cost = $canViewCost;
        }
    }

    /**
     * @param  array<int, int>  $warehouseIds
     * @return Collection<int, array<int, array{id: int, name: string, code: string, is_primary: bool}>>
     */
    private function loadBranchesByWarehouseIds(int $merchantId, array $warehouseIds): Collection
    {
        if ($warehouseIds === []) {
            return collect();
        }

        return DB::table('branch_warehouses as bw')
            ->join('branches as b', 'b.id', '=', 'bw.branch_id')
            ->where('bw.merchant_id', $merchantId)
            ->where('bw.is_active', true)
            ->where('b.merchant_id', $merchantId)
            ->whereNull('b.deleted_at')
            ->whereIn('bw.warehouse_id', $warehouseIds)
            ->orderByDesc('bw.is_primary')
            ->orderBy('b.name')
            ->get(['bw.warehouse_id', 'b.id', 'b.name', 'b.code', 'bw.is_primary'])
            ->groupBy('warehouse_id')
            ->map(fn (Collection $items) => $items->map(fn ($b) => [
                'id' => (int) $b->id,
                'name' => $b->name,
                'code' => $b->code,
                'is_primary' => (bool) $b->is_primary,
            ])->values()->all());
    }

    /**
     * @param  array<int, int>  $mutationIds
     * @return Collection<int, array<int, array{stock_batch_id: int, batch_number: string, expiry_date: ?string, quantity: float}>>
     */
    private function loadBatchesByMutationIds(int $merchantId, array $mutationIds): Collection
    {
        if ($mutationIds === [] || ! $this->hasBatchTables()) {
            return collect();
        }

        return DB::table('stock_mutation_batches as smb')
            ->join('stock_batches as sb', 'sb.id', '=', 'smb.stock_batch_id')
            ->where('smb.merchant_id', $merchantId)
            ->where('sb.merchant_id', $merchantId)
            ->whereIn('smb.stock_mutation_id', $mutationIds)
            ->orderBy('smb.id')
            ->get([
                'smb.stock_mutation_id',
                'smb.stock_batch_id',
                'smb.quantity',
                'sb.batch_number',
                'sb.expiry_date',
            ])
            ->groupBy('stock_mutation_id')
            ->map(fn (Collection $items) => $items->map(fn ($b) => [
                'stock_batch_id' => (int) $b->stock_batch_id,
                'batch_number' => (string) ($b->batch_number ?? ''),
                'expiry_date' => $b->expiry_date ? Carbon::parse($b->expiry_date)->toDateString() : null,
                'quantity' => round((float) $b->quantity, 4),
            ])->values()->all());
    }

    private function resolveStockCardHeader(int $merchantId, int $warehouseId, int $variantId): array
    {
        $warehouse = DB::table('warehouses')
            ->where('id', $warehouseId)
            ->where('merchant_id', $merchantId)
            ->first(['id', 'name', 'code', 'type', 'deleted_at']);

        if (! $warehouse) {
            throw ValidationException::withMessages(['warehouse_id' => 'Gudang tidak ditemukan.']);
        }

        $this->assertCanAccessWarehouse($merchantId, $warehouseId);

        $variant = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('product_variant_units as bu', function ($join) use ($merchantId) {
                $join->on('bu.product_variant_id', '=', 'pv.id')
                    ->where('bu.merchant_id', '=', $merchantId)
                    ->where('bu.is_base', '=', true)
                    ->whereNull('bu.deleted_at');
            })
            ->leftJoin('units as u', 'u.id', '=', 'bu.unit_id')
            ->where('pv.id', $variantId)
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->first([
                'pv.id as product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'p.type as product_type',
                'pv.name as variant_name',
                'pv.sku',
                'u.name as base_unit_name',
                'u.code as base_unit_code',
                'p.deleted_at as product_deleted_at',
                'pv.deleted_at as variant_deleted_at',
            ]);

        if (! $variant) {
            throw ValidationException::withMessages(['product_variant_id' => 'Produk / varian tidak ditemukan.']);
        }

        $branches = $this->loadBranchesByWarehouseIds($merchantId, [$warehouseId])->get($warehouseId, []);

        return [
            'warehouse' => [
                'id' => (int) $warehouse->id,
                'name' => $warehouse->name,
                'code' => $warehouse->code,
                'type' => $warehouse->type,
                'warehouse_role' => $this->resolveWarehouseRole($branches),
                'branches' => $branches,
                'is_deleted' => $warehouse->deleted_at !== null,
            ],
            'product' => [
                'product_id' => (int) $variant->product_id,
                'product_variant_id' => (int) $variant->product_variant_id,
                'product_name' => $variant->product_name,
                'product_type' => $variant->product_type,
                'variant_name' => $variant->variant_name,
                'sku' => $variant->sku,
                'base_unit_name' => $variant->base_unit_name ?? '',
                'base_unit_code' => $variant->base_unit_code ?? '',
                'is_deleted' => $variant->product_deleted_at !== null || $variant->variant_deleted_at !== null,
            ],
        ];
    }

    /**
     * @param  array<int, array{id: int, name: string, code: string, is_primary: bool}>  $branches
     */
    private function resolveWarehouseRole(array $branches): string
    {
        if ($branches === []) {
            return 'distribution_center';
        }

        foreach ($branches as $branch) {
            if (! empty($branch['is_primary'])) {
                return 'pos_primary';
            }
        }

        return 'backroom';
    }

    // =========================================================================
    // Security, Tenant, Branch & Helpers
    // =========================================================================

    private function requireMerchant(): int
    {
        abort_unless(MerchantContext::check(), 403, 'Merchant context is required.');

        return (int) MerchantContext::id();
    }

    private function canViewCost(): bool
    {
        $user = auth()->guard('merchant')->user() ?? auth()->user();
        if (! $user) {
            return false;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('owner')) {
            return true;
        }

        if (method_exists($user, 'can') && $user->can('inventory.report')) {
            return true;
        }

        return false;
    }

    /**
     * @return array<int, int>|null null = akses semua cabang & DC
     */
    private function accessibleBranchIds(int $merchantId): ?array
    {
        $user = auth()->guard('merchant')->user() ?? auth()->user();
        if (! $user) {
            return null;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('owner')) {
            return null;
        }

        if ((bool) ($user->is_all_branches ?? false)) {
            return null;
        }

        return DB::table('user_branches')
            ->where('merchant_id', $merchantId)
            ->where('user_id', $user->id)
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function assertCanAccessWarehouse(int $merchantId, int $warehouseId): void
    {
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        if ($accessibleBranchIds === null) {
            return;
        }

        if ($accessibleBranchIds === []) {
            abort(403, 'Anda tidak memiliki akses ke gudang ini.');
        }

        $allowed = DB::table('branch_warehouses as bw')
            ->join('branches as b', 'b.id', '=', 'bw.branch_id')
            ->where('bw.merchant_id', $merchantId)
            ->where('bw.warehouse_id', $warehouseId)
            ->where('bw.is_active', true)
            ->where('b.merchant_id', $merchantId)
            ->whereNull('b.deleted_at')
            ->whereIn('b.id', $accessibleBranchIds)
            ->exists();

        abort_unless($allowed, 403, 'Anda tidak memiliki akses ke gudang ini.');
    }

    private function resolveMerchantTimezone(): string
    {
        $tz = MerchantContext::get()?->timezone;
        if (is_string($tz) && $tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
            return $tz;
        }

        return 'Asia/Jakarta';
    }

    private function hasBatchTables(): bool
    {
        if (DB::getDriverName() === 'pgsql') {
            return true;
        }

        return Schema::hasTable('stock_mutation_batches') && Schema::hasTable('stock_batches');
    }

    private function likeOperator(): string
    {
        return DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function csvSafe(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    private function productTypeLabel(string $type): string
    {
        return match ($type) {
            'raw_material' => 'Bahan Baku',
            'semi_finished' => 'Barang Setengah Jadi',
            default => 'Produk Jadi',
        };
    }

    private function warehouseRoleLabel(string $role): string
    {
        return match ($role) {
            'pos_primary' => 'Stok Outlet (POS)',
            'distribution_center' => 'Gudang Pusat (DC)',
            default => 'Gudang Cabang',
        };
    }
}
