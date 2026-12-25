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
use Modules\Core\Support\Quantity;
use Modules\Core\Support\ServerSideTable;
use Modules\ExtPurchaseRequest\Services\PurchaseRequestService;
use Modules\Inventory\Enums\StockRequestStatus;
use Modules\Inventory\Models\StockRequest;
use Modules\Inventory\Models\StockTransfer;
use Modules\Inventory\Support\UserWarehouseAccess;
use Modules\Purchase\Services\PurchaseSettingsResolver;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockRequestService
{
    public function __construct(
        protected DocumentNumberService $documentNumberService,
        protected StockTransferService $stockTransferService,
        protected ?UserWarehouseAccess $warehouseAccess = null,
        protected ?InventorySettingsResolver $settingsResolver = null,
    ) {
        $this->warehouseAccess ??= app(UserWarehouseAccess::class);
        $this->settingsResolver ??= app(InventorySettingsResolver::class);
    }

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $config = new DataTableConfig(
            allowedFields: [
                'id', 'document_number', 'branch_id', 'branch_name',
                'destination_warehouse_id', 'destination_warehouse_name',
                'source_warehouse_id', 'source_warehouse_name',
                'request_date', 'expected_date', 'status',
                'items_count', 'notes', 'created_at',
            ],
            allowedFilters: $this->buildAllowedFilters($merchantId),
            allowedSorts: [
                AllowedSort::field('id', 'stock_requests.id'),
                AllowedSort::field('document_number', 'stock_requests.document_number'),
                AllowedSort::field('request_date', 'stock_requests.request_date'),
                AllowedSort::field('expected_date', 'stock_requests.expected_date'),
                AllowedSort::field('status', 'stock_requests.status'),
                AllowedSort::field('created_at', 'stock_requests.created_at'),
            ],
            searchableColumns: ['stock_requests.document_number', 'stock_requests.notes', 'b.name', 'dw.name', 'sw.name'],
            defaultSort: '-stock_requests.id',
            withCount: ['items'],
        );

        $query = $this->buildBaseQuery($merchantId, $accessibleBranchIds);

        $rawSearch = trim((string) $request->query('search', ''));
        if ($rawSearch !== '') {
            $likeOp = $this->likeOperator();
            $pattern = '%'.$this->escapeLike($rawSearch).'%';
            $query->where(function (Builder $q) use ($likeOp, $pattern) {
                $q->whereRaw("stock_requests.document_number {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("COALESCE(stock_requests.notes, '') {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("b.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("dw.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("COALESCE(sw.name, '') {$likeOp} ? ESCAPE '\\'", [$pattern]);
            });
        }

        $paginator = ServerSideTable::paginate($query, $config, $request);

        $this->hydrateListProgress($paginator->getCollection(), $merchantId);

        return $paginator;
    }

    public function getSummary(Request $request): array
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $baseQuery = $this->buildBaseQuery($merchantId, $accessibleBranchIds);
        $filtered = QueryBuilder::for($baseQuery, $request)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId))
            ->getEloquentBuilder();

        $search = trim((string) ($request->input('filter.search') ?? $request->query('search', '')));
        if ($search !== '') {
            $likeOp = $this->likeOperator();
            $pattern = '%'.$this->escapeLike($search).'%';
            $filtered->where(function (Builder $q) use ($likeOp, $pattern) {
                $q->whereRaw("stock_requests.document_number {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("COALESCE(stock_requests.notes, '') {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("b.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("dw.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("COALESCE(sw.name, '') {$likeOp} ? ESCAPE '\\'", [$pattern]);
            });
        }

        $counts = (clone $filtered)
            ->reorder()
            ->select([])
            ->selectRaw("
                COUNT(*) as total_count,
                COALESCE(SUM(CASE WHEN stock_requests.status = 'draft' THEN 1 ELSE 0 END), 0) as draft_count,
                COALESCE(SUM(CASE WHEN stock_requests.status = 'submitted' THEN 1 ELSE 0 END), 0) as submitted_count,
                COALESCE(SUM(CASE WHEN stock_requests.status IN ('approved', 'partial_transferred') THEN 1 ELSE 0 END), 0) as in_progress_count,
                COALESCE(SUM(CASE WHEN stock_requests.status = 'transferred' THEN 1 ELSE 0 END), 0) as completed_count,
                COALESCE(SUM(CASE WHEN stock_requests.status IN ('rejected', 'cancelled') THEN 1 ELSE 0 END), 0) as closed_count
            ")
            ->first();

        return [
            'total_count' => (int) ($counts->total_count ?? 0),
            'draft_count' => (int) ($counts->draft_count ?? 0),
            'submitted_count' => (int) ($counts->submitted_count ?? 0),
            'in_progress_count' => (int) ($counts->in_progress_count ?? 0),
            'completed_count' => (int) ($counts->completed_count ?? 0),
            'closed_count' => (int) ($counts->closed_count ?? 0),
        ];
    }

    public function streamExportCsv(Request $request): StreamedResponse
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $tz = $this->resolveMerchantTimezone();

        $baseQuery = $this->buildBaseQuery($merchantId, $accessibleBranchIds)->withCount('items');
        $query = QueryBuilder::for($baseQuery, $request)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId))
            ->allowedSorts(
                AllowedSort::field('id', 'stock_requests.id'),
                AllowedSort::field('document_number', 'stock_requests.document_number'),
                AllowedSort::field('request_date', 'stock_requests.request_date'),
                AllowedSort::field('expected_date', 'stock_requests.expected_date'),
                AllowedSort::field('status', 'stock_requests.status'),
                AllowedSort::field('created_at', 'stock_requests.created_at'),
            )
            ->defaultSort('-stock_requests.id')
            ->getEloquentBuilder();

        $search = trim((string) ($request->input('filter.search') ?? $request->query('search', '')));
        if ($search !== '') {
            $likeOp = $this->likeOperator();
            $pattern = '%'.$this->escapeLike($search).'%';
            $query->where(function (Builder $q) use ($likeOp, $pattern) {
                $q->whereRaw("stock_requests.document_number {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("COALESCE(stock_requests.notes, '') {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("b.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("dw.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("COALESCE(sw.name, '') {$likeOp} ? ESCAPE '\\'", [$pattern]);
            });
        }

        $filename = 'permintaan-stok-'.now($tz)->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'No. Dokumen',
                'Tanggal Permintaan',
                'Target Butuh',
                'Cabang Peminta',
                'Gudang Tujuan',
                'Gudang Penyedia',
                'Jumlah Item',
                'Status',
                'Catatan',
            ]);

            $query->chunk(500, function (Collection $chunk) use ($out) {
                foreach ($chunk as $row) {
                    $statusVal = $row->status instanceof StockRequestStatus ? $row->status->value : (string) $row->status;
                    fputcsv($out, [
                        $this->csvSafe((string) $row->document_number),
                        $row->request_date ? Carbon::parse($row->request_date)->toDateString() : '',
                        $row->expected_date ? Carbon::parse($row->expected_date)->toDateString() : '',
                        $this->csvSafe((string) ($row->branch_name ?? '')),
                        $this->csvSafe((string) ($row->destination_warehouse_name ?? '')),
                        $this->csvSafe((string) ($row->source_warehouse_name ?: 'Gudang Pusat / Ditentukan Nanti')),
                        (int) ($row->items_count ?? 0),
                        $this->statusLabel($statusVal),
                        $this->csvSafe((string) ($row->notes ?? '')),
                    ]);
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function findForCurrentMerchant(int $id): StockRequest
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $model = StockRequest::query()
            ->where('merchant_id', $merchantId)
            ->with([
                'branch:id,name,code',
                'destinationWarehouse',
                'sourceWarehouse',
                'items.productVariant.product',
                'items.unit',
                'creator:id,name',
                'submitter:id,name',
                'approver:id,name',
                'rejecter:id,name',
                'canceller:id,name',
                'transfers:id,stock_request_id,document_number,status,transfer_date,from_warehouse_id,to_warehouse_id',
            ])
            ->findOrFail($id);

        $this->assertRequestAccessible($model, $accessibleBranchIds, $merchantId);
        $this->hydrateDetailAttributes($model, $merchantId);

        return $model;
    }

    public function getOptions(): array
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $hasWarehouseType = $this->columnExists('warehouses', 'type');
        $hasWarehouseCode = $this->columnExists('warehouses', 'code');
        $hasBranchCode = $this->columnExists('branches', 'code');
        $hasPrimaryCol = $this->columnExists('branch_warehouses', 'is_primary');

        $branchQuery = DB::table('branches')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name');

        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $branchQuery->whereRaw('1 = 0');
            } else {
                $branchQuery->whereIn('id', $accessibleBranchIds);
            }
        }

        $branchCols = $hasBranchCode ? ['id', 'name', 'code'] : ['id', 'name'];
        $branches = $branchQuery->get($branchCols);

        $bwQuery = DB::table('branch_warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true);

        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $bwQuery->whereRaw('1 = 0');
            } else {
                $bwQuery->whereIn('branch_id', $accessibleBranchIds);
            }
        }

        $bwCols = $hasPrimaryCol ? ['branch_id', 'warehouse_id', 'is_primary'] : ['branch_id', 'warehouse_id'];
        $branchWarehouses = $bwQuery->get($bwCols);

        $primaryWarehouseIds = $branchWarehouses
            ->filter(fn ($bw) => (bool) ($bw->is_primary ?? false))
            ->pluck('warehouse_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $hasSystemOutletCol = $this->columnExists('warehouses', 'is_system_outlet');
        $warehouseCols = ['id', 'name'];
        if ($hasWarehouseCode) {
            $warehouseCols[] = 'code';
        }
        if ($hasWarehouseType) {
            $warehouseCols[] = 'type';
        }
        if ($hasSystemOutletCol) {
            $warehouseCols[] = 'is_system_outlet';
        }

        // Semua gudang aktif merchant tetap tersedia untuk opsi gudang penyedia (pusat / DC / backroom)
        $allWarehouses = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get($warehouseCols)
            ->map(function ($w) use ($primaryWarehouseIds, $hasSystemOutletCol) {
                $type = $w->type ?? 'storage';
                $isSystemOutlet = $hasSystemOutletCol ? (bool) ($w->is_system_outlet ?? false) : false;
                $role = match (true) {
                    $type === 'distribution_center' => 'distribution_center',
                    $primaryWarehouseIds->has((int) $w->id) => 'pos_primary',
                    default => 'backroom',
                };

                return [
                    'id' => (int) $w->id,
                    'name' => $w->name,
                    'code' => $w->code ?? null,
                    'type' => $type,
                    'is_system_outlet' => $isSystemOutlet,
                    'role' => $role,
                    'role_label' => $this->warehouseRoleLabel($role),
                ];
            })
            ->values();

        // Untuk gudang tujuan, user cabang dibatasi ke gudang yang terhubung ke cabangnya;
        // fallback penuh hanya jika unrestricted ($accessibleBranchIds === null)
        $allowedDestWarehouseIds = $branchWarehouses->pluck('warehouse_id')->map(fn ($id) => (int) $id)->unique();
        $destinationWarehouses = $accessibleBranchIds === null
            ? $allWarehouses
            : $allWarehouses->filter(fn ($w) => $allowedDestWarehouseIds->contains($w['id']))->values();

        return [
            'warehouses' => $destinationWarehouses,
            'source_warehouses' => $allWarehouses,
            'accessible_source_warehouse_ids' => $this->warehouseAccess->accessibleWarehouseIds($merchantId),
            'has_physical_warehouses' => $allWarehouses->contains(fn (array $w) => ! $w['is_system_outlet']),
            'branches' => $branches,
            'branch_warehouses' => $branchWarehouses,
            'features' => [
                'can_convert_to_purchase_request' => $this->isPurchaseRequestIntegrationEnabled(),
                'can_view_cost' => $this->canViewCost(),
            ],
        ];
    }

    public function searchProductOptions(array $filters = []): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();

        $search = trim((string) ($filters['search'] ?? ''));
        $destinationWarehouseId = isset($filters['destination_warehouse_id']) && $filters['destination_warehouse_id'] !== ''
            ? (int) $filters['destination_warehouse_id'] : null;
        $sourceWarehouseId = isset($filters['source_warehouse_id']) && $filters['source_warehouse_id'] !== ''
            ? (int) $filters['source_warehouse_id'] : null;
        $branchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id'] : null;
        $perPage = min(max((int) ($filters['per_page'] ?? 30), 1), 50);

        if ($branchId !== null) {
            $this->assertCanAccessBranch($merchantId, $branchId);
        }
        if ($destinationWarehouseId !== null) {
            $this->assertCanAccessWarehouse($merchantId, $destinationWarehouseId);
        }

        $excludeVariantIds = collect($filters['exclude_variant_ids'] ?? [])
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->all();

        $hasPucTable = $this->tableExists('product_unit_conversions');
        $hasBarcode = $this->columnExists('product_variant_units', 'barcode');

        $query = DB::table('products as p')
            ->join('product_variants as pv', 'pv.product_id', '=', 'p.id')
            ->where('p.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
            ->where('p.track_stock', true)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->whereNull('p.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereExists(function ($unitQuery) use ($merchantId) {
                $unitQuery->selectRaw('1')
                    ->from('product_variant_units as pvu')
                    ->join('units as u', 'u.id', '=', 'pvu.unit_id')
                    ->whereColumn('pvu.product_variant_id', 'pv.id')
                    ->where('pvu.merchant_id', $merchantId)
                    ->where('pvu.is_active', true)
                    ->whereNull('pvu.deleted_at')
                    ->where(function ($builder) use ($merchantId) {
                        $builder->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
                    })
                    ->where('u.is_active', true)
                    ->whereNull('u.deleted_at');
            });

        if ($excludeVariantIds !== []) {
            $query->whereNotIn('pv.id', $excludeVariantIds);
        }

        if ($search !== '') {
            $likeOp = $this->likeOperator();
            $pattern = '%'.$this->escapeLike($search).'%';
            $query->where(function ($builder) use ($likeOp, $pattern, $merchantId, $hasBarcode) {
                $builder->whereRaw("p.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("COALESCE(pv.name, '') {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("pv.sku {$likeOp} ? ESCAPE '\\'", [$pattern]);

                if ($hasBarcode) {
                    $builder->orWhereExists(function ($bSub) use ($likeOp, $pattern, $merchantId) {
                        $bSub->selectRaw('1')
                            ->from('product_variant_units as pvu_bc')
                            ->whereColumn('pvu_bc.product_variant_id', 'pv.id')
                            ->where('pvu_bc.merchant_id', $merchantId)
                            ->whereNull('pvu_bc.deleted_at')
                            ->whereRaw("pvu_bc.barcode {$likeOp} ? ESCAPE '\\'", [$pattern]);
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
                'p.can_be_sold',
            ])
            ->orderBy('p.name')
            ->orderBy('pv.name')
            ->limit($perPage)
            ->get();

        if ($variants->isEmpty()) {
            return [];
        }

        $variantIds = $variants->pluck('product_variant_id')->all();
        $unitsByVariant = $this->loadUnitsByVariantIds($merchantId, $variantIds, $hasPucTable);

        $destinationStocks = $destinationWarehouseId
            ? DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $destinationWarehouseId)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('quantity', 'product_variant_id')
            : collect();

        $sourceStocks = $sourceWarehouseId
            ? DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $sourceWarehouseId)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('quantity', 'product_variant_id')
            : collect();

        return $variants->map(function ($variant) use ($unitsByVariant, $destinationStocks, $sourceStocks, $sourceWarehouseId, $canViewCost) {
            $units = ($unitsByVariant->get($variant->product_variant_id) ?? collect())->map(fn ($u) => [
                'unit_id' => (int) $u->unit_id,
                'unit_name' => $u->unit_name,
                'unit_code' => $u->unit_code,
                'conversion_rate' => (float) $u->conversion_rate,
                'is_base' => (bool) $u->is_base,
                'unit_cost' => $canViewCost && $u->unit_cost !== null ? (float) $u->unit_cost : null,
            ])->values()->all();

            $destStock = (float) ($destinationStocks->get($variant->product_variant_id) ?? 0.0);
            $hasSourceStockRecord = $sourceWarehouseId ? $sourceStocks->has($variant->product_variant_id) : true;
            $srcStock = $sourceWarehouseId && $hasSourceStockRecord
                ? (float) $sourceStocks->get($variant->product_variant_id)
                : null;
            $isAssignedToSource = $sourceWarehouseId ? $hasSourceStockRecord : true;
            $isSourceOutOfStock = $sourceWarehouseId ? (! $hasSourceStockRecord || ($srcStock !== null && $srcStock <= 0)) : false;

            $variantSuffix = $variant->variant_name ? ' / '.$variant->variant_name : '';
            $stockInfo = 'Stok Cabang: '.rtrim(rtrim(number_format($destStock, 4, '.', ''), '0'), '.');
            if ($sourceWarehouseId) {
                if (! $hasSourceStockRecord) {
                    $stockInfo .= ' | Belum ada di Penyuplai';
                } elseif ($srcStock <= 0) {
                    $stockInfo .= ' | Stok Penyuplai Kosong (0)';
                } else {
                    $stockInfo .= ' | Stok Penyuplai: '.rtrim(rtrim(number_format($srcStock, 4, '.', ''), '0'), '.');
                }
            }
            $label = "{$variant->product_name}{$variantSuffix} · SKU {$variant->sku} ({$stockInfo})";

            return [
                'selection' => (string) $variant->product_variant_id,
                'product_variant_id' => (int) $variant->product_variant_id,
                'product_id' => (int) $variant->product_id,
                'product_name' => $variant->product_name,
                'product_type' => $variant->product_type,
                'variant_name' => $variant->variant_name,
                'sku' => $variant->sku,
                'destination_stock' => $destStock,
                'source_stock' => $srcStock,
                'is_assigned_to_source' => $isAssignedToSource,
                'is_source_out_of_stock' => $isSourceOutOfStock,
                'label' => $label,
                'units' => $units,
            ];
        })->values()->all();
    }

    /**
     * Mengambil rekomendasi produk yang stok proyeksinya berada di bawah/sama batas minimum (safety stock),
     * dengan memperhitungkan stok sedang dikirim (in-transit), PO terbuka (on-order), dan permintaan aktif
     * agar terhindar dari double-ordering.
     */
    public function getLowStockSuggestions(int $destinationWarehouseId, ?int $branchId = null): array
    {
        $merchantId = $this->requireMerchant();
        $this->assertCanAccessWarehouse($merchantId, $destinationWarehouseId);
        if ($branchId !== null) {
            $this->assertCanAccessBranch($merchantId, $branchId);
        }

        $hasMinStockCol = $this->columnExists('products', 'min_stock');
        $hasPucTable = $this->tableExists('product_unit_conversions');
        $hasProcuredCol = $this->columnExists('stock_request_items', 'procured_base_quantity');

        // 1. Ambil kandidat dari warehouse_stock_thresholds (plus fallback products.min_stock bila tersedia)
        $candidates = DB::table('warehouse_stock_thresholds as wst')
            ->join('product_variants as pv', 'pv.id', '=', 'wst.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('warehouse_stocks as ws', function ($join) use ($destinationWarehouseId, $merchantId) {
                $join->on('ws.product_variant_id', '=', 'wst.product_variant_id')
                    ->where('ws.warehouse_id', '=', $destinationWarehouseId)
                    ->where('ws.merchant_id', '=', $merchantId);
            })
            ->where('wst.merchant_id', $merchantId)
            ->where('wst.warehouse_id', $destinationWarehouseId)
            ->where('wst.is_active', true)
            ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
            ->where('p.track_stock', true)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->whereNull('p.deleted_at')
            ->whereNull('pv.deleted_at')
            ->select([
                'pv.id as product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'wst.min_quantity',
                'wst.max_quantity',
                DB::raw('COALESCE(ws.quantity, 0) as current_stock'),
            ])
            ->whereRaw('wst.min_quantity > 0')
            ->whereRaw('COALESCE(ws.quantity, 0) <= wst.min_quantity')
            ->get()
            ->keyBy('product_variant_id');

        if ($hasMinStockCol) {
            $existingIds = $candidates->keys()->map(fn ($id) => (int) $id)->all();
            $fallbackQuery = DB::table('warehouse_stocks as ws')
                ->join('product_variants as pv', 'pv.id', '=', 'ws.product_variant_id')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('ws.merchant_id', $merchantId)
                ->where('ws.warehouse_id', $destinationWarehouseId)
                ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
                ->where('p.track_stock', true)
                ->where('p.is_active', true)
                ->where('pv.is_active', true)
                ->whereNull('p.deleted_at')
                ->whereNull('pv.deleted_at')
                ->whereRaw('COALESCE(p.min_stock, 0) > 0')
                ->whereRaw('ws.quantity <= p.min_stock');

            if ($existingIds !== []) {
                $fallbackQuery->whereNotIn('pv.id', $existingIds);
            }

            $fallbackRows = $fallbackQuery->select([
                'pv.id as product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                DB::raw('p.min_stock as min_quantity'),
                DB::raw('(p.min_stock * 2) as max_quantity'),
                DB::raw('ws.quantity as current_stock'),
            ])->get();

            foreach ($fallbackRows as $row) {
                $candidates->put($row->product_variant_id, $row);
            }
        }

        if ($candidates->isEmpty()) {
            return [];
        }

        $variantIds = $candidates->keys()->map(fn ($id) => (int) $id)->values()->all();

        // 2. Hitung in-transit dari transfer keluar yang sudah dikirim (shipped) ke gudang tujuan ini
        $inTransitByVariant = $this->tableExists('stock_transfers')
            ? DB::table('stock_transfer_items as sti')
                ->join('stock_transfers as st', 'st.id', '=', 'sti.stock_transfer_id')
                ->where('st.merchant_id', $merchantId)
                ->where('sti.merchant_id', $merchantId)
                ->where('st.to_warehouse_id', $destinationWarehouseId)
                ->where('st.status', 'shipped')
                ->whereNull('st.deleted_at')
                ->whereIn('sti.product_variant_id', $variantIds)
                ->groupBy('sti.product_variant_id')
                ->selectRaw('sti.product_variant_id, COALESCE(SUM(sti.base_quantity), 0) as qty')
                ->pluck('qty', 'product_variant_id')
            : collect();

        // 3. Hitung on-order dari PO terbuka (approved / partially_received) untuk gudang tujuan ini
        $onOrderByVariant = $this->tableExists('purchase_orders') && $this->tableExists('purchase_order_items')
            ? DB::table('purchase_order_items as poi')
                ->join('purchase_orders as po', 'po.id', '=', 'poi.purchase_order_id')
                ->where('po.merchant_id', $merchantId)
                ->where('poi.merchant_id', $merchantId)
                ->where('po.warehouse_id', $destinationWarehouseId)
                ->whereIn('po.status', ['approved', 'partially_received'])
                ->whereNull('po.deleted_at')
                ->whereIn('poi.product_variant_id', $variantIds)
                ->groupBy('poi.product_variant_id')
                ->selectRaw('poi.product_variant_id, COALESCE(SUM(CASE WHEN poi.base_quantity > poi.received_base_quantity THEN poi.base_quantity - poi.received_base_quantity ELSE 0 END), 0) as qty')
                ->pluck('qty', 'product_variant_id')
            : collect();

        // 4. Hitung sisa qty dari StockRequest aktif (submitted / approved / partial_transferred) ke gudang ini
        $fulfilledExpr = $hasProcuredCol
            ? '(sri.transferred_base_quantity + sri.procured_base_quantity)'
            : 'sri.transferred_base_quantity';
        $openRequestByVariant = DB::table('stock_request_items as sri')
            ->join('stock_requests as sr', 'sr.id', '=', 'sri.stock_request_id')
            ->where('sr.merchant_id', $merchantId)
            ->where('sri.merchant_id', $merchantId)
            ->where('sr.destination_warehouse_id', $destinationWarehouseId)
            ->whereIn('sr.status', [
                StockRequestStatus::Submitted->value,
                StockRequestStatus::Approved->value,
                StockRequestStatus::PartialTransferred->value,
            ])
            ->whereNull('sr.deleted_at')
            ->whereIn('sri.product_variant_id', $variantIds)
            ->groupBy('sri.product_variant_id')
            ->selectRaw("sri.product_variant_id, COALESCE(SUM(CASE WHEN COALESCE(sri.approved_base_quantity, sri.base_quantity) > {$fulfilledExpr} THEN COALESCE(sri.approved_base_quantity, sri.base_quantity) - {$fulfilledExpr} ELSE 0 END), 0) as qty")
            ->pluck('qty', 'product_variant_id');

        $unitsByVariant = $this->loadUnitsByVariantIds($merchantId, $variantIds, $hasPucTable);

        $suggestions = [];
        foreach ($candidates as $item) {
            $vid = (int) $item->product_variant_id;
            $currentStock = (float) $item->current_stock;
            $minQty = (float) $item->min_quantity;
            $maxQty = max((float) $item->max_quantity, $minQty);

            $inTransitQty = (float) ($inTransitByVariant->get($vid) ?? 0.0);
            $onOrderQty = (float) ($onOrderByVariant->get($vid) ?? 0.0);
            $openReqQty = (float) ($openRequestByVariant->get($vid) ?? 0.0);
            $projectedStock = $currentStock + $inTransitQty + $onOrderQty + $openReqQty;

            if ($projectedStock > $minQty) {
                continue;
            }

            $suggestedQty = max($maxQty - $projectedStock, 1.0);
            $variantUnits = $unitsByVariant->get($vid) ?? collect();
            $baseUnit = $variantUnits->firstWhere('is_base', true) ?? $variantUnits->first();

            $suggestions[] = [
                'product_variant_id' => $vid,
                'product_name' => $item->product_name,
                'variant_name' => $item->variant_name,
                'sku' => $item->sku,
                'current_stock' => $currentStock,
                'in_transit_quantity' => $inTransitQty,
                'on_order_quantity' => $onOrderQty,
                'open_request_quantity' => $openReqQty,
                'projected_stock' => $projectedStock,
                'min_quantity' => $minQty,
                'max_quantity' => $maxQty,
                'suggested_quantity' => $suggestedQty,
                'unit_id' => $baseUnit ? (int) $baseUnit->unit_id : null,
                'unit_name' => $baseUnit?->unit_name ?? '',
                'unit_code' => $baseUnit?->unit_code ?? '',
                'conversion_rate' => $baseUnit ? (float) $baseUnit->conversion_rate : 1.0,
            ];
        }

        return $suggestions;
    }

    public function create(array $data, array $lines): StockRequest
    {
        $merchantId = $this->requireMerchant();
        $this->assertCanAccessBranch($merchantId, (int) $data['branch_id']);
        $this->assertCanAccessWarehouse($merchantId, (int) $data['destination_warehouse_id']);

        return DB::transaction(function () use ($data, $lines, $merchantId) {
            $sourceWarehouseId = isset($data['source_warehouse_id']) && $data['source_warehouse_id'] !== ''
                ? (int) $data['source_warehouse_id'] : null;

            $this->validateBranchAndWarehouses(
                (int) $data['branch_id'],
                (int) $data['destination_warehouse_id'],
                $sourceWarehouseId,
                $merchantId
            );

            $items = $this->prepareItems($lines, $merchantId);
            $actorId = $this->actorId();

            $request = new StockRequest;
            $request->fill([
                'branch_id' => (int) $data['branch_id'],
                'destination_warehouse_id' => (int) $data['destination_warehouse_id'],
                'source_warehouse_id' => $sourceWarehouseId,
                'request_date' => $data['request_date'],
                'expected_date' => $data['expected_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'document_number' => $this->documentNumberService->nextStockRequestNumber(),
            ]);
            $request->created_by = $actorId;
            $request->save();

            $request->items()->createMany($items);

            return $this->findForCurrentMerchant($request->id);
        });
    }

    public function update(int|StockRequest $request, array $data, array $lines): StockRequest
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($request, $data, $lines, $merchantId, $accessibleBranchIds) {
            $req = $this->lock($request);
            $this->assertRequestAccessible($req, $accessibleBranchIds, $merchantId);
            $this->assertStatus($req, [StockRequestStatus::Draft], 'Hanya permohonan berstatus draft yang dapat diubah.');

            $this->assertCanAccessBranch($merchantId, (int) $data['branch_id']);
            $this->assertCanAccessWarehouse($merchantId, (int) $data['destination_warehouse_id']);

            $sourceWarehouseId = isset($data['source_warehouse_id']) && $data['source_warehouse_id'] !== ''
                ? (int) $data['source_warehouse_id'] : null;

            $this->validateBranchAndWarehouses(
                (int) $data['branch_id'],
                (int) $data['destination_warehouse_id'],
                $sourceWarehouseId,
                $merchantId
            );

            $items = $this->prepareItems($lines, $merchantId);

            $req->fill([
                'branch_id' => (int) $data['branch_id'],
                'destination_warehouse_id' => (int) $data['destination_warehouse_id'],
                'source_warehouse_id' => $sourceWarehouseId,
                'request_date' => $data['request_date'],
                'expected_date' => $data['expected_date'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
            $req->updated_by = $this->actorId();
            $req->save();

            $req->items()->delete();
            $req->items()->createMany($items);

            return $this->findForCurrentMerchant($req->id);
        });
    }

    public function delete(int|StockRequest $request): void
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        DB::transaction(function () use ($request, $merchantId, $accessibleBranchIds) {
            $req = $this->lock($request);
            $this->assertRequestAccessible($req, $accessibleBranchIds, $merchantId);
            $this->assertStatus($req, [StockRequestStatus::Draft], 'Hanya permohonan berstatus draft yang dapat dihapus.');
            $req->delete();
        });
    }

    public function submit(int|StockRequest $request): StockRequest
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($request, $merchantId, $accessibleBranchIds) {
            $req = $this->lock($request);
            $this->assertRequestAccessible($req, $accessibleBranchIds, $merchantId);
            $this->assertStatus($req, [StockRequestStatus::Draft], 'Hanya permohonan draft yang dapat diajukan.');

            if ($req->items()->count() === 0) {
                throw ValidationException::withMessages(['items' => 'Permintaan stok minimal harus memiliki 1 item barang.']);
            }

            $actorId = $this->actorId();
            $req->status = StockRequestStatus::Submitted;
            $req->submitted_at = now();
            $req->submitted_by = $actorId;
            $req->updated_by = $actorId;
            $req->save();

            return $this->findForCurrentMerchant($req->id);
        });
    }

    public function approve(int|StockRequest $request, ?array $approvedItems = null): StockRequest
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($request, $approvedItems, $merchantId, $accessibleBranchIds) {
            $req = $this->lock($request, withItems: true);
            $this->assertRequestAccessible($req, $accessibleBranchIds, $merchantId);
            $this->assertStatus($req, [StockRequestStatus::Submitted], 'Hanya permohonan yang berstatus diajukan yang dapat disetujui.');

            if ($this->settingsResolver->get()->requestSeparateApprover) {
                $actorId = $this->actorId();
                if ($actorId !== null && ($actorId === (int) $req->created_by || $actorId === (int) $req->submitted_by)) {
                    throw ValidationException::withMessages([
                        'status' => 'Kebijakan pemisahan wewenang aktif: pembuat atau pengaju Permintaan Stok tidak boleh menyetujui permohonannya sendiri.',
                    ]);
                }
            }

            $approvedMap = collect($approvedItems ?? [])->mapWithKeys(function ($row) {
                $key = (int) ($row['item_id'] ?? $row['id'] ?? 0);

                return $key > 0 ? [$key => $row] : [];
            });

            $totalApprovedBase = '0.0000';

            foreach ($req->items as $item) {
                $requestedBase = (string) $item->base_quantity;
                $resolvedBase = $requestedBase;

                if ($approvedMap->has($item->id)) {
                    $entry = $approvedMap->get($item->id);
                    if (isset($entry['approved_unit_quantity']) && $entry['approved_unit_quantity'] !== null && $entry['approved_unit_quantity'] !== '') {
                        $unitQtyFloat = (float) $entry['approved_unit_quantity'];
                        if ($unitQtyFloat < 0) {
                            throw ValidationException::withMessages([
                                'approved_items' => "Jumlah disetujui untuk item #{$item->id} tidak boleh bernilai negatif.",
                            ]);
                        }
                        $resolvedBase = $unitQtyFloat == 0.0
                            ? '0.0000'
                            : Quantity::toBase(number_format($unitQtyFloat, 4, '.', ''), (string) $item->conversion_rate);
                    } elseif (isset($entry['approved_base_quantity']) && $entry['approved_base_quantity'] !== null && $entry['approved_base_quantity'] !== '') {
                        $baseQtyFloat = (float) $entry['approved_base_quantity'];
                        if ($baseQtyFloat < 0) {
                            throw ValidationException::withMessages([
                                'approved_items' => "Jumlah disetujui untuk item #{$item->id} tidak boleh bernilai negatif.",
                            ]);
                        }
                        $resolvedBase = number_format($baseQtyFloat, 4, '.', '');
                    }

                    if (bccomp($resolvedBase, '0.0000', 4) < 0) {
                        throw ValidationException::withMessages([
                            'approved_items' => "Jumlah disetujui untuk item #{$item->id} tidak boleh bernilai negatif.",
                        ]);
                    }

                    if (bccomp($resolvedBase, $requestedBase, 4) > 0) {
                        throw ValidationException::withMessages([
                            'approved_items' => "Jumlah disetujui tidak boleh melebihi jumlah permintaan awal ({$requestedBase}).",
                        ]);
                    }
                }

                $item->approved_base_quantity = $resolvedBase;
                $item->save();

                $totalApprovedBase = bcadd($totalApprovedBase, $resolvedBase, 4);
            }

            if (bccomp($totalApprovedBase, '0.0000', 4) <= 0) {
                throw ValidationException::withMessages([
                    'approved_items' => 'Minimal satu item harus disetujui dengan kuantitas lebih dari 0. Gunakan aksi Tolak jika seluruh item tidak disetujui.',
                ]);
            }

            $actorId = $this->actorId();
            $req->status = StockRequestStatus::Approved;
            $req->approved_at = now();
            $req->approved_by = $actorId;
            $req->updated_by = $actorId;
            $req->save();

            return $this->findForCurrentMerchant($req->id);
        });
    }

    public function reject(int|StockRequest $request, string $reason): StockRequest
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($request, $reason, $merchantId, $accessibleBranchIds) {
            $req = $this->lock($request);
            $this->assertRequestAccessible($req, $accessibleBranchIds, $merchantId);
            $this->assertStatus($req, [StockRequestStatus::Submitted], 'Hanya permohonan yang berstatus diajukan yang dapat ditolak.');

            $actorId = $this->actorId();
            $req->status = StockRequestStatus::Rejected;
            $req->rejected_at = now();
            $req->rejected_by = $actorId;
            $req->reject_reason = trim($reason);
            $req->updated_by = $actorId;
            $req->save();

            return $this->findForCurrentMerchant($req->id);
        });
    }

    public function cancel(int|StockRequest $request, string $reason): StockRequest
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($request, $reason, $merchantId, $accessibleBranchIds) {
            $req = $this->lock($request);
            $this->assertRequestAccessible($req, $accessibleBranchIds, $merchantId);
            $this->assertStatus($req, [StockRequestStatus::Draft, StockRequestStatus::Submitted], 'Permohonan tidak dapat dibatalkan.');

            $actorId = $this->actorId();
            $req->status = StockRequestStatus::Cancelled;
            $req->cancelled_at = now();
            $req->cancelled_by = $actorId;
            $req->cancel_reason = trim($reason);
            $req->updated_by = $actorId;
            $req->save();

            return $this->findForCurrentMerchant($req->id);
        });
    }

    /**
     * Menerbitkan dokumen StockTransfer pengiriman dari StockRequest.
     */
    public function convertToTransfer(int|StockRequest $request, array $data): StockTransfer
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $hasProcuredCol = $this->columnExists('stock_request_items', 'procured_base_quantity');

        return DB::transaction(function () use ($request, $data, $merchantId, $accessibleBranchIds, $hasProcuredCol) {
            $req = $this->lock($request, withItems: true);
            $this->assertRequestAccessible($req, $accessibleBranchIds, $merchantId);
            $this->assertStatus(
                $req,
                [StockRequestStatus::Approved, StockRequestStatus::PartialTransferred],
                'Hanya permohonan yang disetujui atau dikirim sebagian yang dapat diterbitkan dokumen transfer.'
            );

            $sourceWarehouseId = (int) ($data['from_warehouse_id'] ?? $req->source_warehouse_id);
            if (! $sourceWarehouseId) {
                throw ValidationException::withMessages(['from_warehouse_id' => 'Gudang asal / pengirim wajib ditentukan.']);
            }

            if ($sourceWarehouseId === (int) $req->destination_warehouse_id) {
                throw ValidationException::withMessages(['from_warehouse_id' => 'Gudang pengirim tidak boleh sama dengan gudang tujuan.']);
            }

            $sourceValid = DB::table('warehouses')
                ->where('id', $sourceWarehouseId)
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->exists();

            if (! $sourceValid) {
                throw ValidationException::withMessages(['from_warehouse_id' => 'Gudang pengirim tidak aktif atau bukan bagian dari merchant ini.']);
            }

            $itemsPayload = $data['items'] ?? [];
            if (empty($itemsPayload)) {
                throw ValidationException::withMessages(['items' => 'Minimal pilih 1 item barang untuk dikirim.']);
            }

            $itemsMap = $req->items->keyBy('id');
            $transferLines = [];

            foreach ($itemsPayload as $idx => $line) {
                $itemId = (int) ($line['stock_request_item_id'] ?? 0);
                if (! $itemsMap->has($itemId)) {
                    throw ValidationException::withMessages(["items.{$idx}.stock_request_item_id" => 'Item permohonan tidak ditemukan.']);
                }

                $item = $itemsMap->get($itemId);
                $approvedBase = (float) ($item->approved_base_quantity ?? $item->base_quantity);
                $transferredBase = (float) $item->transferred_base_quantity;
                $procuredBase = $hasProcuredCol ? (float) ($item->procured_base_quantity ?? 0) : 0.0;
                $remainingBase = max($approvedBase - $transferredBase - $procuredBase, 0.0);

                if ($remainingBase <= 0.0001) {
                    $sku = $item->productVariant?->sku ?? "#{$item->product_variant_id}";
                    throw ValidationException::withMessages(["items.{$idx}.unit_quantity" => "Item {$sku} sudah dipenuhi seluruhnya."]);
                }

                $sendUnitQty = number_format((float) $line['unit_quantity'], 4, '.', '');
                $conversionRate = (string) $item->conversion_rate;
                $sendBaseQty = Quantity::toBase($sendUnitQty, $conversionRate);

                if (bccomp($sendBaseQty, number_format($remainingBase, 4, '.', ''), 4) > 0) {
                    $remUnit = (float) $item->conversion_rate > 0 ? round($remainingBase / (float) $item->conversion_rate, 4) : $remainingBase;
                    throw ValidationException::withMessages([
                        "items.{$idx}.unit_quantity" => "Jumlah kirim melebihi sisa yang disetujui (sisa: {$remUnit} {$item->unit?->code}).",
                    ]);
                }

                $item->transferred_base_quantity = bcadd((string) $transferredBase, $sendBaseQty, 4);
                $item->save();

                $transferLines[] = [
                    'product_variant_id' => $item->product_variant_id,
                    'unit_id' => $item->unit_id,
                    'unit_quantity' => $sendUnitQty,
                    'notes' => $line['notes'] ?? $item->notes,
                ];
            }

            $transferData = [
                'from_warehouse_id' => $sourceWarehouseId,
                'to_warehouse_id' => $req->destination_warehouse_id,
                'transfer_date' => $data['transfer_date'] ?? now()->format('Y-m-d'),
                'notes' => trim("Transfer permohonan {$req->document_number}. ".($data['notes'] ?? '')),
            ];

            $transfer = $this->stockTransferService->create($transferData, $transferLines, fromStockRequest: true);
            $transfer->stock_request_id = $req->id;
            $transfer->save();

            $this->recomputeFulfillmentStatus($req, $hasProcuredCol);

            return $transfer;
        });
    }

    /**
     * Mengeskalasi sisa item StockRequest menjadi Purchase Request (PR) jika modul ExtPurchaseRequest aktif.
     */
    public function convertToPurchaseRequest(int|StockRequest $request, array $data): array
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        if (! $this->isPurchaseRequestIntegrationEnabled()) {
            throw ValidationException::withMessages([
                'module' => 'Integrasi Purchase Request belum diaktifkan untuk merchant ini.',
            ]);
        }

        return DB::transaction(function () use ($request, $data, $merchantId, $accessibleBranchIds) {
            $req = $this->lock($request, withItems: true);
            $this->assertRequestAccessible($req, $accessibleBranchIds, $merchantId);
            $this->assertStatus(
                $req,
                [StockRequestStatus::Approved, StockRequestStatus::PartialTransferred],
                'Hanya permohonan yang disetujui atau diproses sebagian yang dapat diajukan ke Purchase Request.'
            );

            $targetWarehouseId = isset($data['warehouse_id']) && $data['warehouse_id'] !== ''
                ? (int) $data['warehouse_id']
                : (int) ($req->source_warehouse_id ?: $req->destination_warehouse_id);

            $warehouseValid = DB::table('warehouses')
                ->where('id', $targetWarehouseId)
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->exists();

            if (! $warehouseValid) {
                throw ValidationException::withMessages(['warehouse_id' => 'Gudang tujuan Purchase Request tidak aktif atau tidak ditemukan.']);
            }

            // Hubungkan branch_id hanya jika gudang tujuan PR memang milik cabang tersebut (DC memiliki branch_id = null)
            $linkedBranchId = DB::table('branch_warehouses')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $targetWarehouseId)
                ->where('branch_id', $req->branch_id)
                ->where('is_active', true)
                ->exists() ? (int) $req->branch_id : null;

            $itemsPayload = $data['items'] ?? [];
            if (empty($itemsPayload)) {
                throw ValidationException::withMessages(['items' => 'Minimal pilih 1 item barang untuk diajukan ke Purchase Request.']);
            }

            $itemsMap = $req->items->keyBy('id');
            $prLines = [];

            foreach ($itemsPayload as $idx => $line) {
                $itemId = (int) ($line['stock_request_item_id'] ?? 0);
                if (! $itemsMap->has($itemId)) {
                    throw ValidationException::withMessages(["items.{$idx}.stock_request_item_id" => 'Item permohonan tidak ditemukan.']);
                }

                $item = $itemsMap->get($itemId);
                $approvedBase = (float) ($item->approved_base_quantity ?? $item->base_quantity);
                $fulfilledBase = (float) $item->transferred_base_quantity + (float) ($item->procured_base_quantity ?? 0);
                $remainingBase = max($approvedBase - $fulfilledBase, 0.0);

                if ($remainingBase <= 0.0001) {
                    $sku = $item->productVariant?->sku ?? "#{$item->product_variant_id}";
                    throw ValidationException::withMessages(["items.{$idx}.unit_quantity" => "Item {$sku} sudah dipenuhi seluruhnya."]);
                }

                $prUnitQty = number_format((float) $line['unit_quantity'], 4, '.', '');
                $prBaseQty = Quantity::toBase($prUnitQty, (string) $item->conversion_rate);

                if (bccomp($prBaseQty, number_format($remainingBase, 4, '.', ''), 4) > 0) {
                    $remUnit = (float) $item->conversion_rate > 0 ? round($remainingBase / (float) $item->conversion_rate, 4) : $remainingBase;
                    throw ValidationException::withMessages([
                        "items.{$idx}.unit_quantity" => "Jumlah pengadaan melebihi sisa permintaan (sisa: {$remUnit} {$item->unit?->code}).",
                    ]);
                }

                $item->procured_base_quantity = bcadd((string) ($item->procured_base_quantity ?? 0), $prBaseQty, 4);
                $item->save();

                $prLines[] = [
                    'product_variant_id' => (int) $item->product_variant_id,
                    'unit_id' => (int) $item->unit_id,
                    'unit_quantity' => $prUnitQty,
                    'notes' => $line['notes'] ?? $item->notes,
                ];
            }

            $prService = app(PurchaseRequestService::class);
            $pr = $prService->create([
                'branch_id' => $linkedBranchId,
                'warehouse_id' => $targetWarehouseId,
                'stock_request_id' => $req->id,
                'request_date' => now()->format('Y-m-d'),
                'required_date' => $data['required_date'] ?? ($req->expected_date ? Carbon::parse($req->expected_date)->format('Y-m-d') : null),
                'source' => 'stock_request',
                'notes' => trim("Eskalasi permintaan stok {$req->document_number}. ".($data['notes'] ?? '')),
            ], $prLines);

            $this->recomputeFulfillmentStatus($req, true);

            return [
                'id' => $pr->id,
                'document_number' => $pr->document_number,
                'status' => $pr->status instanceof \BackedEnum ? $pr->status->value : (string) $pr->status,
                'request_date' => $pr->request_date ? Carbon::parse($pr->request_date)->format('Y-m-d') : null,
                'required_date' => $pr->required_date ? Carbon::parse($pr->required_date)->format('Y-m-d') : null,
                'warehouse_id' => $pr->warehouse_id,
            ];
        });
    }

    /**
     * Rollback otomatis ketika dokumen StockTransfer (Draft dihapus / Shipped dibatalkan) berasal dari StockRequest.
     *
     * @param  array<int, string>  $revertedBaseByVariant
     */
    public function rollbackTransferFulfillment(int $stockRequestId, array $revertedBaseByVariant): void
    {
        if ($revertedBaseByVariant === [] || ! MerchantContext::check()) {
            return;
        }

        $merchantId = $this->requireMerchant();
        $hasProcuredCol = $this->columnExists('stock_request_items', 'procured_base_quantity');

        $req = StockRequest::query()
            ->where('merchant_id', $merchantId)
            ->with('items')
            ->lockForUpdate()
            ->find($stockRequestId);

        if (! $req) {
            return;
        }

        foreach ($req->items as $item) {
            $vid = (int) $item->product_variant_id;
            if (! isset($revertedBaseByVariant[$vid])) {
                continue;
            }

            $revertQty = (string) $revertedBaseByVariant[$vid];
            $current = (string) $item->transferred_base_quantity;
            $newVal = bccomp($current, $revertQty, 4) > 0
                ? bcsub($current, $revertQty, 4)
                : '0.0000';

            $item->transferred_base_quantity = $newVal;
            $item->save();
        }

        if (! in_array($req->status, [StockRequestStatus::Cancelled, StockRequestStatus::Rejected, StockRequestStatus::Draft, StockRequestStatus::Submitted], true)) {
            $this->recomputeFulfillmentStatus($req, $hasProcuredCol);
        }
    }

    /**
     * Rollback otomatis ketika Purchase Request yang berasal dari StockRequest dihapus/dibatalkan/ditolak.
     *
     * @param  array<int, string>  $revertedBaseByVariant
     */
    public function rollbackProcurementFromPurchaseRequest(int $stockRequestId, array $revertedBaseByVariant): void
    {
        if ($revertedBaseByVariant === [] || ! MerchantContext::check()) {
            return;
        }
        if (! $this->columnExists('stock_request_items', 'procured_base_quantity')) {
            return;
        }

        $merchantId = $this->requireMerchant();

        $req = StockRequest::query()
            ->where('merchant_id', $merchantId)
            ->with('items')
            ->lockForUpdate()
            ->find($stockRequestId);

        if (! $req) {
            return;
        }

        foreach ($req->items as $item) {
            $vid = (int) $item->product_variant_id;
            if (! isset($revertedBaseByVariant[$vid])) {
                continue;
            }

            $revertQty = (string) $revertedBaseByVariant[$vid];
            $current = (string) ($item->procured_base_quantity ?? '0.0000');
            $newVal = bccomp($current, $revertQty, 4) > 0
                ? bcsub($current, $revertQty, 4)
                : '0.0000';

            $item->procured_base_quantity = $newVal;
            $item->save();
        }

        if (! in_array($req->status, [StockRequestStatus::Cancelled, StockRequestStatus::Rejected, StockRequestStatus::Draft, StockRequestStatus::Submitted], true)) {
            $this->recomputeFulfillmentStatus($req, true);
        }
    }

    /**
     * Sinkronisasi procured_base_quantity ketika Purchase Request hasil eskalasi StockRequest diubah (update).
     *
     * @param  array<int, string>  $oldBaseByVariant
     * @param  array<int, string>  $newBaseByVariant
     */
    public function syncProcurementFromPurchaseRequestUpdate(
        int $stockRequestId,
        array $oldBaseByVariant,
        array $newBaseByVariant,
    ): void {
        if (! MerchantContext::check()) {
            return;
        }
        if (! $this->columnExists('stock_request_items', 'procured_base_quantity')) {
            return;
        }

        $merchantId = $this->requireMerchant();

        $req = StockRequest::query()
            ->where('merchant_id', $merchantId)
            ->with('items')
            ->lockForUpdate()
            ->find($stockRequestId);

        if (! $req) {
            return;
        }

        foreach ($req->items as $item) {
            $vid = (int) $item->product_variant_id;
            $oldQty = (string) ($oldBaseByVariant[$vid] ?? '0.0000');
            $newQty = (string) ($newBaseByVariant[$vid] ?? '0.0000');
            $delta = bcsub($newQty, $oldQty, 4);

            if (bccomp($delta, '0', 4) === 0) {
                continue;
            }

            $currentProcured = (string) ($item->procured_base_quantity ?? '0.0000');
            $updatedProcured = bcadd($currentProcured, $delta, 4);

            if (bccomp($updatedProcured, '0', 4) < 0) {
                $updatedProcured = '0.0000';
            }

            if (bccomp($delta, '0', 4) > 0) {
                $approvedBase = (string) ($item->approved_base_quantity ?? $item->base_quantity);
                $totalFulfilled = bcadd((string) $item->transferred_base_quantity, $updatedProcured, 4);
                if (bccomp($totalFulfilled, $approvedBase, 4) > 0) {
                    throw ValidationException::withMessages([
                        'items' => "Jumlah pengadaan pada PR melebihi sisa permintaan pada Permintaan Stok {$req->document_number}.",
                    ]);
                }
            }

            $item->procured_base_quantity = $updatedProcured;
            $item->save();
        }

        if (! in_array($req->status, [StockRequestStatus::Cancelled, StockRequestStatus::Rejected, StockRequestStatus::Draft, StockRequestStatus::Submitted], true)) {
            $this->recomputeFulfillmentStatus($req, true);
        }
    }

    // -------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------

    private function buildBaseQuery(int $merchantId, ?array $accessibleBranchIds): Builder
    {
        $hasDwType = $this->columnExists('warehouses', 'type');

        $query = StockRequest::query()
            ->where('stock_requests.merchant_id', $merchantId)
            ->join('branches as b', 'b.id', '=', 'stock_requests.branch_id')
            ->join('warehouses as dw', 'dw.id', '=', 'stock_requests.destination_warehouse_id')
            ->leftJoin('warehouses as sw', 'sw.id', '=', 'stock_requests.source_warehouse_id')
            ->select([
                'stock_requests.id',
                'stock_requests.document_number',
                'stock_requests.branch_id',
                'b.name as branch_name',
                'stock_requests.destination_warehouse_id',
                'dw.name as destination_warehouse_name',
                $hasDwType ? 'dw.type as destination_warehouse_type' : DB::raw("'storage' as destination_warehouse_type"),
                'stock_requests.source_warehouse_id',
                'sw.name as source_warehouse_name',
                $hasDwType ? 'sw.type as source_warehouse_type' : DB::raw("'storage' as source_warehouse_type"),
                'stock_requests.request_date',
                'stock_requests.expected_date',
                'stock_requests.status',
                'stock_requests.notes',
                'stock_requests.created_by',
                'stock_requests.submitted_by',
                'stock_requests.created_at',
            ]);

        if ($accessibleBranchIds !== null) {
            $accessibleWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);
            $hasDc = $this->warehouseAccess->hasDistributionCenterAccess($merchantId, $accessibleWarehouseIds);

            if ($accessibleBranchIds === [] && ($accessibleWarehouseIds === [] || $accessibleWarehouseIds === null)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function (Builder $scope) use ($accessibleBranchIds, $accessibleWarehouseIds, $hasDc) {
                    $hasCondition = false;
                    if ($accessibleBranchIds !== []) {
                        $scope->whereIn('stock_requests.branch_id', $accessibleBranchIds);
                        $hasCondition = true;
                    }
                    if ($accessibleWarehouseIds !== null && $accessibleWarehouseIds !== []) {
                        $method = $hasCondition ? 'orWhereIn' : 'whereIn';
                        $scope->{$method}('stock_requests.destination_warehouse_id', $accessibleWarehouseIds)
                            ->orWhereIn('stock_requests.source_warehouse_id', $accessibleWarehouseIds);
                        $hasCondition = true;
                    }
                    if ($hasDc) {
                        $method = $hasCondition ? 'orWhereNull' : 'whereNull';
                        $scope->{$method}('stock_requests.source_warehouse_id');
                    }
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
            AllowedFilter::exact('status', 'stock_requests.status'),
            AllowedFilter::exact('branch_id', 'stock_requests.branch_id'),
            AllowedFilter::exact('destination_warehouse_id', 'stock_requests.destination_warehouse_id'),
            AllowedFilter::exact('source_warehouse_id', 'stock_requests.source_warehouse_id'),
            AllowedFilter::callback('date_from', function (Builder $query, $value) {
                if (is_string($value) && trim($value) !== '') {
                    $query->whereDate('stock_requests.request_date', '>=', trim($value));
                }
            }),
            AllowedFilter::callback('date_to', function (Builder $query, $value) {
                if (is_string($value) && trim($value) !== '') {
                    $query->whereDate('stock_requests.request_date', '<=', trim($value));
                }
            }),
            AllowedFilter::callback('warehouse_id', function (Builder $query, $value) {
                if (is_numeric($value)) {
                    $wId = (int) $value;
                    $query->where(function (Builder $q) use ($wId) {
                        $q->where('stock_requests.destination_warehouse_id', $wId)
                            ->orWhere('stock_requests.source_warehouse_id', $wId);
                    });
                }
            }),
        ];
    }

    private function hydrateListProgress(Collection $rows, int $merchantId): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $ids = $rows->pluck('id')->all();
        $hasProcuredCol = $this->columnExists('stock_request_items', 'procured_base_quantity');
        $fulfilledExpr = $hasProcuredCol
            ? 'COALESCE(SUM(transferred_base_quantity + procured_base_quantity), 0)'
            : 'COALESCE(SUM(transferred_base_quantity), 0)';

        $aggregates = DB::table('stock_request_items')
            ->where('merchant_id', $merchantId)
            ->whereIn('stock_request_id', $ids)
            ->groupBy('stock_request_id')
            ->selectRaw("
                stock_request_id,
                COALESCE(SUM(COALESCE(approved_base_quantity, base_quantity)), 0) as total_target_base,
                {$fulfilledExpr} as total_fulfilled_base
            ")
            ->get()
            ->keyBy('stock_request_id');

        $warehouseIds = $rows->pluck('destination_warehouse_id')
            ->merge($rows->pluck('source_warehouse_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $primarySet = $this->columnExists('branch_warehouses', 'is_primary') && $warehouseIds !== []
            ? DB::table('branch_warehouses')
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->where('is_primary', true)
                ->whereIn('warehouse_id', $warehouseIds)
                ->pluck('warehouse_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
            : collect();

        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $accessibleWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);

        foreach ($rows as $row) {
            $agg = $aggregates->get($row->id);
            $targetBase = $agg ? (float) $agg->total_target_base : 0.0;
            $fulfilledBase = $agg ? (float) $agg->total_fulfilled_base : 0.0;

            $destType = $row->destination_warehouse_type ?? 'storage';
            $destRole = $destType === 'distribution_center'
                ? 'distribution_center'
                : ($primarySet->has((int) $row->destination_warehouse_id) ? 'pos_primary' : 'backroom');

            $srcRole = null;
            if ($row->source_warehouse_id) {
                $srcType = $row->source_warehouse_type ?? 'storage';
                $srcRole = $srcType === 'distribution_center'
                    ? 'distribution_center'
                    : ($primarySet->has((int) $row->source_warehouse_id) ? 'pos_primary' : 'backroom');
            }

            $row->setAttribute('total_target_base', $targetBase);
            $row->setAttribute('total_fulfilled_base', $fulfilledBase);
            $row->setAttribute('fulfillment_percent', $targetBase > 0 ? min(100, (int) round(($fulfilledBase / $targetBase) * 100)) : 0);
            $row->setAttribute('destination_warehouse_role', $destRole);
            $row->setAttribute('source_warehouse_role', $srcRole);
            $this->attachActionFlags($row, $merchantId, $accessibleBranchIds, $accessibleWarehouseIds);
        }
    }

    private function hydrateDetailAttributes(StockRequest $model, int $merchantId): void
    {
        $hasPucTable = $this->tableExists('product_unit_conversions');
        $canViewCost = $this->canViewCost();
        $variantIds = $model->items->pluck('product_variant_id')->unique()->values()->all();
        $unitsByVariant = $variantIds !== []
            ? $this->loadUnitsByVariantIds($merchantId, $variantIds, $hasPucTable)
            : collect();

        foreach ($model->items as $item) {
            $variantUnits = $unitsByVariant->get($item->product_variant_id) ?? collect();
            $baseUnit = $variantUnits->firstWhere('is_base', true);

            $formattedUnits = $variantUnits->map(fn ($u) => [
                'unit_id' => (int) $u->unit_id,
                'unit_name' => $u->unit_name,
                'unit_code' => $u->unit_code,
                'conversion_rate' => (float) $u->conversion_rate,
                'is_base' => (bool) $u->is_base,
                'unit_cost' => $canViewCost && $u->unit_cost !== null ? (float) $u->unit_cost : null,
            ])->values()->all();

            $item->setAttribute('available_units', $formattedUnits);
            $item->setAttribute('base_unit_code', $baseUnit?->unit_code ?? $item->unit?->code);
        }

        $linkedPrs = [];
        if ($this->tableExists('purchase_requests') && $this->columnExists('purchase_requests', 'stock_request_id')) {
            $linkedPrs = DB::table('purchase_requests')
                ->where('merchant_id', $merchantId)
                ->where('stock_request_id', $model->id)
                ->whereNull('deleted_at')
                ->orderByDesc('id')
                ->get(['id', 'document_number', 'status', 'request_date', 'required_date'])
                ->map(fn ($pr) => [
                    'id' => (int) $pr->id,
                    'document_number' => $pr->document_number,
                    'status' => $pr->status,
                    'request_date' => $pr->request_date,
                    'required_date' => $pr->required_date,
                ])
                ->all();
        }

        $model->setAttribute('linked_purchase_requests', $linkedPrs);
        $model->setAttribute('can_convert_to_purchase_request', $this->isPurchaseRequestIntegrationEnabled());

        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $accessibleWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);
        $this->attachActionFlags($model, $merchantId, $accessibleBranchIds, $accessibleWarehouseIds);
    }

    /**
     * @param  list<int>|null  $accessibleBranchIds
     * @param  list<int>|null  $accessibleWarehouseIds
     */
    private function attachActionFlags(
        StockRequest $req,
        int $merchantId,
        ?array $accessibleBranchIds,
        ?array $accessibleWarehouseIds,
    ): void {
        $status = $req->status instanceof StockRequestStatus ? $req->status->value : (string) $req->status;
        $user = auth()->guard('merchant')->user() ?? auth()->user();

        $canOrigin = $accessibleBranchIds === null
            || in_array((int) $req->branch_id, $accessibleBranchIds, true)
            || ($accessibleWarehouseIds !== null && in_array((int) $req->destination_warehouse_id, $accessibleWarehouseIds, true));

        $canFulfillSource = $accessibleWarehouseIds === null
            || ($req->source_warehouse_id
                ? in_array((int) $req->source_warehouse_id, $accessibleWarehouseIds, true)
                : count(array_diff($accessibleWarehouseIds, [(int) $req->destination_warehouse_id])) > 0);

        $separateApprover = $this->settingsResolver->get()->requestSeparateApprover;
        $actorId = $this->actorId();
        $isMaker = $actorId !== null && ($actorId === (int) $req->created_by || $actorId === (int) $req->submitted_by);

        $req->setAttribute('can_edit', $status === StockRequestStatus::Draft->value
            && $canOrigin
            && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.request.create', 'inventory.request.update', 'inventory.transfer.create']));
        $req->setAttribute('can_delete', $status === StockRequestStatus::Draft->value
            && $canOrigin
            && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.request.delete', 'inventory.request.create', 'inventory.transfer.delete']));
        $req->setAttribute('can_submit', $status === StockRequestStatus::Draft->value
            && $canOrigin
            && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.request.create', 'inventory.request.update', 'inventory.transfer.create']));
        $req->setAttribute('can_approve', $status === StockRequestStatus::Submitted->value
            && (! $separateApprover || ! $isMaker)
            && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.request.approve', 'inventory.transfer.approve']));
        $req->setAttribute('can_reject', $status === StockRequestStatus::Submitted->value
            && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.request.approve', 'inventory.transfer.approve']));
        $req->setAttribute('can_cancel', in_array($status, [StockRequestStatus::Draft->value, StockRequestStatus::Submitted->value], true)
            && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.request.cancel', 'inventory.transfer.cancel', 'inventory.request.create']));
        $req->setAttribute('can_convert_to_transfer', in_array($status, [StockRequestStatus::Approved->value, StockRequestStatus::PartialTransferred->value], true)
            && $canFulfillSource
            && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.request.approve', 'inventory.transfer.create', 'inventory.transfer.ship']));
        $req->setAttribute('can_create_purchase_request', in_array($status, [StockRequestStatus::Approved->value, StockRequestStatus::PartialTransferred->value], true)
            && $this->isPurchaseRequestIntegrationEnabled()
            && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.request.approve', 'purchase.request.create']));
    }

    private function loadUnitsByVariantIds(int $merchantId, array $variantIds, bool $hasPucTable): Collection
    {
        if ($variantIds === []) {
            return collect();
        }

        $query = DB::table('product_variant_units as pvu')
            ->join('product_variants as pv', 'pv.id', '=', 'pvu.product_variant_id')
            ->join('units as u', 'u.id', '=', 'pvu.unit_id');

        if ($hasPucTable) {
            $query->leftJoin('product_unit_conversions as puc', function ($join) use ($merchantId) {
                $join->on('puc.product_id', '=', 'pv.product_id')
                    ->on('puc.unit_id', '=', 'pvu.unit_id')
                    ->where('puc.merchant_id', '=', $merchantId);
            });
        }

        $convExpr = $hasPucTable ? 'COALESCE(puc.conversion_value, pvu.conversion_value, 1)' : 'COALESCE(pvu.conversion_value, 1)';
        $isBaseExpr = $hasPucTable ? 'COALESCE(puc.is_base, pvu.is_base, false)' : 'COALESCE(pvu.is_base, false)';

        return $query
            ->where('pvu.merchant_id', $merchantId)
            ->where('pvu.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->where(function ($builder) use ($merchantId) {
                $builder->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
            })
            ->where('u.is_active', true)
            ->whereNull('u.deleted_at')
            ->whereIn('pvu.product_variant_id', $variantIds)
            ->select([
                'pvu.product_variant_id',
                'pvu.unit_id',
                'u.name as unit_name',
                'u.code as unit_code',
                DB::raw("{$convExpr} as conversion_rate"),
                DB::raw("{$isBaseExpr} as is_base"),
                'pvu.cost as unit_cost',
            ])
            ->orderByDesc(DB::raw($isBaseExpr))
            ->orderBy('u.name')
            ->get()
            ->groupBy('product_variant_id');
    }

    private function recomputeFulfillmentStatus(StockRequest $req, bool $hasProcuredCol): void
    {
        $req->refresh();
        $req->load('items');

        $allDone = true;
        $anyFulfilled = false;

        foreach ($req->items as $item) {
            $approved = (float) ($item->approved_base_quantity ?? $item->base_quantity);
            $transferred = (float) $item->transferred_base_quantity;
            $procured = $hasProcuredCol ? (float) ($item->procured_base_quantity ?? 0) : 0.0;
            $fulfilled = $transferred + $procured;

            if ($fulfilled > 0.0001) {
                $anyFulfilled = true;
            }
            if (($approved - $fulfilled) > 0.0001) {
                $allDone = false;
            }
        }

        if ($allDone) {
            $req->status = StockRequestStatus::Transferred;
        } elseif ($anyFulfilled) {
            $req->status = StockRequestStatus::PartialTransferred;
        } else {
            $req->status = StockRequestStatus::Approved;
        }

        $req->updated_by = $this->actorId();
        $req->save();
    }

    private function validateBranchAndWarehouses(int $branchId, int $destinationWarehouseId, ?int $sourceWarehouseId, int $merchantId): void
    {
        $branchValid = DB::table('branches')
            ->where('id', $branchId)
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $branchValid) {
            throw ValidationException::withMessages(['branch_id' => 'Cabang peminta tidak valid atau nonaktif.']);
        }

        $destWarehouseValid = DB::table('warehouses')
            ->where('id', $destinationWarehouseId)
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $destWarehouseValid) {
            throw ValidationException::withMessages(['destination_warehouse_id' => 'Gudang tujuan tidak valid atau nonaktif.']);
        }

        $branchConnected = DB::table('branch_warehouses')
            ->where('branch_id', $branchId)
            ->where('warehouse_id', $destinationWarehouseId)
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->exists();

        if (! $branchConnected) {
            throw ValidationException::withMessages(['destination_warehouse_id' => 'Gudang tujuan tidak terhubung dengan cabang peminta.']);
        }

        if ($sourceWarehouseId !== null) {
            if ($sourceWarehouseId === $destinationWarehouseId) {
                throw ValidationException::withMessages(['source_warehouse_id' => 'Gudang penyedia tidak boleh sama dengan gudang tujuan.']);
            }

            $sourceValid = DB::table('warehouses')
                ->where('id', $sourceWarehouseId)
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->exists();

            if (! $sourceValid) {
                throw ValidationException::withMessages(['source_warehouse_id' => 'Gudang penyedia tidak valid atau nonaktif.']);
            }
        }
    }

    private function prepareItems(array $lines, int $merchantId): array
    {
        if (empty($lines)) {
            throw ValidationException::withMessages(['items' => 'Permintaan stok minimal harus memiliki 1 item barang.']);
        }

        $hasPucTable = $this->tableExists('product_unit_conversions');
        $hasProcuredCol = $this->columnExists('stock_request_items', 'procured_base_quantity');
        $seen = [];
        $rows = [];

        foreach ($lines as $i => $line) {
            if (! isset($line['product_variant_id'], $line['unit_id'], $line['unit_quantity'])) {
                throw ValidationException::withMessages(["items.{$i}" => 'Item tidak lengkap.']);
            }

            $variantId = (int) $line['product_variant_id'];
            if (isset($seen[$variantId])) {
                throw ValidationException::withMessages(["items.{$i}.product_variant_id" => 'Produk tersebut sudah ada pada baris lain.']);
            }
            $seen[$variantId] = true;

            $qtyStr = trim((string) $line['unit_quantity']);
            if (! preg_match('/^\d+(\.\d{1,4})?$/', $qtyStr) || (float) $qtyStr <= 0) {
                throw ValidationException::withMessages(["items.{$i}.unit_quantity" => 'Jumlah harus angka lebih besar dari 0 (maksimal 4 desimal).']);
            }

            // Pastikan varian produk aktif & track_stock (termasuk product, raw_material, semi_finished)
            $variantValid = DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('pv.id', $variantId)
                ->where('pv.merchant_id', $merchantId)
                ->where('p.merchant_id', $merchantId)
                ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
                ->where('p.track_stock', true)
                ->where('p.is_active', true)
                ->where('pv.is_active', true)
                ->whereNull('p.deleted_at')
                ->whereNull('pv.deleted_at')
                ->exists();

            if (! $variantValid) {
                throw ValidationException::withMessages(["items.{$i}.product_variant_id" => 'Varian produk tidak valid, nonaktif, atau bukan barang berstok.']);
            }

            $unitQuery = DB::table('product_variant_units as pvu')
                ->join('product_variants as pv', 'pv.id', '=', 'pvu.product_variant_id')
                ->where('pvu.product_variant_id', $variantId)
                ->where('pvu.unit_id', (int) $line['unit_id'])
                ->where('pvu.merchant_id', $merchantId)
                ->where('pvu.is_active', true)
                ->whereNull('pvu.deleted_at');

            if ($hasPucTable) {
                $unitQuery->leftJoin('product_unit_conversions as puc', function ($join) use ($merchantId) {
                    $join->on('puc.product_id', '=', 'pv.product_id')
                        ->on('puc.unit_id', '=', 'pvu.unit_id')
                        ->where('puc.merchant_id', '=', $merchantId);
                });
            }

            $conversion = $hasPucTable
                ? $unitQuery->value(DB::raw('COALESCE(puc.conversion_value, pvu.conversion_value)'))
                : $unitQuery->value('pvu.conversion_value');

            if ($conversion === null || (float) $conversion <= 0) {
                throw ValidationException::withMessages(["items.{$i}.unit_id" => 'Satuan tidak valid untuk varian produk tersebut.']);
            }

            $baseQty = Quantity::toBase($qtyStr, (string) $conversion);

            $row = [
                'merchant_id' => $merchantId,
                'product_variant_id' => $variantId,
                'unit_id' => (int) $line['unit_id'],
                'unit_quantity' => $qtyStr,
                'conversion_rate' => $conversion,
                'base_quantity' => $baseQty,
                'approved_base_quantity' => null,
                'transferred_base_quantity' => 0,
                'notes' => isset($line['notes']) ? trim((string) $line['notes']) : null,
            ];

            if ($hasProcuredCol) {
                $row['procured_base_quantity'] = 0;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    private function lock(int|StockRequest $request, bool $withItems = false): StockRequest
    {
        $id = $request instanceof StockRequest ? $request->id : $request;
        $query = StockRequest::query()->where('merchant_id', $this->requireMerchant());

        if ($withItems) {
            $query->with(['items.productVariant', 'items.unit']);
        }

        /** @var StockRequest $model */
        $model = $query->lockForUpdate()->findOrFail($id);

        return $model;
    }

    private function assertStatus(StockRequest $request, array $allowedStatuses, string $errorMessage): void
    {
        if (! in_array($request->status, $allowedStatuses, true)) {
            throw ValidationException::withMessages(['status' => $errorMessage]);
        }
    }

    private function isPurchaseRequestIntegrationEnabled(): bool
    {
        if (! class_exists(PurchaseRequestService::class)) {
            return false;
        }
        if (! $this->tableExists('purchase_requests') || ! $this->columnExists('purchase_requests', 'stock_request_id')) {
            return false;
        }
        if (! class_exists(PurchaseSettingsResolver::class)) {
            return false;
        }

        try {
            return (bool) app(PurchaseSettingsResolver::class)->get()->requestEnabled;
        } catch (\Throwable) {
            return false;
        }
    }

    private function actorId(): ?int
    {
        $id = auth()->guard('merchant')->id() ?? auth()->id();

        return $id !== null ? (int) $id : null;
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
     * @return array<int, int>|null null = akses semua cabang
     */
    private function accessibleBranchIds(int $merchantId): ?array
    {
        return $this->warehouseAccess->accessibleBranchIds($merchantId);
    }

    private function assertCanAccessBranch(int $merchantId, int $branchId): void
    {
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        if ($accessibleBranchIds === null) {
            return;
        }

        abort_unless(in_array($branchId, $accessibleBranchIds, true), 403, 'Anda tidak memiliki akses ke cabang ini.');
    }

    private function assertCanAccessWarehouse(int $merchantId, int $warehouseId): void
    {
        abort_unless(
            $this->warehouseAccess->canAccessWarehouse($merchantId, $warehouseId),
            403,
            'Anda tidak memiliki akses ke gudang ini.',
        );
    }

    private function assertRequestAccessible(StockRequest $req, ?array $accessibleBranchIds, int $merchantId): void
    {
        if ($accessibleBranchIds === null) {
            return;
        }

        $accessibleWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);
        if ($accessibleWarehouseIds === null) {
            return;
        }

        if ($accessibleBranchIds === [] && $accessibleWarehouseIds === []) {
            abort(403, 'Anda tidak memiliki akses ke permintaan stok ini.');
        }

        if (in_array((int) $req->branch_id, $accessibleBranchIds, true)) {
            return;
        }

        if (in_array((int) $req->destination_warehouse_id, $accessibleWarehouseIds, true)) {
            return;
        }

        if ($req->source_warehouse_id && in_array((int) $req->source_warehouse_id, $accessibleWarehouseIds, true)) {
            return;
        }

        if ($req->source_warehouse_id === null && $this->warehouseAccess->hasDistributionCenterAccess($merchantId, $accessibleWarehouseIds)) {
            return;
        }

        abort(403, 'Anda tidak memiliki akses ke permintaan stok cabang lain.');
    }

    private function resolveMerchantTimezone(): string
    {
        $tz = MerchantContext::get()?->timezone;
        if (is_string($tz) && $tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
            return $tz;
        }

        return 'Asia/Jakarta';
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

    private function warehouseRoleLabel(string $role): string
    {
        return match ($role) {
            'pos_primary' => 'Stok Outlet (POS)',
            'distribution_center' => 'Gudang Pusat (DC)',
            default => 'Gudang Cabang',
        };
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'draft' => 'Draft',
            'submitted' => 'Menunggu Persetujuan',
            'approved' => 'Disetujui (Siap Kirim)',
            'partial_transferred' => 'Dipenuhi Sebagian',
            'transferred' => 'Selesai Dipenuhi',
            'rejected' => 'Ditolak',
            'cancelled' => 'Dibatalkan',
            default => $status,
        };
    }

    private function requireMerchant(): int
    {
        $id = MerchantContext::id();
        abort_unless($id, 403, 'Merchant context is required.');

        return (int) $id;
    }
}
