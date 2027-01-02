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
use Modules\Inventory\Http\Requests\StoreStockAdjustmentRequest;
use Modules\Inventory\Models\StockAdjustment;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockAdjustmentService
{
    public function __construct(
        protected StockAdjustment $model,
        protected DocumentNumberService $documentNumberService,
        protected StockService $stockService,
        protected WarehouseStockService $warehouseStockService,
    ) {}

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $config = new DataTableConfig(
            allowedFields: [
                'id', 'document_number', 'warehouse_id', 'warehouse_name', 'warehouse_code',
                'adjustment_date', 'reason', 'adjustment_mode', 'status', 'notes', 'items_count', 'created_at',
            ],
            allowedFilters: $this->buildAllowedFilters($merchantId),
            allowedSorts: $this->buildAllowedSorts(),
            searchableColumns: [],
            defaultSort: '-adjustment_date',
            withCount: ['items'],
        );

        $query = $this->buildBaseQuery($merchantId, $accessibleBranchIds);
        $paginator = ServerSideTable::paginate($query, $config, $request);

        $branchFilterId = $request->input('filter.branch_id');
        $selectedBranchId = is_numeric($branchFilterId) ? (int) $branchFilterId : null;
        $this->hydrateListRows($paginator->getCollection(), $merchantId, $canViewCost, $selectedBranchId);

        return $paginator;
    }

    public function getSummary(Request $request): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $baseQuery = $this->buildBaseQuery($merchantId, $accessibleBranchIds);
        $filtered = QueryBuilder::for($baseQuery, $request)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId))
            ->getEloquentBuilder();

        $counts = (clone $filtered)
            ->reorder()
            ->select([])
            ->selectRaw("
                COUNT(*) as total_documents,
                COALESCE(SUM(CASE WHEN stock_adjustments.status = 'draft' THEN 1 ELSE 0 END), 0) as draft_count,
                COALESCE(SUM(CASE WHEN stock_adjustments.status = 'posted' THEN 1 ELSE 0 END), 0) as posted_count,
                COALESCE(SUM(CASE WHEN stock_adjustments.status = 'voided' THEN 1 ELSE 0 END), 0) as voided_count
            ")
            ->first();

        $netValueImpact = null;
        if ($canViewCost) {
            $filteredIds = (clone $filtered)->reorder()->select('stock_adjustments.id');
            $netValue = DB::table('stock_mutations')
                ->where('merchant_id', $merchantId)
                ->where('reference_type', 'stock_adjustment')
                ->whereIn('mutation_type', ['stock_adjustment', 'opening_stock'])
                ->whereIn('reference_id', $filteredIds)
                ->sum('total_cost');
            $netValueImpact = round((float) $netValue, 2);
        }

        return [
            'total_documents' => (int) ($counts->total_documents ?? 0),
            'draft_count' => (int) ($counts->draft_count ?? 0),
            'posted_count' => (int) ($counts->posted_count ?? 0),
            'voided_count' => (int) ($counts->voided_count ?? 0),
            'can_view_cost' => $canViewCost,
            'net_value_impact' => $netValueImpact,
        ];
    }

    public function getFilterOptions(): array
    {
        $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $base = $this->warehouseStockService->getFilterOptions();

        return [
            'branches' => $base['branches'] ?? [],
            'warehouses' => $base['warehouses'] ?? [],
            'has_physical_warehouses' => (bool) ($base['has_physical_warehouses'] ?? true),
            'categories' => $base['categories'] ?? [],
            'reasons' => $this->adjustmentReasons($canViewCost),
            'can_view_cost' => $canViewCost,
        ];
    }

    /**
     * @return array<int, array{value: string, label: string, direction: string, requires_cost_access: bool}>
     */
    private function adjustmentReasons(bool $canViewCost): array
    {
        $all = [
            ['value' => 'stock_opname', 'label' => 'Stock Opname (Hitung Fisik)', 'direction' => 'both', 'requires_cost_access' => false],
            ['value' => 'correction', 'label' => 'Koreksi Stok', 'direction' => 'both', 'requires_cost_access' => false],
            ['value' => 'damaged', 'label' => 'Rusak', 'direction' => 'out', 'requires_cost_access' => false],
            ['value' => 'expired', 'label' => 'Kedaluwarsa', 'direction' => 'out', 'requires_cost_access' => false],
            ['value' => 'lost', 'label' => 'Hilang', 'direction' => 'out', 'requires_cost_access' => false],
            ['value' => 'found', 'label' => 'Ditemukan', 'direction' => 'in', 'requires_cost_access' => false],
            ['value' => 'opening_stock', 'label' => 'Saldo Awal', 'direction' => 'in', 'requires_cost_access' => true],
            ['value' => 'other', 'label' => 'Lainnya', 'direction' => 'both', 'requires_cost_access' => false],
        ];

        // Kembalikan seluruh alasan untuk filter riwayat, plus flag requires_cost_access agar UI form dapat membatasi input Saldo Awal
        return array_map(static fn (array $r) => [
            ...$r,
            'allowed_for_create' => ! $r['requires_cost_access'] || $canViewCost,
        ], $all);
    }

    public function searchProductOptions(
        int $warehouseId,
        string $reason,
        string $search,
        int $perPage = 15,
        ?int $selectedVariantId = null,
    ): array {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $this->assertWarehouse($warehouseId, $merchantId);

        $query = DB::table('products as p')
            ->join('product_variants as pv', 'pv.product_id', '=', 'p.id')
            ->where('p.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
            ->where('p.track_stock', true)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->whereNull('p.deleted_at')
            ->whereNull('pv.deleted_at');

        if ($selectedVariantId !== null) {
            $query->where('pv.id', $selectedVariantId);
        } elseif (! in_array($reason, ['found', 'opening_stock', 'stock_opname', 'correction', 'other'], true)) {
            // Alasan pengurangan murni (damaged, expired, lost) difokuskan pada item yang sudah ada saldo di gudang
            $query->whereExists(function ($stock) use ($merchantId, $warehouseId) {
                $stock->selectRaw('1')
                    ->from('warehouse_stocks as ws')
                    ->whereColumn('ws.product_variant_id', 'pv.id')
                    ->where('ws.merchant_id', $merchantId)
                    ->where('ws.warehouse_id', $warehouseId);
            });
        }

        $trimmed = trim($search);
        if ($trimmed !== '') {
            $likeOp = $this->likeOperator();
            $pattern = '%'.$this->escapeLike($trimmed).'%';
            $hasBarcode = $this->columnExists('product_variant_units', 'barcode');

            $query->where(function ($builder) use ($likeOp, $pattern, $merchantId, $hasBarcode) {
                $builder->whereRaw("p.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("pv.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("pv.sku {$likeOp} ? ESCAPE '\\'", [$pattern]);

                if ($hasBarcode) {
                    $builder->orWhereExists(function ($bSub) use ($likeOp, $pattern, $merchantId) {
                        $bSub->selectRaw('1')
                            ->from('product_variant_units as pvu_search')
                            ->whereColumn('pvu_search.product_variant_id', 'pv.id')
                            ->where('pvu_search.merchant_id', $merchantId)
                            ->whereNull('pvu_search.deleted_at')
                            ->whereRaw("pvu_search.barcode {$likeOp} ? ESCAPE '\\'", [$pattern]);
                    });
                }
            });
        }

        $variants = $query
            ->select([
                'pv.id as product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'p.type as product_type',
                'pv.name as variant_name',
                'pv.sku',
            ])
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->limit(min(max($perPage, 1), 50))
            ->get();

        if ($variants->isEmpty()) {
            return [];
        }

        return $this->hydrateProductOptions($variants, $merchantId, $warehouseId, $canViewCost);
    }

    /**
     * Memuat seluruh item berstok di suatu gudang sekaligus untuk mempercepat Stock Opname.
     */
    public function getWarehouseSnapshot(Request $request): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();

        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'product_type' => ['nullable', 'in:product,raw_material,semi_finished'],
            'include_zero' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $warehouseId = (int) $validated['warehouse_id'];
        $this->assertWarehouse($warehouseId, $merchantId);

        $includeZero = filter_var($validated['include_zero'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $limit = (int) ($validated['limit'] ?? 150);

        $query = DB::table('warehouse_stocks as ws')
            ->join('product_variants as pv', function ($join) use ($merchantId) {
                $join->on('pv.id', '=', 'ws.product_variant_id')
                    ->where('pv.merchant_id', '=', $merchantId);
            })
            ->join('products as p', function ($join) use ($merchantId) {
                $join->on('p.id', '=', 'pv.product_id')
                    ->where('p.merchant_id', '=', $merchantId);
            })
            ->where('ws.merchant_id', $merchantId)
            ->where('ws.warehouse_id', $warehouseId)
            ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
            ->where('p.track_stock', true)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->whereNull('p.deleted_at')
            ->whereNull('pv.deleted_at');

        if (! $includeZero) {
            $query->where('ws.quantity', '<>', 0);
        }

        if (! empty($validated['category_id'])) {
            $query->where('p.category_id', (int) $validated['category_id']);
        }

        if (! empty($validated['product_type'])) {
            $query->where('p.type', (string) $validated['product_type']);
        }

        $variants = $query
            ->select([
                'pv.id as product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'p.type as product_type',
                'pv.name as variant_name',
                'pv.sku',
            ])
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->limit($limit)
            ->get();

        if ($variants->isEmpty()) {
            return [];
        }

        return $this->hydrateProductOptions($variants, $merchantId, $warehouseId, $canViewCost);
    }

    public function findForCurrentMerchant(int $id): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();

        $adjustment = $this->model->newQuery()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $this->assertCanAccessWarehouse($merchantId, (int) $adjustment->warehouse_id);

        $hasWarehouseCode = $this->columnExists('warehouses', 'code');
        $warehouseCols = $hasWarehouseCode ? ['id', 'name', 'code'] : ['id', 'name'];
        $warehouse = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('id', $adjustment->warehouse_id)
            ->first($warehouseCols);

        $branches = $this->loadBranchesByWarehouseIds($merchantId, [(int) $adjustment->warehouse_id])
            ->get((int) $adjustment->warehouse_id, []);
        $primaryBranch = collect($branches)->firstWhere('is_primary', true) ?? ($branches[0] ?? null);

        $hasItemMeta = $this->columnExists('stock_adjustment_items', 'system_quantity');
        $itemCols = [
            'item.id', 'p.id as product_id', 'p.name as product_name', 'p.type as product_type',
            'pv.id as product_variant_id', 'pv.name as variant_name', 'pv.sku',
            'u.id as unit_id', 'u.name as unit_name', 'u.code as unit_code',
            'item.unit_quantity', 'item.conversion_rate', 'item.base_quantity',
            'item.unit_cost', 'item.notes',
        ];
        if ($hasItemMeta) {
            $itemCols[] = 'item.system_quantity';
            $itemCols[] = 'item.counted_quantity';
            $itemCols[] = 'item.batch_number';
            $itemCols[] = 'item.expiry_date';
        }

        $rawItems = DB::table('stock_adjustment_items as item')
            ->join('product_variants as pv', 'pv.id', '=', 'item.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('units as u', 'u.id', '=', 'item.unit_id')
            ->where('item.merchant_id', $merchantId)
            ->where('item.stock_adjustment_id', $adjustment->id)
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->select($itemCols)
            ->orderBy('item.id')
            ->get();

        // Batch-hydrate units & current stock agar Edit Draft 0 N+1 HTTP calls!
        $variantIds = $rawItems->pluck('product_variant_id')->unique()->values()->all();
        $unitsByVariant = $this->loadUnitsByVariantIds($merchantId, $variantIds, $canViewCost);
        $stocksByVariant = $variantIds !== []
            ? DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $adjustment->warehouse_id)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('quantity', 'product_variant_id')
            : collect();

        $items = $rawItems->map(function ($item) use ($unitsByVariant, $stocksByVariant, $canViewCost) {
            $item->can_view_cost = $canViewCost;
            $item->current_stock_quantity = (float) ($stocksByVariant[$item->product_variant_id] ?? 0);
            $item->units = $unitsByVariant->get((int) $item->product_variant_id, []);

            return $item;
        });

        // Actor names
        $userIds = array_values(array_unique(array_filter([
            $adjustment->created_by,
            $adjustment->posted_by,
            $adjustment->voided_by,
        ])));
        $userNames = ($userIds !== [] && $this->tableExists('users'))
            ? DB::table('users')->whereIn('id', $userIds)->pluck('name', 'id')
            : collect();

        // Total value impact (hanya jika can_view_cost)
        $totalValueImpact = null;
        if ($canViewCost) {
            if ($adjustment->status === 'posted' || $adjustment->status === 'voided') {
                $totalValueImpact = round((float) DB::table('stock_mutations')
                    ->where('merchant_id', $merchantId)
                    ->where('reference_type', 'stock_adjustment')
                    ->where('reference_id', $adjustment->id)
                    ->whereIn('mutation_type', ['stock_adjustment', 'opening_stock'])
                    ->sum('total_cost'), 2);
            } else {
                $totalValueImpact = round((float) $rawItems->sum(function ($it) {
                    $cost = $it->unit_cost !== null ? (float) $it->unit_cost : 0.0;

                    return (float) $it->unit_quantity * $cost;
                }), 2);
            }
        }

        return [
            'id' => $adjustment->id,
            'document_number' => $adjustment->document_number,
            'branch_id' => $primaryBranch['id'] ?? null,
            'branch_name' => $primaryBranch['name'] ?? null,
            'branches' => $branches,
            'warehouse_id' => $adjustment->warehouse_id,
            'warehouse_name' => $warehouse?->name,
            'warehouse_code' => $hasWarehouseCode ? ($warehouse?->code ?? null) : null,
            'warehouse_role' => $this->resolveWarehouseRole($branches),
            'adjustment_date' => $adjustment->adjustment_date,
            'reason' => $adjustment->reason,
            'adjustment_mode' => $adjustment->adjustment_mode ?? ($adjustment->reason === 'stock_opname' ? 'opname' : 'delta'),
            'status' => $adjustment->status,
            'notes' => $adjustment->notes,
            'can_view_cost' => $canViewCost,
            'total_value_impact' => $totalValueImpact,
            'created_by' => $adjustment->created_by,
            'created_by_name' => $adjustment->created_by ? ($userNames[$adjustment->created_by] ?? null) : null,
            'posted_at' => $adjustment->posted_at,
            'posted_by' => $adjustment->posted_by,
            'posted_by_name' => $adjustment->posted_by ? ($userNames[$adjustment->posted_by] ?? null) : null,
            'voided_at' => $adjustment->voided_at,
            'voided_by' => $adjustment->voided_by,
            'voided_by_name' => $adjustment->voided_by ? ($userNames[$adjustment->voided_by] ?? null) : null,
            'void_reason' => $adjustment->void_reason,
            'created_at' => $adjustment->created_at,
            'updated_at' => $adjustment->updated_at,
            'items' => $items,
        ];
    }

    public function create(array $data): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $reason = (string) $data['reason'];
        $this->assertOpeningStockPermission($reason, $canViewCost);

        $mode = (string) ($data['adjustment_mode'] ?? ($reason === 'stock_opname' ? 'opname' : 'delta'));

        return DB::transaction(function () use ($data, $merchantId, $reason, $mode, $canViewCost) {
            $this->assertWarehouse($data['warehouse_id'], $merchantId);

            $attrs = [
                'merchant_id' => $merchantId,
                'document_number' => $this->documentNumberService->nextStockAdjustmentNumber(),
                'warehouse_id' => $data['warehouse_id'],
                'adjustment_date' => $data['adjustment_date'],
                'reason' => $reason,
                'status' => 'draft',
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->guard('merchant')->id(),
                'updated_by' => auth()->guard('merchant')->id(),
            ];

            if ($this->columnExists('stock_adjustments', 'adjustment_mode')) {
                $attrs['adjustment_mode'] = $mode;
            }

            $adjustment = $this->model->newQuery()->create($attrs);

            $this->replaceItems($adjustment, $data['items'], $merchantId, $mode, $canViewCost);

            return $this->findForCurrentMerchant($adjustment->id);
        });
    }

    /**
     * Terbitkan dokumen Penyesuaian Stok bertipe Saldo Awal (`opening_stock`) dari hasil Import Produk Excel.
     * Queue-safe: tidak bergantung pada sesi HTTP `auth()` dan mematuhi DEC-07 (pengurutan deterministik).
     *
     * @param  list<array{
     *     product_variant_id: int,
     *     unit_id: int,
     *     unit_quantity: float,
     *     conversion_rate: float,
     *     unit_cost: float,
     *     batch_number?: ?string,
     *     expiry_date?: ?string,
     *     notes?: ?string
     * }>  $items
     * @return array{id: int, document_number: string, warehouse_id: int, warehouse_code: ?string, warehouse_name: string, status: string, items_count: int}
     */
    public function createOpeningStockFromImport(
        int $merchantId,
        int $warehouseId,
        string $adjustmentDate,
        array $items,
        ?int $actorUserId = null,
        ?string $notes = null,
        bool $autoPost = false,
    ): array {
        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'Item saldo awal tidak boleh kosong.']);
        }

        return DB::transaction(function () use ($merchantId, $warehouseId, $adjustmentDate, $items, $actorUserId, $notes, $autoPost): array {
            $hasWarehouseCode = $this->columnExists('warehouses', 'code');
            $warehouseCols = $hasWarehouseCode ? ['id', 'name', 'code'] : ['id', 'name'];
            $warehouse = DB::table('warehouses')
                ->where('id', $warehouseId)
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->first($warehouseCols);

            if (! $warehouse) {
                throw ValidationException::withMessages([
                    'warehouse_id' => 'Lokasi stok/gudang tidak aktif atau bukan milik merchant ini.',
                ]);
            }

            // DEC-07: Urutkan item secara deterministik (product_variant_id ASC) untuk mencegah deadlock row lock
            usort(
                $items,
                static fn (array $a, array $b): int => ((int) $a['product_variant_id']) <=> ((int) $b['product_variant_id'])
            );

            $attrs = [
                'merchant_id' => $merchantId,
                'document_number' => $this->documentNumberService->nextStockAdjustmentNumber(),
                'warehouse_id' => $warehouseId,
                'adjustment_date' => $adjustmentDate,
                'reason' => 'opening_stock',
                'status' => 'draft',
                'notes' => $notes,
                'created_by' => $actorUserId,
                'updated_by' => $actorUserId,
            ];

            if ($this->columnExists('stock_adjustments', 'adjustment_mode')) {
                $attrs['adjustment_mode'] = 'delta';
            }

            $adjustment = $this->model->newQuery()->create($attrs);

            $hasItemMeta = $this->columnExists('stock_adjustment_items', 'batch_number');
            $now = now();
            $rows = [];

            foreach ($items as $item) {
                $unitQty = round((float) $item['unit_quantity'], 4, PHP_ROUND_HALF_UP);
                $convRate = round((float) ($item['conversion_rate'] ?? 1), 6, PHP_ROUND_HALF_UP);
                if ($convRate <= 0) {
                    $convRate = 1.0;
                }
                $baseQty = round($unitQty * $convRate, 4, PHP_ROUND_HALF_UP);
                $unitCost = round(max(0.0, (float) ($item['unit_cost'] ?? 0)), 4, PHP_ROUND_HALF_UP);

                $row = [
                    'merchant_id' => $merchantId,
                    'stock_adjustment_id' => $adjustment->id,
                    'product_variant_id' => (int) $item['product_variant_id'],
                    'unit_id' => (int) $item['unit_id'],
                    'unit_quantity' => $unitQty,
                    'conversion_rate' => $convRate,
                    'base_quantity' => $baseQty,
                    'unit_cost' => $unitCost,
                    'notes' => $item['notes'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if ($hasItemMeta) {
                    $row['system_quantity'] = null;
                    $row['counted_quantity'] = null;
                    $row['batch_number'] = $item['batch_number'] ?? null;
                    $row['expiry_date'] = $item['expiry_date'] ?? null;
                }

                $rows[] = $row;
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('stock_adjustment_items')->insert($chunk);
            }

            if ($autoPost) {
                $persistedItems = DB::table('stock_adjustment_items')
                    ->where('merchant_id', $merchantId)
                    ->where('stock_adjustment_id', $adjustment->id)
                    ->orderBy('product_variant_id', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                $hasBatchTables = $this->hasBatchTables();
                $mutatedAt = $this->resolveEffectiveMutatedAt($adjustmentDate);

                foreach ($persistedItems as $persisted) {
                    $conversionRate = (float) $persisted->conversion_rate;
                    $baseQty = round((float) $persisted->base_quantity, 4, PHP_ROUND_HALF_UP);
                    $baseUnitCost = $persisted->unit_cost === null
                        ? null
                        : ((float) $persisted->unit_cost / ($conversionRate > 0 ? $conversionRate : 1.0));

                    $mutation = $this->stockService->recordMutation(
                        warehouseId: $warehouseId,
                        productVariantId: (int) $persisted->product_variant_id,
                        baseQuantity: $baseQty,
                        mutationType: 'opening_stock',
                        incomingUnitCost: $baseUnitCost,
                        referenceType: 'stock_adjustment',
                        referenceId: (int) $adjustment->id,
                        referenceNumber: (string) $adjustment->document_number,
                        notes: $persisted->notes ?: $notes,
                        mutatedAt: $mutatedAt,
                    );

                    if ($baseQty > 0 && $hasBatchTables && $hasItemMeta) {
                        $batchNumber = trim((string) ($persisted->batch_number ?? ''));
                        $expiryDate = $persisted->expiry_date
                            ? Carbon::parse((string) $persisted->expiry_date)->toDateString()
                            : null;

                        if ($batchNumber !== '' || $expiryDate !== null) {
                            app(StockBatchService::class)->addBatch(
                                warehouseId: $warehouseId,
                                productVariantId: (int) $persisted->product_variant_id,
                                batchNumber: $batchNumber !== '' ? $batchNumber : (string) $adjustment->document_number,
                                expiryDate: $expiryDate,
                                baseQuantity: $baseQty,
                                unitCost: (float) $mutation->unit_cost,
                                sourceType: 'stock_adjustment',
                                sourceId: (int) $adjustment->id,
                                notes: $persisted->notes ?: $notes,
                                stockMutationId: (int) $mutation->id,
                            );
                        }
                    }
                }

                $adjustment->status = 'posted';
                $adjustment->posted_at = now();
                $adjustment->posted_by = $actorUserId;
                $adjustment->updated_by = $actorUserId;
                $adjustment->save();
            }

            return [
                'id' => (int) $adjustment->id,
                'document_number' => (string) $adjustment->document_number,
                'warehouse_id' => $warehouseId,
                'warehouse_code' => $hasWarehouseCode ? ($warehouse->code ?? null) : null,
                'warehouse_name' => (string) $warehouse->name,
                'status' => (string) $adjustment->status,
                'items_count' => count($rows),
            ];
        });
    }

    public function update(int $id, array $data): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $reason = (string) $data['reason'];
        $this->assertOpeningStockPermission($reason, $canViewCost);

        $mode = (string) ($data['adjustment_mode'] ?? ($reason === 'stock_opname' ? 'opname' : 'delta'));

        return DB::transaction(function () use ($id, $data, $merchantId, $reason, $mode, $canViewCost) {
            $adjustment = $this->lockAdjustment($id, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $adjustment->warehouse_id);
            $this->assertDraft($adjustment);
            $this->assertWarehouse($data['warehouse_id'], $merchantId);

            $attrs = [
                'warehouse_id' => $data['warehouse_id'],
                'adjustment_date' => $data['adjustment_date'],
                'reason' => $reason,
                'notes' => $data['notes'] ?? null,
                'updated_by' => auth()->guard('merchant')->id(),
            ];

            if ($this->columnExists('stock_adjustments', 'adjustment_mode')) {
                $attrs['adjustment_mode'] = $mode;
            }

            $adjustment->fill($attrs)->save();

            DB::table('stock_adjustment_items')
                ->where('merchant_id', $merchantId)
                ->where('stock_adjustment_id', $adjustment->id)
                ->delete();
            $this->replaceItems($adjustment, $data['items'], $merchantId, $mode, $canViewCost);

            return $this->findForCurrentMerchant($adjustment->id);
        });
    }

    public function delete(int $id): void
    {
        $merchantId = $this->requireMerchant();
        DB::transaction(function () use ($id, $merchantId) {
            $adjustment = $this->lockAdjustment($id, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $adjustment->warehouse_id);
            $this->assertDraft($adjustment);
            $adjustment->delete();
        });
    }

    public function post(int $id): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();

        return DB::transaction(function () use ($id, $merchantId, $canViewCost) {
            $adjustment = $this->lockAdjustment($id, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $adjustment->warehouse_id);
            $this->assertDraft($adjustment);
            $this->assertOpeningStockPermission((string) $adjustment->reason, $canViewCost);

            $items = DB::table('stock_adjustment_items')
                ->where('merchant_id', $merchantId)
                ->where('stock_adjustment_id', $adjustment->id)
                ->orderBy('product_variant_id', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Dokumen penyesuaian harus memiliki minimal satu item.']);
            }

            $mode = $adjustment->adjustment_mode ?? ($adjustment->reason === 'stock_opname' ? 'opname' : 'delta');
            $hasItemMeta = $this->columnExists('stock_adjustment_items', 'system_quantity');
            $hasBatchTables = $this->hasBatchTables();
            $mutatedAt = $this->resolveEffectiveMutatedAt((string) $adjustment->adjustment_date);
            $postedCount = 0;

            foreach ($items as $item) {
                $conversionRate = (float) $item->conversion_rate;
                $baseQty = round((float) $item->base_quantity, 4);

                // Opsi A (Standar SAP/Odoo): pada mode Stock Opname, hitung ulang selisih terhadap stok aktual saat posting
                if ($mode === 'opname' && $hasItemMeta && $item->counted_quantity !== null) {
                    $currentStock = DB::table('warehouse_stocks')
                        ->where('merchant_id', $merchantId)
                        ->where('warehouse_id', $adjustment->warehouse_id)
                        ->where('product_variant_id', $item->product_variant_id)
                        ->lockForUpdate()
                        ->value('quantity');

                    $systemQtyNow = round((float) ($currentStock ?? 0), 4);
                    $countedBase = round((float) $item->counted_quantity * $conversionRate, 4);
                    $baseQty = round($countedBase - $systemQtyNow, 4);

                    if ($baseQty == 0.0) {
                        // Stok aktual saat posting sudah cocok dengan hasil hitung fisik; lewati mutasi nol
                        continue;
                    }

                    $unitQtyNow = $conversionRate > 0 ? round($baseQty / $conversionRate, 4) : $baseQty;
                    DB::table('stock_adjustment_items')
                        ->where('id', $item->id)
                        ->update([
                            'system_quantity' => $systemQtyNow,
                            'unit_quantity' => $unitQtyNow,
                            'base_quantity' => $baseQty,
                            'updated_at' => now(),
                        ]);
                }

                $baseUnitCost = $item->unit_cost === null
                    ? null
                    : ((float) $item->unit_cost / ($conversionRate > 0 ? $conversionRate : 1));

                $mutation = $this->stockService->recordMutation(
                    warehouseId: (int) $adjustment->warehouse_id,
                    productVariantId: (int) $item->product_variant_id,
                    baseQuantity: $baseQty,
                    mutationType: $adjustment->reason === 'opening_stock' ? 'opening_stock' : 'stock_adjustment',
                    incomingUnitCost: $baseQty > 0 ? $baseUnitCost : null,
                    referenceType: 'stock_adjustment',
                    referenceId: (int) $adjustment->id,
                    referenceNumber: $adjustment->document_number,
                    notes: $item->notes ?: $adjustment->notes,
                    mutatedAt: $mutatedAt,
                );

                // Integrasi Batch & Kedaluwarsa untuk penyesuaian masuk
                if ($baseQty > 0 && $hasBatchTables && $hasItemMeta) {
                    $batchNumber = trim((string) ($item->batch_number ?? ''));
                    $expiryDate = $item->expiry_date ? Carbon::parse($item->expiry_date)->toDateString() : null;

                    if ($batchNumber !== '' || $expiryDate !== null) {
                        app(StockBatchService::class)->addBatch(
                            warehouseId: (int) $adjustment->warehouse_id,
                            productVariantId: (int) $item->product_variant_id,
                            batchNumber: $batchNumber !== '' ? $batchNumber : $adjustment->document_number,
                            expiryDate: $expiryDate,
                            baseQuantity: $baseQty,
                            unitCost: (float) $mutation->unit_cost,
                            sourceType: 'stock_adjustment',
                            sourceId: (int) $adjustment->id,
                            notes: $item->notes ?: $adjustment->notes,
                            stockMutationId: (int) $mutation->id,
                        );
                    }
                }

                $postedCount++;
            }

            if ($postedCount === 0) {
                throw ValidationException::withMessages([
                    'items' => 'Seluruh item opname sudah cocok dengan stok aktual saat ini (selisih 0). Tidak ada mutasi yang perlu diposting.',
                ]);
            }

            $adjustment->status = 'posted';
            $adjustment->posted_at = now();
            $adjustment->posted_by = auth()->guard('merchant')->id();
            $adjustment->updated_by = auth()->guard('merchant')->id();
            $adjustment->save();

            return $this->findForCurrentMerchant($adjustment->id);
        });
    }

    public function void(int $id, string $reason): array
    {
        $merchantId = $this->requireMerchant();

        return DB::transaction(function () use ($id, $reason, $merchantId) {
            $adjustment = $this->lockAdjustment($id, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $adjustment->warehouse_id);

            if ($adjustment->status !== 'posted') {
                throw ValidationException::withMessages(['status' => 'Hanya penyesuaian berstatus posted yang dapat dibatalkan.']);
            }

            $mutations = DB::table('stock_mutations')
                ->where('merchant_id', $merchantId)
                ->where('reference_type', 'stock_adjustment')
                ->where('reference_id', $adjustment->id)
                ->whereIn('mutation_type', ['stock_adjustment', 'opening_stock'])
                ->orderBy('product_variant_id', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            if ($mutations->isEmpty()) {
                throw ValidationException::withMessages(['status' => 'Mutasi sumber tidak ditemukan; dokumen tidak dapat dibatalkan.']);
            }

            $hasBatchTables = $this->hasBatchTables();

            foreach ($mutations as $mutation) {
                $reverseQuantity = -((float) $mutation->quantity);
                $reversal = $this->stockService->recordMutation(
                    warehouseId: (int) $mutation->warehouse_id,
                    productVariantId: (int) $mutation->product_variant_id,
                    baseQuantity: $reverseQuantity,
                    mutationType: 'stock_adjustment_void',
                    incomingUnitCost: $reverseQuantity > 0 ? (float) $mutation->unit_cost : null,
                    referenceType: 'stock_adjustment',
                    referenceId: (int) $adjustment->id,
                    referenceNumber: $adjustment->document_number,
                    notes: $reason,
                    // [DEC-08] Pembalikan mutasi masuk wajib meneruskan unit_cost asli agar moving average pulih persis!
                    reversedUnitCost: $reverseQuantity < 0 ? (float) $mutation->unit_cost : null,
                );

                if ($hasBatchTables) {
                    $batchService = app(StockBatchService::class);
                    if ($reverseQuantity > 0) {
                        // Pembalikan mutasi keluar -> pulihkan batch asal yang terpotong FEFO
                        $batchService->restoreFromMutation(
                            sourceMutationId: (int) $mutation->id,
                            maxQuantity: abs($reverseQuantity),
                            reversalMutationId: (int) $reversal->id,
                        );
                    } else {
                        // Pembalikan mutasi masuk -> kurangi batch persis yang ditambahkan saat post
                        $batchService->reverseIncomingMutation(
                            sourceMutationId: (int) $mutation->id,
                            reversalMutationId: (int) $reversal->id,
                        );
                    }
                }
            }

            $adjustment->status = 'voided';
            $adjustment->voided_at = now();
            $adjustment->voided_by = auth()->guard('merchant')->id();
            $adjustment->void_reason = $reason;
            $adjustment->updated_by = auth()->guard('merchant')->id();
            $adjustment->save();

            return $this->findForCurrentMerchant($adjustment->id);
        });
    }

    public function streamExportCsv(Request $request): StreamedResponse
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $tz = $this->resolveMerchantTimezone();

        $branchFilterId = $request->input('filter.branch_id');
        $selectedBranchId = is_numeric($branchFilterId) ? (int) $branchFilterId : null;

        $baseQuery = $this->buildBaseQuery($merchantId, $accessibleBranchIds)->withCount('items');
        $query = QueryBuilder::for($baseQuery, $request)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId))
            ->allowedSorts(...$this->buildAllowedSorts())
            ->defaultSort('-adjustment_date')
            ->getEloquentBuilder();

        $filename = 'penyesuaian-stok-'.now($tz)->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query, $merchantId, $canViewCost, $selectedBranchId) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");

            $headers = [
                'No. Dokumen',
                'Tanggal',
                'Gudang',
                'Peran Lokasi',
                'Cabang',
                'Mode',
                'Alasan',
                'Status',
                'Jumlah Item',
                'Total Masuk (Base)',
                'Total Keluar (Base)',
            ];
            if ($canViewCost) {
                $headers[] = 'Dampak Nilai (IDR)';
            }
            $headers[] = 'Dibuat Oleh';
            $headers[] = 'Diposting Oleh';
            $headers[] = 'Catatan';
            fputcsv($out, $headers);

            $query->chunk(500, function (Collection $chunk) use ($out, $merchantId, $canViewCost, $selectedBranchId) {
                $this->hydrateListRows($chunk, $merchantId, $canViewCost, $selectedBranchId);

                foreach ($chunk as $row) {
                    $branchNames = collect($row->branches ?? [])->pluck('name')->implode('; ');
                    $csvRow = [
                        $this->csvSafe((string) $row->document_number),
                        $row->adjustment_date ? Carbon::parse($row->adjustment_date)->toDateString() : '',
                        $this->csvSafe((string) $row->warehouse_name),
                        $this->warehouseRoleLabel((string) ($row->warehouse_role ?? 'backroom')),
                        $this->csvSafe($branchNames ?: 'Gudang Pusat (DC)'),
                        ($row->adjustment_mode ?? 'delta') === 'opname' ? 'Stock Opname' : 'Koreksi (+/-)',
                        $this->reasonLabel((string) $row->reason),
                        strtoupper((string) $row->status),
                        (int) ($row->items_count ?? 0),
                        number_format((float) ($row->total_in_qty ?? 0), 4, '.', ''),
                        number_format((float) ($row->total_out_qty ?? 0), 4, '.', ''),
                    ];

                    if ($canViewCost) {
                        $csvRow[] = number_format((float) ($row->total_value_impact ?? 0), 2, '.', '');
                    }

                    $csvRow[] = $this->csvSafe((string) ($row->created_by_name ?? ''));
                    $csvRow[] = $this->csvSafe((string) ($row->posted_by_name ?? ''));
                    $csvRow[] = $this->csvSafe((string) ($row->notes ?? ''));
                    fputcsv($out, $csvRow);
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    // =========================================================================
    // Query Builders, Hydration & Item Persistence
    // =========================================================================

    private function buildBaseQuery(int $merchantId, ?array $accessibleBranchIds): Builder
    {
        $hasWarehouseCode = $this->columnExists('warehouses', 'code');
        $hasMode = $this->columnExists('stock_adjustments', 'adjustment_mode');
        $hasUsers = $this->tableExists('users');

        $selects = [
            'stock_adjustments.id',
            'stock_adjustments.document_number',
            'stock_adjustments.warehouse_id',
            'warehouses.name as warehouse_name',
            'stock_adjustments.adjustment_date',
            'stock_adjustments.reason',
            'stock_adjustments.status',
            'stock_adjustments.notes',
            'stock_adjustments.posted_at',
            'stock_adjustments.created_at',
        ];
        if ($hasWarehouseCode) {
            $selects[] = 'warehouses.code as warehouse_code';
        }
        if ($hasMode) {
            $selects[] = 'stock_adjustments.adjustment_mode';
        }

        $query = $this->model->newQuery()
            ->join('warehouses', function ($join) use ($merchantId) {
                $join->on('warehouses.id', '=', 'stock_adjustments.warehouse_id')
                    ->where('warehouses.merchant_id', '=', $merchantId);
            })
            ->where('stock_adjustments.merchant_id', $merchantId)
            ->whereNull('warehouses.deleted_at');

        if ($hasUsers) {
            $query->leftJoin('users as creator', 'creator.id', '=', 'stock_adjustments.created_by')
                ->leftJoin('users as poster', 'poster.id', '=', 'stock_adjustments.posted_by');
            $selects[] = 'creator.name as created_by_name';
            $selects[] = 'poster.name as posted_by_name';
        }

        $query->select($selects);

        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereExists(function ($sub) use ($merchantId, $accessibleBranchIds) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as ubw')
                        ->join('branches as ub', 'ub.id', '=', 'ubw.branch_id')
                        ->whereColumn('ubw.warehouse_id', 'stock_adjustments.warehouse_id')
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
    private function buildAllowedFilters(int $merchantId): array
    {
        return [
            AllowedFilter::callback('branch_id', function (Builder $query, mixed $value) use ($merchantId) {
                if (! is_numeric($value)) {
                    return;
                }
                $branchId = (int) $value;
                $query->whereExists(function ($sub) use ($merchantId, $branchId) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as filter_bw')
                        ->join('branches as filter_branch', 'filter_branch.id', '=', 'filter_bw.branch_id')
                        ->whereColumn('filter_bw.warehouse_id', 'stock_adjustments.warehouse_id')
                        ->where('filter_bw.merchant_id', $merchantId)
                        ->where('filter_bw.is_active', true)
                        ->where('filter_branch.merchant_id', $merchantId)
                        ->whereNull('filter_branch.deleted_at')
                        ->where('filter_branch.id', $branchId);
                });
            }),
            AllowedFilter::exact('warehouse_id', 'stock_adjustments.warehouse_id'),
            AllowedFilter::callback('warehouse_role', function (Builder $query, mixed $value) use ($merchantId) {
                $role = is_string($value) ? trim($value) : '';
                $hasIsPrimary = $this->columnExists('branch_warehouses', 'is_primary');
                if ($role === 'pos_primary' && $hasIsPrimary) {
                    $query->whereExists(function ($sub) use ($merchantId) {
                        $sub->selectRaw('1')
                            ->from('branch_warehouses as rbw')
                            ->join('branches as rb', 'rb.id', '=', 'rbw.branch_id')
                            ->whereColumn('rbw.warehouse_id', 'stock_adjustments.warehouse_id')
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
                            ->whereColumn('rbw.warehouse_id', 'stock_adjustments.warehouse_id')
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
                            ->whereColumn('rbw.warehouse_id', 'stock_adjustments.warehouse_id')
                            ->where('rbw.merchant_id', $merchantId)
                            ->where('rbw.is_active', true)
                            ->where('rb.merchant_id', $merchantId)
                            ->whereNull('rb.deleted_at');
                    });
                    if ($hasIsPrimary) {
                        $query->whereNotExists(function ($sub) use ($merchantId) {
                            $sub->selectRaw('1')
                                ->from('branch_warehouses as rbw2')
                                ->join('branches as rb2', 'rb2.id', '=', 'rbw2.branch_id')
                                ->whereColumn('rbw2.warehouse_id', 'stock_adjustments.warehouse_id')
                                ->where('rbw2.merchant_id', $merchantId)
                                ->where('rbw2.is_active', true)
                                ->where('rbw2.is_primary', true)
                                ->where('rb2.merchant_id', $merchantId)
                                ->whereNull('rb2.deleted_at');
                        });
                    }
                }
            }),
            AllowedFilter::exact('status', 'stock_adjustments.status'),
            AllowedFilter::exact('reason', 'stock_adjustments.reason'),
            AllowedFilter::callback('adjustment_mode', function (Builder $query, mixed $value) {
                if (is_string($value) && $value !== '' && $this->columnExists('stock_adjustments', 'adjustment_mode')) {
                    $query->where('stock_adjustments.adjustment_mode', $value);
                }
            }),
            AllowedFilter::callback('date_from', function (Builder $query, mixed $value) {
                if (is_string($value) && trim($value) !== '') {
                    $query->whereDate('stock_adjustments.adjustment_date', '>=', trim($value));
                }
            }),
            AllowedFilter::callback('date_to', function (Builder $query, mixed $value) {
                if (is_string($value) && trim($value) !== '') {
                    $query->whereDate('stock_adjustments.adjustment_date', '<=', trim($value));
                }
            }),
            AllowedFilter::callback('search', function (Builder $query, mixed $value) {
                $term = is_string($value) ? trim($value) : '';
                if ($term === '') {
                    return;
                }
                $likeOp = $this->likeOperator();
                $pattern = '%'.$this->escapeLike($term).'%';
                $query->where(function ($sub) use ($likeOp, $pattern) {
                    $sub->whereRaw("stock_adjustments.document_number {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("stock_adjustments.reason {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("stock_adjustments.notes {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("warehouses.name {$likeOp} ? ESCAPE '\\'", [$pattern]);
                });
            }),
        ];
    }

    /**
     * @return array<int, AllowedSort>
     */
    private function buildAllowedSorts(): array
    {
        return [
            AllowedSort::field('document_number', 'stock_adjustments.document_number'),
            AllowedSort::callback('adjustment_date', function (Builder $query, bool $descending) {
                $dir = $descending ? 'desc' : 'asc';
                $query->orderBy('stock_adjustments.adjustment_date', $dir)
                    ->orderBy('stock_adjustments.id', $dir);
            }),
            AllowedSort::field('warehouse_name', 'warehouses.name'),
            AllowedSort::field('reason', 'stock_adjustments.reason'),
            AllowedSort::field('status', 'stock_adjustments.status'),
            AllowedSort::field('created_at', 'stock_adjustments.created_at'),
        ];
    }

    private function hydrateListRows(Collection $rows, int $merchantId, bool $canViewCost, ?int $selectedBranchId): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $warehouseIds = $rows->pluck('warehouse_id')->unique()->values()->all();
        $adjustmentIds = $rows->pluck('id')->unique()->values()->all();

        $branchesByWarehouse = $this->loadBranchesByWarehouseIds($merchantId, $warehouseIds);

        $itemTotals = DB::table('stock_adjustment_items')
            ->where('merchant_id', $merchantId)
            ->whereIn('stock_adjustment_id', $adjustmentIds)
            ->groupBy('stock_adjustment_id')
            ->selectRaw('
                stock_adjustment_id,
                COALESCE(SUM(CASE WHEN base_quantity > 0 THEN base_quantity ELSE 0 END), 0) as total_in_qty,
                COALESCE(SUM(CASE WHEN base_quantity < 0 THEN ABS(base_quantity) ELSE 0 END), 0) as total_out_qty,
                COALESCE(SUM(CASE WHEN unit_cost IS NOT NULL THEN unit_quantity * unit_cost ELSE 0 END), 0) as draft_value
            ')
            ->get()
            ->keyBy('stock_adjustment_id');

        $postedValues = $canViewCost
            ? DB::table('stock_mutations')
                ->where('merchant_id', $merchantId)
                ->where('reference_type', 'stock_adjustment')
                ->whereIn('mutation_type', ['stock_adjustment', 'opening_stock'])
                ->whereIn('reference_id', $adjustmentIds)
                ->groupBy('reference_id')
                ->selectRaw('reference_id, COALESCE(SUM(total_cost), 0) as posted_value')
                ->pluck('posted_value', 'reference_id')
            : collect();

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

            $totals = $itemTotals->get($row->id);
            $row->branches = $branches;
            $row->branch_id = $primaryBranch['id'] ?? null;
            $row->branch_name = $primaryBranch['name'] ?? null;
            $row->warehouse_role = $this->resolveWarehouseRole($branches);
            $row->total_in_qty = (float) ($totals->total_in_qty ?? 0);
            $row->total_out_qty = (float) ($totals->total_out_qty ?? 0);
            $row->can_view_cost = $canViewCost;

            if ($canViewCost) {
                $row->total_value_impact = $postedValues->has($row->id)
                    ? (float) $postedValues->get($row->id)
                    : (float) ($totals->draft_value ?? 0);
            } else {
                $row->total_value_impact = null;
            }
        }
    }

    private function hydrateProductOptions(
        Collection $variants,
        int $merchantId,
        int $warehouseId,
        bool $canViewCost,
    ): array {
        $variantIds = $variants->pluck('product_variant_id')->all();
        $unitsByVariant = $this->loadUnitsByVariantIds($merchantId, $variantIds, $canViewCost);

        $stocksByVariant = DB::table('warehouse_stocks')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_variant_id', $variantIds)
            ->get(['product_variant_id', 'quantity', 'avg_cost'])
            ->keyBy('product_variant_id');

        return $variants->map(function ($variant) use ($unitsByVariant, $stocksByVariant, $canViewCost) {
            $stockRow = $stocksByVariant->get($variant->product_variant_id);

            return [
                'product_variant_id' => (int) $variant->product_variant_id,
                'product_id' => (int) ($variant->product_id ?? 0),
                'product_name' => $variant->product_name,
                'product_type' => $variant->product_type ?? 'product',
                'variant_name' => $variant->variant_name,
                'sku' => $variant->sku,
                'label' => $variant->product_name
                    .($variant->variant_name ? ' / '.$variant->variant_name : '')
                    .' · '.$variant->sku,
                'stock_quantity' => round((float) ($stockRow->quantity ?? 0), 4),
                'avg_cost' => $canViewCost ? round((float) ($stockRow->avg_cost ?? 0), 4) : null,
                'can_view_cost' => $canViewCost,
                'units' => $unitsByVariant->get((int) $variant->product_variant_id, []),
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, int>  $variantIds
     * @return Collection<int, array<int, array<string, mixed>>>
     */
    private function loadUnitsByVariantIds(int $merchantId, array $variantIds, bool $canViewCost): Collection
    {
        if ($variantIds === []) {
            return collect();
        }

        $hasPucTable = $this->tableExists('product_unit_conversions');

        $query = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('product_variant_units as pvu', 'pvu.product_variant_id', '=', 'pv.id')
            ->join('units as u', 'u.id', '=', 'pvu.unit_id');

        if ($hasPucTable) {
            $query->leftJoin('product_unit_conversions as puc', function ($join) use ($merchantId) {
                $join->on('puc.product_id', '=', 'p.id')
                    ->on('puc.unit_id', '=', 'pvu.unit_id')
                    ->where('puc.merchant_id', '=', $merchantId);
            });
        }

        $selects = [
            'pv.id as product_variant_id',
            'u.id as unit_id',
            'u.name as unit_name',
            'u.code as unit_code',
            'pvu.cost as unit_cost',
            $hasPucTable
                ? DB::raw('COALESCE(puc.conversion_value, pvu.conversion_value) as conversion_rate')
                : 'pvu.conversion_value as conversion_rate',
            $hasPucTable
                ? DB::raw('COALESCE(puc.is_base, pvu.is_base) as is_base')
                : 'pvu.is_base as is_base',
        ];

        return $query
            ->whereIn('pv.id', $variantIds)
            ->where('p.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->where('pvu.merchant_id', $merchantId)
            ->where(function ($builder) use ($merchantId) {
                $builder->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
            })
            ->where('pvu.is_active', true)
            ->where('u.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('u.deleted_at')
            ->select($selects)
            ->orderByDesc($hasPucTable ? DB::raw('COALESCE(puc.is_base, pvu.is_base)') : 'pvu.is_base')
            ->orderBy('u.name')
            ->get()
            ->groupBy('product_variant_id')
            ->map(fn (Collection $units) => $units->map(fn ($unit) => [
                'unit_id' => (int) $unit->unit_id,
                'unit_name' => $unit->unit_name,
                'unit_code' => $unit->unit_code,
                'conversion_rate' => round((float) $unit->conversion_rate, 6),
                'is_base' => (bool) $unit->is_base,
                'unit_cost' => $canViewCost && $unit->unit_cost !== null ? round((float) $unit->unit_cost, 4) : null,
            ])->values()->all());
    }

    private function replaceItems(
        StockAdjustment $adjustment,
        array $items,
        int $merchantId,
        string $mode,
        bool $canViewCost,
    ): void {
        $now = now();
        $rows = [];
        $hasPucTable = $this->tableExists('product_unit_conversions');
        $hasItemMeta = $this->columnExists('stock_adjustment_items', 'system_quantity');

        // Batch-load stok sistem untuk semua variant di gudang ini
        $variantIds = array_values(array_unique(array_map(fn ($it) => (int) $it['product_variant_id'], $items)));
        $stocksByVariant = DB::table('warehouse_stocks')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $adjustment->warehouse_id)
            ->whereIn('product_variant_id', $variantIds)
            ->pluck('quantity', 'product_variant_id');

        foreach ($items as $index => $item) {
            $variantId = (int) $item['product_variant_id'];
            $hasStockRecord = $stocksByVariant->has($variantId);

            if (
                in_array($adjustment->reason, StoreStockAdjustmentRequest::DECREASE_ONLY_REASONS, true)
                && ! $hasStockRecord
            ) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_variant_id" => 'Produk ini belum memiliki stok pada gudang yang dipilih.',
                ]);
            }

            $unitQuery = DB::table('product_variant_units as pvu')
                ->join('product_variants as pv', 'pv.id', '=', 'pvu.product_variant_id')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->join('units as u', 'u.id', '=', 'pvu.unit_id');

            if ($hasPucTable) {
                $unitQuery->leftJoin('product_unit_conversions as puc', function ($join) use ($merchantId) {
                    $join->on('puc.product_id', '=', 'p.id')
                        ->on('puc.unit_id', '=', 'pvu.unit_id')
                        ->where('puc.merchant_id', '=', $merchantId);
                });
            }

            $variantUnit = $unitQuery
                ->where('pvu.merchant_id', $merchantId)
                ->where('pvu.product_variant_id', $variantId)
                ->where('pvu.unit_id', $item['unit_id'])
                ->where('pv.merchant_id', $merchantId)
                ->where('p.merchant_id', $merchantId)
                ->where(function ($query) use ($merchantId) {
                    $query->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
                })
                ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
                ->where('p.track_stock', true)
                ->where('p.is_active', true)
                ->where('pv.is_active', true)
                ->where('pvu.is_active', true)
                ->where('u.is_active', true)
                ->whereNull('p.deleted_at')
                ->whereNull('pv.deleted_at')
                ->whereNull('pvu.deleted_at')
                ->whereNull('u.deleted_at')
                ->first([
                    $hasPucTable
                        ? DB::raw('COALESCE(puc.conversion_value, pvu.conversion_value) as conversion_value')
                        : 'pvu.conversion_value as conversion_value',
                ]);

            if (! $variantUnit || (float) $variantUnit->conversion_value <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_id" => 'Satuan tidak tersedia untuk varian produk yang dipilih.',
                ]);
            }

            $conversionRate = (float) $variantUnit->conversion_value;
            $systemQty = round((float) ($stocksByVariant[$variantId] ?? 0), 4);
            $countedQty = null;

            if ($mode === 'opname' && isset($item['counted_quantity']) && is_numeric($item['counted_quantity'])) {
                $countedQty = round((float) $item['counted_quantity'], 4);
                $countedBase = round($countedQty * $conversionRate, 4);
                $baseQuantity = round($countedBase - $systemQty, 4);
                $unitQuantity = round($baseQuantity / $conversionRate, 4);

                if ($baseQuantity == 0.0) {
                    throw ValidationException::withMessages([
                        "items.{$index}.counted_quantity" => 'Stok fisik sama dengan stok sistem (selisih nol). Hapus item yang tidak memiliki selisih.',
                    ]);
                }
            } else {
                $unitQuantity = round((float) $item['unit_quantity'], 4);
                $baseQuantity = round($unitQuantity * $conversionRate, 4);

                if ($baseQuantity == 0.0) {
                    throw ValidationException::withMessages([
                        "items.{$index}.unit_quantity" => 'Jumlah setelah konversi ke satuan dasar tidak boleh nol.',
                    ]);
                }
            }

            // Validasi arah alasan vs tanda baseQuantity (server-side guardrail meski dipanggil langsung via service)
            if (in_array($adjustment->reason, StoreStockAdjustmentRequest::DECREASE_ONLY_REASONS, true) && $baseQuantity >= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_quantity" => 'Untuk alasan rusak, kedaluwarsa, atau hilang, jumlah wajib bernilai negatif.',
                ]);
            }
            if (in_array($adjustment->reason, StoreStockAdjustmentRequest::INCREASE_ONLY_REASONS, true) && $baseQuantity <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_quantity" => 'Untuk alasan saldo awal atau ditemukan, jumlah wajib bernilai positif.',
                ]);
            }

            // Proteksi HPP: user tanpa canViewCost tidak boleh menyuntikkan unit_cost manual
            $unitCost = $canViewCost && isset($item['unit_cost']) && $item['unit_cost'] !== ''
                ? round((float) $item['unit_cost'], 4)
                : null;

            $row = [
                'merchant_id' => $merchantId,
                'stock_adjustment_id' => $adjustment->id,
                'product_variant_id' => $variantId,
                'unit_id' => $item['unit_id'],
                'unit_quantity' => $unitQuantity,
                'conversion_rate' => $conversionRate,
                'base_quantity' => $baseQuantity,
                'unit_cost' => $unitCost,
                'notes' => $item['notes'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($hasItemMeta) {
                $row['system_quantity'] = $systemQty;
                $row['counted_quantity'] = $countedQty;
                $row['batch_number'] = isset($item['batch_number']) && trim((string) $item['batch_number']) !== ''
                    ? trim((string) $item['batch_number'])
                    : null;
                $row['expiry_date'] = isset($item['expiry_date']) && trim((string) $item['expiry_date']) !== ''
                    ? trim((string) $item['expiry_date'])
                    : null;
            }

            $rows[] = $row;
        }

        DB::table('stock_adjustment_items')->insert($rows);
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

        $hasCode = $this->columnExists('branches', 'code');
        $hasPrimary = $this->columnExists('branch_warehouses', 'is_primary');

        $selects = ['bw.warehouse_id', 'b.id', 'b.name'];
        if ($hasCode) {
            $selects[] = 'b.code';
        }
        if ($hasPrimary) {
            $selects[] = 'bw.is_primary';
        }

        $query = DB::table('branch_warehouses as bw')
            ->join('branches as b', 'b.id', '=', 'bw.branch_id')
            ->where('bw.merchant_id', $merchantId)
            ->where('bw.is_active', true)
            ->where('b.merchant_id', $merchantId)
            ->whereNull('b.deleted_at')
            ->whereIn('bw.warehouse_id', $warehouseIds);

        if ($hasPrimary) {
            $query->orderByDesc('bw.is_primary');
        }

        return $query
            ->orderBy('b.name')
            ->get($selects)
            ->groupBy('warehouse_id')
            ->map(fn (Collection $items) => $items->map(fn ($b) => [
                'id' => (int) $b->id,
                'name' => $b->name,
                'code' => $hasCode ? (string) ($b->code ?? '') : '',
                'is_primary' => $hasPrimary ? (bool) $b->is_primary : false,
            ])->values()->all());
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
    // Security, Isolation, Timezone & Helpers
    // =========================================================================

    private function assertWarehouse(int|string $warehouseId, int $merchantId): void
    {
        $exists = DB::table('warehouses')
            ->where('id', $warehouseId)
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages(['warehouse_id' => 'Gudang tidak aktif atau bukan bagian dari merchant ini.']);
        }

        $this->assertCanAccessWarehouse($merchantId, (int) $warehouseId);
    }

    private function assertOpeningStockPermission(string $reason, bool $canViewCost): void
    {
        if ($reason === 'opening_stock' && ! $canViewCost) {
            abort(403, 'Hanya Owner atau user dengan izin Laporan Stok (inventory.report) yang dapat membuat atau memposting Saldo Awal.');
        }
    }

    private function resolveEffectiveMutatedAt(string $adjustmentDate): Carbon
    {
        $tz = $this->resolveMerchantTimezone();
        $docDate = Carbon::parse($adjustmentDate)->toDateString();
        $todayLocal = now($tz)->toDateString();

        // Untuk dokumen bertanggal hari ini, gunakan timestamp aktual (now) agar kronologi Kartu Stok sejajar dengan transaksi POS hari ini
        if ($docDate === $todayLocal) {
            return now();
        }

        return Carbon::createFromFormat('Y-m-d', $docDate, $tz)->endOfDay()->utc();
    }

    private function resolveMerchantTimezone(): string
    {
        $tz = MerchantContext::get()?->timezone;
        if (is_string($tz) && $tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
            return $tz;
        }

        return 'Asia/Jakarta';
    }

    private function lockAdjustment(int $id, int $merchantId): StockAdjustment
    {
        return $this->model->newQuery()
            ->where('merchant_id', $merchantId)
            ->lockForUpdate()
            ->findOrFail($id);
    }

    private function assertDraft(StockAdjustment $adjustment): void
    {
        if ($adjustment->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Dokumen hanya dapat diubah saat berstatus draft.']);
        }
    }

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

        if (! $this->tableExists('user_branches')) {
            return [];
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

    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'pgsql') {
            return true;
        }

        return Schema::hasTable($table);
    }

    private function columnExists(string $table, string $column): bool
    {
        if (DB::getDriverName() === 'pgsql') {
            return true;
        }

        return Schema::hasTable($table) && Schema::hasColumn($table, $column);
    }

    private function hasBatchTables(): bool
    {
        if (DB::getDriverName() === 'pgsql') {
            return true;
        }

        return Schema::hasTable('stock_batches') && Schema::hasTable('stock_mutation_batches');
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

    private function reasonLabel(string $reason): string
    {
        return match ($reason) {
            'stock_opname' => 'Stock Opname',
            'damaged' => 'Rusak',
            'expired' => 'Kedaluwarsa',
            'lost' => 'Hilang',
            'found' => 'Ditemukan',
            'correction' => 'Koreksi Stok',
            'opening_stock' => 'Saldo Awal',
            default => 'Lainnya',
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
