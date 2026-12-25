<?php

namespace Modules\Inventory\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Support\Quantity;
use Modules\Inventory\Enums\StockRequestStatus;
use Modules\Inventory\Enums\StockTransferStatus;
use Modules\Inventory\Models\StockRequest;
use Modules\Inventory\Models\StockTransfer;
use Modules\Inventory\Support\TransferQuantities;
use Modules\Inventory\Support\UserWarehouseAccess;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Transfer stok antar gudang, dua langkah: kirim lalu terima.
 *
 * Format input (sudah tervalidasi Form Request):
 *   $data  : from_warehouse_id, to_warehouse_id, transfer_date, notes?
 *   $lines : list of [product_variant_id, unit_id, unit_quantity, notes?]
 *
 * Alur uang/stok (semuanya lewat StockService::recordMutation, satu-satunya pintu stok):
 *  - ship()    : mutasi KELUAR di gudang asal. HPP item dibekukan sebesar unit_cost hasil mutasi
 *                (avg_cost asal saat itu).
 *  - receive() : mutasi MASUK di gudang tujuan dengan biaya beku tersebut, sehingga HPP terbawa.
 *                Qty diterima boleh lebih kecil dari yang dikirim; selisih dicatat pada item dan
 *                wajib disertai catatan (barang hilang/rusak di perjalanan, tidak kembali ke asal).
 *  - cancel()  : draft cukup ditandai batal; shipped membalik mutasi keluar (stok kembali ke asal).
 *
 * Semua perubahan berjalan dalam DB::transaction() dengan kunci baris; item selalu diproses
 * berurutan varian agar baris stok dikunci dalam urutan tetap (bebas deadlock).
 */
class StockTransferService
{
    /** Tipe mutasi stok (string, mengikuti konvensi StockService/Inventory). */
    private const MUTATION_OUT = 'transfer_out';

    private const MUTATION_IN = 'transfer_in';

    private const MUTATION_OUT_VOID = 'transfer_out_void';

    /** Alias dokumen pada stock_mutations.reference_type. */
    private const REFERENCE_TYPE = 'stock_transfer';

    public function __construct(
        protected StockService $stockService,
        protected DocumentNumberService $documentNumberService,
        protected ?UserWarehouseAccess $warehouseAccess = null,
        protected ?InventorySettingsResolver $settingsResolver = null,
    ) {
        $this->warehouseAccess ??= app(UserWarehouseAccess::class);
        $this->settingsResolver ??= app(InventorySettingsResolver::class);
    }

    // -------------------------------------------------------
    // Draft
    // -------------------------------------------------------

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();
        $accessibleWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);
        $hasStockRequest = $this->hasStockRequestSchema();
        $hasUsers = $this->tableExists('users');

        $baseQuery = $this->buildBaseQuery($merchantId, $accessibleWarehouseIds)
            ->withCount('items')
            ->with(array_values(array_filter([
                'fromWarehouse:id,name,code',
                'toWarehouse:id,name,code',
                $hasStockRequest ? 'stockRequest:id,document_number' : null,
                $hasUsers ? 'creator:id,name' : null,
                $hasUsers ? 'shipper:id,name' : null,
                $hasUsers ? 'receiver:id,name' : null,
            ])));

        $query = QueryBuilder::for($baseQuery, $request)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId))
            ->allowedSorts(
                AllowedSort::field('id', 'stock_transfers.id'),
                AllowedSort::field('document_number', 'stock_transfers.document_number'),
                AllowedSort::field('transfer_date', 'stock_transfers.transfer_date'),
                AllowedSort::field('status', 'stock_transfers.status'),
                AllowedSort::field('from_warehouse_name', 'fw.name'),
                AllowedSort::field('to_warehouse_name', 'tw.name'),
                AllowedSort::field('created_at', 'stock_transfers.created_at'),
            )
            ->defaultSort('-stock_transfers.id')
            ->getEloquentBuilder();

        $this->applySearchFilter($query, $request, $hasStockRequest);

        $perPage = min(max((int) $request->query('per_page', $request->input('per_page', 15)), 1), 100);
        $paginator = $query->paginate($perPage);

        $this->hydrateListRows($paginator->getCollection(), $merchantId);

        return $paginator;
    }

    public function getSummary(Request $request): array
    {
        $merchantId = $this->requireMerchant();
        $accessibleWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);
        $hasStockRequest = $this->hasStockRequestSchema();

        $baseQuery = $this->buildBaseQuery($merchantId, $accessibleWarehouseIds);
        $filtered = QueryBuilder::for($baseQuery, $request)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId))
            ->getEloquentBuilder();

        $this->applySearchFilter($filtered, $request, $hasStockRequest);

        $hasVarianceCol = $this->columnExists('stock_transfer_items', 'received_base_quantity');
        $varianceExpr = $hasVarianceCol
            ? "COALESCE(SUM(CASE WHEN stock_transfers.status = 'received' AND EXISTS (SELECT 1 FROM stock_transfer_items sti WHERE sti.stock_transfer_id = stock_transfers.id AND COALESCE(sti.received_base_quantity, sti.base_quantity) <> sti.base_quantity) THEN 1 ELSE 0 END), 0)"
            : '0';

        $counts = (clone $filtered)
            ->reorder()
            ->select([])
            ->selectRaw("
                COUNT(*) as total_count,
                COALESCE(SUM(CASE WHEN stock_transfers.status = 'draft' THEN 1 ELSE 0 END), 0) as draft_count,
                COALESCE(SUM(CASE WHEN stock_transfers.status = 'shipped' THEN 1 ELSE 0 END), 0) as shipped_count,
                COALESCE(SUM(CASE WHEN stock_transfers.status = 'received' THEN 1 ELSE 0 END), 0) as received_count,
                COALESCE(SUM(CASE WHEN stock_transfers.status = 'cancelled' THEN 1 ELSE 0 END), 0) as cancelled_count,
                {$varianceExpr} as variance_count
            ")
            ->first();

        return [
            'total_count' => (int) ($counts->total_count ?? 0),
            'draft_count' => (int) ($counts->draft_count ?? 0),
            'shipped_count' => (int) ($counts->shipped_count ?? 0),
            'received_count' => (int) ($counts->received_count ?? 0),
            'cancelled_count' => (int) ($counts->cancelled_count ?? 0),
            'variance_count' => (int) ($counts->variance_count ?? 0),
        ];
    }

    public function streamExportCsv(Request $request): StreamedResponse
    {
        $merchantId = $this->requireMerchant();
        $accessibleWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);
        $hasStockRequest = $this->hasStockRequestSchema();
        $hasUsers = $this->tableExists('users');
        $tz = $this->resolveMerchantTimezone($merchantId);

        $baseQuery = $this->buildBaseQuery($merchantId, $accessibleWarehouseIds)
            ->withCount('items')
            ->with(array_values(array_filter([$hasUsers ? 'creator:id,name' : null])));

        $query = QueryBuilder::for($baseQuery, $request)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId))
            ->allowedSorts(
                AllowedSort::field('id', 'stock_transfers.id'),
                AllowedSort::field('document_number', 'stock_transfers.document_number'),
                AllowedSort::field('transfer_date', 'stock_transfers.transfer_date'),
                AllowedSort::field('status', 'stock_transfers.status'),
                AllowedSort::field('from_warehouse_name', 'fw.name'),
                AllowedSort::field('to_warehouse_name', 'tw.name'),
                AllowedSort::field('created_at', 'stock_transfers.created_at'),
            )
            ->defaultSort('-stock_transfers.id')
            ->getEloquentBuilder();

        $this->applySearchFilter($query, $request, $hasStockRequest);

        $filename = 'transfer-stok-'.now($tz)->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query, $tz) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'No. Dokumen',
                'Tanggal Transfer',
                'Asal Gudang',
                'Tujuan Gudang',
                'Permintaan Stok',
                'Status',
                'Jumlah Item',
                'Catatan',
                'Dibuat Oleh',
                'Waktu Dibuat',
            ]);

            $query->chunk(200, function (Collection $rows) use ($out, $tz) {
                foreach ($rows as $row) {
                    $statusLabel = $row->status instanceof StockTransferStatus
                        ? $row->status->label()
                        : (StockTransferStatus::tryFrom((string) $row->status)?->label() ?? (string) $row->status);

                    fputcsv($out, [
                        $this->sanitizeCsvCell((string) $row->document_number),
                        $row->transfer_date?->toDateString() ?? '',
                        $this->sanitizeCsvCell((string) ($row->from_warehouse_name ?? '')),
                        $this->sanitizeCsvCell((string) ($row->to_warehouse_name ?? '')),
                        $this->sanitizeCsvCell((string) ($row->stock_request_number ?? '')),
                        $statusLabel,
                        (int) ($row->items_count ?? 0),
                        $this->sanitizeCsvCell((string) ($row->notes ?? '')),
                        $this->sanitizeCsvCell((string) ($row->creator?->name ?? '')),
                        $row->created_at ? $row->created_at->timezone($tz)->format('Y-m-d H:i') : '',
                    ]);
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function getInTransit(): Collection
    {
        $merchantId = $this->requireMerchant();
        $allowedWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);

        $query = StockTransfer::query()
            ->where('merchant_id', $merchantId)
            ->where('status', StockTransferStatus::Shipped)
            ->with(['fromWarehouse:id,name,code', 'toWarehouse:id,name,code', 'items.productVariant.product', 'items.unit'])
            ->orderBy('transfer_date')
            ->orderBy('id');

        if ($allowedWarehouseIds !== null) {
            if ($allowedWarehouseIds === []) {
                return collect();
            }
            $query->where(function (Builder $q) use ($allowedWarehouseIds) {
                $q->whereIn('from_warehouse_id', $allowedWarehouseIds)
                    ->orWhereIn('to_warehouse_id', $allowedWarehouseIds);
            });
        }

        return $query->get();
    }

    public function findForCurrentMerchant(int $id): StockTransfer
    {
        $merchantId = $this->requireMerchant();
        $accessibleWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);
        $hasStockRequest = $this->hasStockRequestSchema();
        $hasUsers = $this->tableExists('users');

        $transfer = StockTransfer::query()
            ->where('merchant_id', $merchantId)
            ->with(array_values(array_filter([
                'fromWarehouse:id,name,code',
                'toWarehouse:id,name,code',
                $hasStockRequest ? 'stockRequest:id,document_number' : null,
                $hasUsers ? 'creator:id,name' : null,
                $hasUsers ? 'shipper:id,name' : null,
                $hasUsers ? 'receiver:id,name' : null,
                $hasUsers ? 'canceller:id,name' : null,
                'items.productVariant.product',
                'items.unit',
            ])))
            ->findOrFail($id);

        $this->assertCanAccessTransfer($merchantId, $transfer, $accessibleWarehouseIds);

        return $this->hydrateDetailTransfer($transfer, $merchantId);
    }

    public function getOptions(): array
    {
        $merchantId = $this->requireMerchant();
        $allowedWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);

        $hasSystemOutletCol = $this->columnExists('warehouses', 'is_system_outlet');
        $selectCols = ['id', 'name', 'code'];
        if ($this->columnExists('warehouses', 'type')) {
            $selectCols[] = 'type';
        }
        if ($hasSystemOutletCol) {
            $selectCols[] = 'is_system_outlet';
        }

        $rawWarehouses = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get($selectCols);

        $roleMap = $this->resolveWarehouseRolesMap(
            $merchantId,
            $rawWarehouses->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );

        $allWarehouses = $rawWarehouses->map(function ($w) use ($roleMap, $hasSystemOutletCol) {
            $info = $roleMap[(int) $w->id] ?? ['role' => 'backroom', 'role_label' => 'Gudang Cabang'];

            return [
                'id' => (int) $w->id,
                'name' => $w->name,
                'code' => $w->code ?? null,
                'type' => $w->type ?? 'storage',
                'is_system_outlet' => $hasSystemOutletCol ? (bool) ($w->is_system_outlet ?? false) : false,
                'role' => $info['role'],
                'role_label' => $info['role_label'],
            ];
        })->values();

        if ($allowedWarehouseIds === null) {
            $fromWarehouses = $allWarehouses;
        } else {
            $fromWarehouses = $allWarehouses
                ->filter(fn (array $w) => in_array($w['id'], $allowedWarehouseIds, true))
                ->values();
        }

        return [
            'warehouses' => $allWarehouses,
            'from_warehouses' => $fromWarehouses,
            'has_physical_warehouses' => $allWarehouses->contains(fn (array $w) => ! $w['is_system_outlet']),
            'can_view_cost' => $this->canViewCost(),
            'settings' => [
                'transfer_require_request_from_dc' => $this->settingsResolver->get()->transferRequireRequestFromDc,
            ],
        ];
    }

    /**
     * Daftar Permintaan Stok yang telah disetujui dan masih memiliki sisa pemenuhan,
     * untuk ditarik dari form Buat Transfer Stok (Pull Mode).
     */
    public function getApprovedStockRequests(Request $request): array
    {
        $merchantId = $this->requireMerchant();
        if (! $this->tableExists('stock_requests') || ! $this->tableExists('stock_request_items')) {
            return [];
        }

        $fromWarehouseId = $request->query('from_warehouse_id');
        $fromWarehouseId = is_numeric($fromWarehouseId) && (int) $fromWarehouseId > 0
            ? (int) $fromWarehouseId
            : null;
        $search = trim((string) $request->query('search', ''));
        $limit = min(max((int) $request->query('limit', 30), 1), 50);

        $accessibleWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);
        if ($fromWarehouseId !== null) {
            $this->assertCanAccessWarehouse($merchantId, $fromWarehouseId, 'Anda tidak memiliki akses ke gudang asal ini.');
        }

        $query = StockRequest::query()
            ->where('merchant_id', $merchantId)
            ->whereIn('status', [StockRequestStatus::Approved, StockRequestStatus::PartialTransferred])
            ->with([
                'branch:id,name,code',
                'destinationWarehouse:id,name,code',
                'sourceWarehouse:id,name,code',
                'items.productVariant.product',
                'items.unit',
            ]);

        if ($fromWarehouseId !== null) {
            $query->where('destination_warehouse_id', '!=', $fromWarehouseId)
                ->where(function (Builder $q) use ($fromWarehouseId): void {
                    $q->whereNull('source_warehouse_id')
                        ->orWhere('source_warehouse_id', $fromWarehouseId);
                });
        } elseif ($accessibleWarehouseIds !== null) {
            if ($accessibleWarehouseIds === []) {
                return [];
            }

            $query->where(function (Builder $q) use ($accessibleWarehouseIds): void {
                $q->whereIn('source_warehouse_id', $accessibleWarehouseIds);
                if (count($accessibleWarehouseIds) > 1) {
                    $q->orWhereNull('source_warehouse_id');
                } else {
                    $q->orWhere(function (Builder $sub) use ($accessibleWarehouseIds): void {
                        $sub->whereNull('source_warehouse_id')
                            ->whereNotIn('destination_warehouse_id', $accessibleWarehouseIds);
                    });
                }
            });
        }

        if ($search !== '') {
            $likeOp = $this->likeOperator();
            $pattern = '%'.$this->escapeLike($search).'%';
            $query->where(function (Builder $q) use ($likeOp, $pattern): void {
                $q->whereRaw("document_number {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("COALESCE(notes, '') {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereHas('branch', fn (Builder $b) => $b->whereRaw("name {$likeOp} ? ESCAPE '\\'", [$pattern]))
                    ->orWhereHas('destinationWarehouse', fn (Builder $w) => $w->whereRaw("name {$likeOp} ? ESCAPE '\\'", [$pattern]));
            });
        }

        $requests = $query
            ->orderByDesc('request_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        if ($requests->isEmpty()) {
            return [];
        }

        $hasProcuredCol = $this->columnExists('stock_request_items', 'procured_base_quantity');
        $variantIds = $requests->flatMap(fn (StockRequest $r) => $r->items->pluck('product_variant_id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $sourceWarehouseIds = $fromWarehouseId !== null
            ? [$fromWarehouseId]
            : $requests->pluck('source_warehouse_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        $stockLookup = [];
        if ($sourceWarehouseIds !== [] && $variantIds !== [] && $this->tableExists('warehouse_stocks')) {
            $stockRows = DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->whereIn('warehouse_id', $sourceWarehouseIds)
                ->whereIn('product_variant_id', $variantIds)
                ->get(['warehouse_id', 'product_variant_id', 'quantity']);

            foreach ($stockRows as $row) {
                $stockLookup["{$row->warehouse_id}:{$row->product_variant_id}"] = (float) $row->quantity;
            }
        }

        $result = [];
        foreach ($requests as $req) {
            $effectiveSourceId = $fromWarehouseId ?? ($req->source_warehouse_id ? (int) $req->source_warehouse_id : null);
            $formattedItems = [];

            foreach ($req->items as $item) {
                $approvedBase = (float) ($item->approved_base_quantity ?? $item->base_quantity);
                $fulfilledBase = (float) $item->transferred_base_quantity
                    + ($hasProcuredCol ? (float) ($item->procured_base_quantity ?? 0) : 0.0);
                $remainingBase = max($approvedBase - $fulfilledBase, 0.0);

                if ($remainingBase <= 0.0001) {
                    continue;
                }

                $rate = (float) $item->conversion_rate > 0 ? (float) $item->conversion_rate : 1.0;
                $formattedItems[] = [
                    'stock_request_item_id' => (int) $item->id,
                    'product_variant_id' => (int) $item->product_variant_id,
                    'product_name' => $item->productVariant?->product?->name ?? 'Produk',
                    'variant_name' => $item->productVariant?->name,
                    'sku' => $item->productVariant?->sku ?? '',
                    'unit_id' => (int) $item->unit_id,
                    'unit_name' => $item->unit?->name ?? '',
                    'unit_code' => $item->unit?->code ?? '',
                    'conversion_rate' => $rate,
                    'approved_unit_quantity' => round($approvedBase / $rate, 4),
                    'remaining_unit_quantity' => round($remainingBase / $rate, 4),
                    'remaining_base_quantity' => round($remainingBase, 4),
                    'source_stock_quantity' => $effectiveSourceId !== null
                        ? ($stockLookup["{$effectiveSourceId}:{$item->product_variant_id}"] ?? 0.0)
                        : null,
                    'notes' => $item->notes,
                ];
            }

            if ($formattedItems === []) {
                continue;
            }

            $result[] = [
                'id' => (int) $req->id,
                'document_number' => $req->document_number,
                'branch_id' => (int) $req->branch_id,
                'branch_name' => $req->branch?->name,
                'destination_warehouse_id' => (int) $req->destination_warehouse_id,
                'destination_warehouse_name' => $req->destinationWarehouse?->name,
                'destination_warehouse_code' => $req->destinationWarehouse?->code,
                'source_warehouse_id' => $req->source_warehouse_id ? (int) $req->source_warehouse_id : null,
                'source_warehouse_name' => $req->sourceWarehouse?->name,
                'request_date' => $req->request_date instanceof CarbonInterface
                    ? $req->request_date->toDateString()
                    : ($req->request_date ? substr((string) $req->request_date, 0, 10) : null),
                'expected_date' => $req->expected_date instanceof CarbonInterface
                    ? $req->expected_date->toDateString()
                    : ($req->expected_date ? substr((string) $req->expected_date, 0, 10) : null),
                'status' => $req->status instanceof StockRequestStatus ? $req->status->value : (string) $req->status,
                'notes' => $req->notes,
                'items' => $formattedItems,
            ];
        }

        return $result;
    }

    /**
     * Product yang tersedia di gudang asal untuk combobox transfer stok.
     */
    public function searchProductOptions(
        int $warehouseId,
        string $search,
        int $perPage = 15,
        ?int $selectedVariantId = null,
        ?int $destinationWarehouseId = null,
    ): array {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();

        $warehouseExists = DB::table('warehouses')
            ->where('id', $warehouseId)
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $warehouseExists) {
            return [];
        }

        $hasBarcode = $this->columnExists('product_variant_units', 'barcode');
        $hasPucTable = $this->tableExists('product_unit_conversions');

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
            ->whereExists(function ($stock) use ($merchantId, $warehouseId) {
                $stock->selectRaw('1')
                    ->from('warehouse_stocks as ws')
                    ->whereColumn('ws.product_variant_id', 'pv.id')
                    ->where('ws.merchant_id', $merchantId)
                    ->where('ws.warehouse_id', $warehouseId);
            });

        if ($selectedVariantId !== null) {
            $query->where('pv.id', $selectedVariantId);
        }

        $search = trim($search);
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

        $variantIds = $variants->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all();
        $warehouseIds = array_values(array_unique(array_filter([$warehouseId, $destinationWarehouseId])));
        $stocksByWarehouse = DB::table('warehouse_stocks')
            ->where('merchant_id', $merchantId)
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereIn('product_variant_id', $variantIds)
            ->get(['warehouse_id', 'product_variant_id', 'quantity'])
            ->groupBy('warehouse_id');

        $unitsByVariant = $this->loadUnitsByVariantIds($merchantId, $variantIds, $hasPucTable);

        return $variants->map(function ($variant) use ($unitsByVariant, $stocksByWarehouse, $warehouseId, $destinationWarehouseId, $canViewCost) {
            $sourceStock = ($stocksByWarehouse->get($warehouseId) ?? collect())
                ->firstWhere('product_variant_id', $variant->product_variant_id)?->quantity ?? 0;
            $destinationStock = $destinationWarehouseId
                ? (($stocksByWarehouse->get($destinationWarehouseId) ?? collect())
                    ->firstWhere('product_variant_id', $variant->product_variant_id)?->quantity ?? 0)
                : null;

            return [
                'product_variant_id' => (int) $variant->product_variant_id,
                'product_name' => $variant->product_name,
                'product_type' => $variant->product_type,
                'variant_name' => $variant->variant_name,
                'sku' => $variant->sku,
                'label' => $variant->product_name
                    .($variant->variant_name ? ' / '.$variant->variant_name : '')
                    .' · '.$variant->sku,
                'stock_quantity' => (float) $sourceStock,
                'source_stock_quantity' => (float) $sourceStock,
                'destination_stock_quantity' => $destinationStock === null ? null : (float) $destinationStock,
                'units' => ($unitsByVariant->get((int) $variant->product_variant_id) ?? collect())
                    ->map(fn ($unit) => [
                        'unit_id' => (int) $unit->unit_id,
                        'unit_name' => $unit->unit_name,
                        'unit_code' => $unit->unit_code,
                        'conversion_rate' => (float) $unit->conversion_rate,
                        'is_base' => (bool) $unit->is_base,
                        'unit_cost' => $canViewCost && $unit->unit_cost !== null ? (float) $unit->unit_cost : null,
                    ])
                    ->values()
                    ->all(),
            ];
        })->filter(fn (array $option) => $option['units'] !== [])->values()->all();
    }

    public function create(array $data, array $lines, bool $fromStockRequest = false): StockTransfer
    {
        $merchantId = $this->requireMerchant();

        return DB::transaction(function () use ($data, $lines, $fromStockRequest, $merchantId) {
            $fromWarehouseId = (int) $data['from_warehouse_id'];
            $toWarehouseId = (int) $data['to_warehouse_id'];

            $this->assertCanAccessWarehouse($merchantId, $fromWarehouseId, 'Anda tidak memiliki akses membuat transfer dari gudang asal ini.');
            $this->assertWarehouses($fromWarehouseId, $toWarehouseId, $merchantId);
            if (! $fromStockRequest && $this->settingsResolver->get()->transferRequireRequestFromDc) {
                $this->assertNotManualDcTransfer($fromWarehouseId, $merchantId);
            }
            $items = $this->prepareItems($lines, $merchantId);

            $transfer = new StockTransfer;
            $transfer->fill(array_merge(
                Arr::only($data, ['from_warehouse_id', 'to_warehouse_id', 'transfer_date', 'notes']),
                ['document_number' => $this->documentNumberService->nextStockTransferNumber()],
            ));
            $transfer->save();
            $transfer->items()->createMany($items);

            return $this->findForCurrentMerchant($transfer->id);
        });
    }

    /** Hanya draft; item diganti seluruhnya (belum ada mutasi yang merujuknya). */
    public function update(int|StockTransfer $transfer, array $data, ?array $lines = null): StockTransfer
    {
        $merchantId = $this->requireMerchant();

        return DB::transaction(function () use ($transfer, $data, $lines, $merchantId) {
            $transfer = $this->lock($transfer, withItems: true);
            $this->assertDraft($transfer);
            $this->assertCanAccessWarehouse($merchantId, (int) $transfer->from_warehouse_id, 'Anda tidak memiliki akses mengubah transfer dari gudang asal ini.');

            if ($transfer->stock_request_id !== null) {
                $incomingFrom = array_key_exists('from_warehouse_id', $data)
                    ? (int) $data['from_warehouse_id']
                    : (int) $transfer->from_warehouse_id;
                $incomingTo = array_key_exists('to_warehouse_id', $data)
                    ? (int) $data['to_warehouse_id']
                    : (int) $transfer->to_warehouse_id;

                if ($incomingFrom !== (int) $transfer->from_warehouse_id) {
                    throw ValidationException::withMessages([
                        'from_warehouse_id' => 'Gudang asal transfer yang terhubung Permintaan Stok tidak boleh diubah. Hapus draft ini lalu buat ulang dari Permintaan Stok.',
                    ]);
                }
                if ($incomingTo !== (int) $transfer->to_warehouse_id) {
                    throw ValidationException::withMessages([
                        'to_warehouse_id' => 'Gudang tujuan transfer yang terhubung Permintaan Stok tidak boleh diubah. Hapus draft ini lalu buat ulang dari Permintaan Stok.',
                    ]);
                }

                if ($lines !== null && ! $this->transferLinesMatchExisting($transfer, $lines)) {
                    throw ValidationException::withMessages([
                        'items' => 'Item transfer yang dibuat dari Permintaan Stok tidak boleh diubah agar kuota pemenuhan tetap sinkron. Hapus draft ini lalu buat ulang dari Permintaan Stok.',
                    ]);
                }

                $transfer->fill([
                    'transfer_date' => $data['transfer_date'],
                    'notes' => array_key_exists('notes', $data) ? $data['notes'] : $transfer->notes,
                ])->save();

                return $this->findForCurrentMerchant($transfer->id);
            }

            $fromWarehouseId = (int) ($data['from_warehouse_id'] ?? $transfer->from_warehouse_id);
            $toWarehouseId = (int) ($data['to_warehouse_id'] ?? $transfer->to_warehouse_id);

            $this->assertCanAccessWarehouse($merchantId, $fromWarehouseId, 'Anda tidak memiliki akses membuat transfer dari gudang asal ini.');
            $this->assertWarehouses($fromWarehouseId, $toWarehouseId, $merchantId);
            $items = $this->prepareItems($lines ?? [], $merchantId);

            $transfer->fill([
                'from_warehouse_id' => $fromWarehouseId,
                'to_warehouse_id' => $toWarehouseId,
                'transfer_date' => $data['transfer_date'],
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $transfer->notes,
            ])->save();
            $transfer->items()->delete();
            $transfer->items()->createMany($items);

            return $this->findForCurrentMerchant($transfer->id);
        });
    }

    public function delete(int|StockTransfer $transfer): void
    {
        $merchantId = $this->requireMerchant();

        DB::transaction(function () use ($transfer, $merchantId) {
            $transfer = $this->lock($transfer, withItems: true);
            $this->assertDraft($transfer);
            $this->assertCanAccessWarehouse($merchantId, (int) $transfer->from_warehouse_id, 'Anda tidak memiliki akses menghapus draft transfer dari gudang asal ini.');

            $stockRequestId = $transfer->stock_request_id ? (int) $transfer->stock_request_id : null;
            $revertedBaseByVariant = $this->aggregateBaseQuantityByVariant($transfer);

            $transfer->delete(); // soft delete

            if ($stockRequestId !== null && $revertedBaseByVariant !== []) {
                app(StockRequestService::class)->rollbackTransferFulfillment($stockRequestId, $revertedBaseByVariant);
            }
        });
    }

    // -------------------------------------------------------
    // Kirim, terima, batal
    // -------------------------------------------------------

    /** Kirim: stok keluar dari gudang asal dan HPP dibekukan. */
    public function ship(int|StockTransfer $transfer): StockTransfer
    {
        $merchantId = $this->requireMerchant();

        return DB::transaction(function () use ($transfer, $merchantId) {
            $transfer = $this->lock($transfer, withItems: true);
            $this->assertCanAccessWarehouse($merchantId, (int) $transfer->from_warehouse_id, 'Anda tidak memiliki akses mengirim transfer dari gudang asal ini.');

            if (! $transfer->status->canShip()) {
                throw ValidationException::withMessages(['status' => 'Hanya transfer berstatus draft yang dapat dikirim.']);
            }
            if ($transfer->items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Transfer harus memiliki minimal satu item.']);
            }

            $tz = $this->resolveMerchantTimezone($merchantId);
            $todayStr = now($tz)->toDateString();
            $transferDateStr = $transfer->transfer_date?->toDateString();
            $mutatedAt = ($transferDateStr === null || $transferDateStr === $todayStr)
                ? now('UTC')
                : Carbon::parse($transferDateStr, $tz)->endOfDay()->utc();

            foreach ($this->ordered($transfer) as $item) {
                $mutation = $this->stockService->recordMutation(
                    warehouseId: (int) $transfer->from_warehouse_id,
                    productVariantId: (int) $item->product_variant_id,
                    baseQuantity: -((float) $item->base_quantity),
                    mutationType: self::MUTATION_OUT,
                    referenceType: self::REFERENCE_TYPE,
                    referenceId: (int) $transfer->id,
                    referenceNumber: $transfer->document_number,
                    notes: $item->notes ?: $transfer->notes,
                    mutatedAt: $mutatedAt,
                );

                // Biaya keluar = avg_cost gudang asal saat ini; dibekukan sebagai biaya masuk di tujuan.
                $item->forceFill(['unit_cost' => number_format((float) $mutation->unit_cost, 4, '.', '')])->save();
            }

            $transfer->forceFill([
                'status' => StockTransferStatus::Shipped,
                'shipped_at' => now(),
                'shipped_by' => auth()->guard('merchant')->id(),
                'updated_by' => auth()->guard('merchant')->id(),
            ])->save();

            return $this->findForCurrentMerchant($transfer->id);
        });
    }

    /**
     * Terima: stok masuk di gudang tujuan.
     *
     * @param  array<int,mixed>  $received  id item transfer => qty diterima (satuan dasar). Item yang
     *                                      tidak disebut dianggap diterima PENUH sebesar yang dikirim.
     * @param  string|null  $notes  wajib bila ada qty diterima yang berbeda dari yang dikirim
     * @param  array<int,mixed>  $receivedUnits  id item transfer => qty diterima dalam unit_id item terkait
     */
    public function receive(
        int|StockTransfer $transfer,
        array $received = [],
        ?string $notes = null,
        array $receivedUnits = [],
    ): StockTransfer {
        $merchantId = $this->requireMerchant();

        return DB::transaction(function () use ($transfer, $received, $notes, $receivedUnits, $merchantId) {
            $transfer = $this->lock($transfer, withItems: true);
            $this->assertCanAccessWarehouse($merchantId, (int) $transfer->to_warehouse_id, 'Anda tidak memiliki akses menerima barang di gudang tujuan ini.');

            if (! $transfer->status->canReceive()) {
                throw ValidationException::withMessages(['status' => 'Hanya transfer berstatus dikirim yang dapat diterima.']);
            }

            $itemIds = $transfer->items->pluck('id')->all();
            $unknown = array_diff(array_map('intval', array_keys($received)), $itemIds);
            if ($unknown !== []) {
                throw ValidationException::withMessages(['received' => 'Ada item yang bukan bagian dari transfer ini.']);
            }
            $unknownUnits = array_diff(array_map('intval', array_keys($receivedUnits)), $itemIds);
            if ($unknownUnits !== []) {
                throw ValidationException::withMessages(['received_units' => 'Ada item yang bukan bagian dari transfer ini.']);
            }

            // Hitung dan validasi semua qty dulu; belum ada mutasi yang ditulis.
            $plans = [];
            $hasVariance = false;
            foreach ($transfer->items as $item) {
                $fromUnitField = array_key_exists($item->id, $receivedUnits)
                    || array_key_exists((string) $item->id, $receivedUnits);
                $rawUnitVal = $receivedUnits[$item->id] ?? $receivedUnits[(string) $item->id] ?? null;

                if ($fromUnitField && $rawUnitVal !== null && $rawUnitVal !== '') {
                    $unitQtyStr = trim((string) $rawUnitVal);
                    if (! preg_match('/^\d+(\.\d{1,4})?$/', $unitQtyStr)) {
                        throw ValidationException::withMessages([
                            "received_units.{$item->id}" => 'Jumlah diterima harus angka tidak negatif (maksimal 4 desimal).',
                        ]);
                    }
                    try {
                        $baseStr = bccomp($unitQtyStr, '0', 4) === 0
                            ? '0.0000'
                            : Quantity::toBase($unitQtyStr, (string) $item->conversion_rate);
                        $qty = TransferQuantities::received((string) $item->base_quantity, $baseStr);
                    } catch (InvalidArgumentException $e) {
                        throw ValidationException::withMessages(["received_units.{$item->id}" => $e->getMessage()]);
                    }
                } else {
                    $rawBaseVal = $received[$item->id] ?? $received[(string) $item->id] ?? null;
                    try {
                        $qty = TransferQuantities::received((string) $item->base_quantity, $rawBaseVal);
                    } catch (InvalidArgumentException $e) {
                        throw ValidationException::withMessages(["received.{$item->id}" => $e->getMessage()]);
                    }
                }

                $variance = TransferQuantities::variance((string) $item->base_quantity, $qty);
                $hasVariance = $hasVariance || bccomp($variance, '0', 4) > 0;
                $plans[$item->id] = ['received' => $qty, 'variance' => $variance];
            }

            if ($hasVariance && trim((string) $notes) === '') {
                throw ValidationException::withMessages(['receive_notes' => 'Catatan wajib diisi bila qty diterima berbeda dari qty dikirim.']);
            }

            foreach ($this->ordered($transfer) as $item) {
                $plan = $plans[$item->id];

                if (bccomp($plan['received'], '0', 4) > 0) {
                    $mutationIn = $this->stockService->recordMutation(
                        warehouseId: (int) $transfer->to_warehouse_id,
                        productVariantId: (int) $item->product_variant_id,
                        baseQuantity: (float) $plan['received'],
                        mutationType: self::MUTATION_IN,
                        // Biaya beku saat kirim: HPP terbawa, tidak berubah akibat perpindahan.
                        incomingUnitCost: (float) $item->unit_cost,
                        referenceType: self::REFERENCE_TYPE,
                        referenceId: (int) $transfer->id,
                        referenceNumber: $transfer->document_number,
                        notes: $item->notes ?: $transfer->notes,
                    );

                    app(StockBatchService::class)->propagateFromTransferOut(
                        transferId: (int) $transfer->id,
                        toWarehouseId: (int) $transfer->to_warehouse_id,
                        productVariantId: (int) $item->product_variant_id,
                        receivedQuantity: (float) $plan['received'],
                        incomingUnitCost: (float) $item->unit_cost,
                        incomingMutationId: (int) $mutationIn->id,
                        notes: $item->notes ?: $transfer->notes,
                    );
                }

                $item->forceFill([
                    'received_base_quantity' => $plan['received'],
                    'variance_base_quantity' => $plan['variance'],
                ])->save();
            }

            $transfer->forceFill([
                'status' => StockTransferStatus::Received,
                'received_at' => now(),
                'received_by' => auth()->guard('merchant')->id(),
                'receive_notes' => $notes,
                'updated_by' => auth()->guard('merchant')->id(),
            ])->save();

            return $this->findForCurrentMerchant($transfer->id);
        });
    }

    /**
     * Batal. Draft: cukup ditandai. Shipped: mutasi keluar dibalik (stok kembali ke gudang asal
     * dengan biaya beku saat kirim). Yang sudah diterima tidak dapat dibatalkan.
     */
    public function cancel(int|StockTransfer $transfer, string $reason): StockTransfer
    {
        $merchantId = $this->requireMerchant();

        return DB::transaction(function () use ($transfer, $reason, $merchantId) {
            $transfer = $this->lock($transfer, withItems: true);

            if ($transfer->status === StockTransferStatus::Draft) {
                $accessibleWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);
                $this->assertCanAccessTransfer($merchantId, $transfer, $accessibleWarehouseIds, 'Anda tidak memiliki akses membatalkan draft transfer ini.');
            } else {
                $this->assertCanAccessWarehouse($merchantId, (int) $transfer->from_warehouse_id, 'Anda tidak memiliki akses membatalkan transfer yang sedang dikirim dari gudang asal ini.');
            }

            if (! $transfer->status->canBeCancelled()) {
                throw ValidationException::withMessages(['status' => 'Transfer pada status ini tidak dapat dibatalkan.']);
            }

            if ($transfer->status === StockTransferStatus::Shipped) {
                foreach ($this->ordered($transfer) as $item) {
                    $mutationVoid = $this->stockService->recordMutation(
                        warehouseId: (int) $transfer->from_warehouse_id,
                        productVariantId: (int) $item->product_variant_id,
                        baseQuantity: (float) $item->base_quantity, // pembalik: bertanda positif
                        mutationType: self::MUTATION_OUT_VOID,
                        incomingUnitCost: (float) $item->unit_cost,
                        referenceType: self::REFERENCE_TYPE,
                        referenceId: (int) $transfer->id,
                        referenceNumber: $transfer->document_number,
                        notes: "Batal: {$reason}",
                    );

                    app(StockBatchService::class)->restoreFromTransferOut(
                        transferId: (int) $transfer->id,
                        productVariantId: (int) $item->product_variant_id,
                        reversalMutationId: (int) $mutationVoid->id,
                    );
                }
            }

            $transfer->forceFill([
                'status' => StockTransferStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => auth()->guard('merchant')->id(),
                'cancel_reason' => $reason,
                'updated_by' => auth()->guard('merchant')->id(),
            ])->save();

            if ($transfer->stock_request_id !== null) {
                $revertedBaseByVariant = $this->aggregateBaseQuantityByVariant($transfer);
                if ($revertedBaseByVariant !== []) {
                    app(StockRequestService::class)->rollbackTransferFulfillment(
                        (int) $transfer->stock_request_id,
                        $revertedBaseByVariant,
                    );
                }
            }

            return $this->findForCurrentMerchant($transfer->id);
        });
    }

    // -------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------

    /**
     * Validasi baris input dan ubah menjadi atribut item. Mendukung product, raw_material,
     * dan semi_finished serta konversi unit dari product_unit_conversions / product_variant_units.
     *
     * @return list<array<string,mixed>>
     */
    private function prepareItems(array $lines, int $merchantId): array
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['items' => 'Transfer harus memiliki minimal satu item.']);
        }

        $lines = array_values($lines);
        $variantIds = array_values(array_unique(array_map(static fn (array $l): int => (int) $l['product_variant_id'], $lines)));
        $hasPucTable = $this->tableExists('product_unit_conversions');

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

        $convExpr = $hasPucTable
            ? 'COALESCE(puc.conversion_value, pvu.conversion_value, 1)'
            : 'COALESCE(pvu.conversion_value, 1)';

        $units = $unitQuery
            ->whereIn('pvu.product_variant_id', $variantIds)
            ->where('pvu.merchant_id', $merchantId)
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
            ->get([
                'pvu.product_variant_id',
                'pvu.unit_id',
                DB::raw("{$convExpr} as conversion_value"),
            ])
            ->keyBy(fn (object $row): string => $row->product_variant_id.':'.$row->unit_id);

        $rows = [];
        $seen = [];
        foreach ($lines as $i => $line) {
            $key = (int) $line['product_variant_id'].':'.(int) $line['unit_id'];

            $unit = $units->get($key);
            if ($unit === null || (float) $unit->conversion_value <= 0) {
                throw ValidationException::withMessages([
                    "items.{$i}.unit_id" => 'Satuan tidak tersedia untuk varian produk yang dipilih.',
                ]);
            }
            if (isset($seen[$key])) {
                throw ValidationException::withMessages([
                    "items.{$i}.product_variant_id" => 'Produk dengan satuan yang sama sudah ada pada baris lain.',
                ]);
            }
            $seen[$key] = true;

            $quantity = trim((string) ($line['unit_quantity'] ?? ''));
            if (! preg_match('/^\d+(\.\d{1,4})?$/', $quantity) || bccomp($quantity, '0', 4) <= 0) {
                throw ValidationException::withMessages([
                    "items.{$i}.unit_quantity" => 'Jumlah harus angka lebih besar dari 0 (maksimal 4 desimal).',
                ]);
            }

            try {
                $base = Quantity::toBase($quantity, (string) $unit->conversion_value);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(["items.{$i}.unit_quantity" => $e->getMessage()]);
            }

            $rows[] = [
                'product_variant_id' => (int) $line['product_variant_id'],
                'unit_id' => (int) $line['unit_id'],
                'unit_quantity' => $quantity,
                'conversion_rate' => (string) $unit->conversion_value,
                'base_quantity' => $base,
                'notes' => $line['notes'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * Isi Ulang Cepat (1-Langkah) khusus antar-gudang dalam SATU cabang yang sama
     * (mis. Gudang Cabang <-> Stok Outlet (POS)).
     *
     * Tetap membuat dokumen StockTransfer resmi (status = received) serta dua mutasi
     * atomik transfer_out & transfer_in dalam 1 DB::transaction() dengan HPP terbawa.
     */
    public function quickInternalTransfer(
        int $fromWarehouseId,
        int $toWarehouseId,
        int $productVariantId,
        ?int $unitId,
        float $unitQuantity,
        ?string $notes = null,
    ): StockTransfer {
        $merchantId = $this->requireMerchant();
        $this->assertWarehouses($fromWarehouseId, $toWarehouseId, $merchantId);

        // Wajib berbagi minimal 1 cabang aktif agar transfer lintas-cabang / dari DC tetap 2-langkah (In-Transit).
        $sharesActiveBranch = DB::table('branch_warehouses as bw_from')
            ->join('branch_warehouses as bw_to', function ($join) use ($merchantId, $toWarehouseId) {
                $join->on('bw_to.branch_id', '=', 'bw_from.branch_id')
                    ->where('bw_to.merchant_id', '=', $merchantId)
                    ->where('bw_to.warehouse_id', '=', $toWarehouseId)
                    ->where('bw_to.is_active', '=', true);
            })
            ->join('branches as b', 'b.id', '=', 'bw_from.branch_id')
            ->where('bw_from.merchant_id', $merchantId)
            ->where('bw_from.warehouse_id', $fromWarehouseId)
            ->where('bw_from.is_active', true)
            ->where('b.merchant_id', $merchantId)
            ->where('b.is_active', true)
            ->whereNull('b.deleted_at')
            ->exists();

        if (! $sharesActiveBranch) {
            throw ValidationException::withMessages([
                'to_warehouse_id' => 'Isi ulang cepat 1-langkah hanya berlaku antar-gudang dalam cabang yang sama (mis. Gudang Cabang ↔ Stok Outlet (POS)). Untuk pengiriman antar-cabang atau dari Gudang Pusat, gunakan Transfer Stok 2-langkah.',
            ]);
        }

        $unitQuery = DB::table('product_variant_units as pvu')
            ->join('product_variants as pv', 'pv.id', '=', 'pvu.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('pvu.merchant_id', $merchantId)
            ->where('pvu.product_variant_id', $productVariantId)
            ->where('pvu.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->where('pv.merchant_id', $merchantId)
            ->whereNull('pv.deleted_at')
            ->where('p.merchant_id', $merchantId)
            ->where('p.track_stock', true)
            ->whereNull('p.deleted_at');

        if ($unitId !== null) {
            $unitQuery->where('pvu.unit_id', $unitId);
        } else {
            $unitQuery->where('pvu.is_base', true);
        }

        $unitRow = $unitQuery->first(['pvu.unit_id', 'pvu.conversion_value']);
        if (! $unitRow) {
            throw ValidationException::withMessages([
                'unit_id' => 'Satuan produk tidak valid atau produk tidak melacak stok.',
            ]);
        }

        $conversionRate = (float) $unitRow->conversion_value;
        $baseQuantity = round($unitQuantity * $conversionRate, 4);
        if ($baseQuantity <= 0.0) {
            throw ValidationException::withMessages([
                'unit_quantity' => 'Jumlah isi ulang harus lebih besar dari 0.',
            ]);
        }

        return DB::transaction(function () use (
            $merchantId,
            $fromWarehouseId,
            $toWarehouseId,
            $productVariantId,
            $unitRow,
            $unitQuantity,
            $conversionRate,
            $baseQuantity,
            $notes,
        ): StockTransfer {
            $now = now();
            $userId = auth()->guard('merchant')->id();
            $cleanNotes = trim((string) $notes) !== '' ? trim((string) $notes) : 'Isi ulang cepat dalam cabang';

            // DEC-07: Pre-lock baris warehouse_stocks secara deterministik (warehouse_id ASC)
            // agar dua transfer berlawanan arah secara bersamaan tidak dapat saling deadlock.
            $orderedWarehouses = [$fromWarehouseId, $toWarehouseId];
            sort($orderedWarehouses);
            foreach ($orderedWarehouses as $whId) {
                DB::table('warehouse_stocks')->insertOrIgnore([
                    'merchant_id' => $merchantId,
                    'warehouse_id' => $whId,
                    'product_variant_id' => $productVariantId,
                    'quantity' => 0,
                    'avg_cost' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                DB::table('warehouse_stocks')
                    ->where('merchant_id', $merchantId)
                    ->where('warehouse_id', $whId)
                    ->where('product_variant_id', $productVariantId)
                    ->lockForUpdate()
                    ->first();
            }

            $transfer = new StockTransfer;
            $transfer->forceFill([
                'merchant_id' => $merchantId,
                'document_number' => $this->documentNumberService->nextStockTransferNumber(),
                'from_warehouse_id' => $fromWarehouseId,
                'to_warehouse_id' => $toWarehouseId,
                'transfer_date' => $now->toDateString(),
                'status' => StockTransferStatus::Received,
                'notes' => $cleanNotes,
                'shipped_at' => $now,
                'shipped_by' => $userId,
                'received_at' => $now,
                'received_by' => $userId,
                'created_by' => $userId,
                'updated_by' => $userId,
            ])->save();

            $mutationOut = $this->stockService->recordMutation(
                warehouseId: $fromWarehouseId,
                productVariantId: $productVariantId,
                baseQuantity: -$baseQuantity,
                mutationType: self::MUTATION_OUT,
                referenceType: self::REFERENCE_TYPE,
                referenceId: (int) $transfer->id,
                referenceNumber: $transfer->document_number,
                notes: $cleanNotes,
                mutatedAt: $now,
            );

            $unitCost = (float) $mutationOut->unit_cost;

            $mutationIn = $this->stockService->recordMutation(
                warehouseId: $toWarehouseId,
                productVariantId: $productVariantId,
                baseQuantity: $baseQuantity,
                mutationType: self::MUTATION_IN,
                incomingUnitCost: $unitCost,
                referenceType: self::REFERENCE_TYPE,
                referenceId: (int) $transfer->id,
                referenceNumber: $transfer->document_number,
                notes: $cleanNotes,
                mutatedAt: $now,
            );

            app(StockBatchService::class)->propagateFromTransferOut(
                transferId: (int) $transfer->id,
                toWarehouseId: $toWarehouseId,
                productVariantId: $productVariantId,
                receivedQuantity: $baseQuantity,
                incomingUnitCost: $unitCost,
                incomingMutationId: (int) $mutationIn->id,
                notes: $cleanNotes,
            );

            $item = $transfer->items()->create([
                'merchant_id' => $merchantId,
                'product_variant_id' => $productVariantId,
                'unit_id' => (int) $unitRow->unit_id,
                'unit_quantity' => number_format($unitQuantity, 4, '.', ''),
                'conversion_rate' => number_format($conversionRate, 6, '.', ''),
                'base_quantity' => number_format($baseQuantity, 4, '.', ''),
                'notes' => $cleanNotes,
            ]);

            $item->forceFill([
                'received_base_quantity' => number_format($baseQuantity, 4, '.', ''),
                'variance_base_quantity' => '0.0000',
                'unit_cost' => number_format($unitCost, 4, '.', ''),
            ])->save();

            return $transfer->load(['fromWarehouse:id,name,code', 'toWarehouse:id,name,code', 'items']);
        });
    }

    /** Kedua gudang milik merchant, aktif, dan berbeda. */
    private function assertWarehouses(int $fromId, int $toId, int $merchantId): void
    {
        if ($fromId === $toId) {
            throw ValidationException::withMessages(['to_warehouse_id' => 'Gudang tujuan harus berbeda dari gudang asal.']);
        }

        $found = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->whereIn('id', [$fromId, $toId])
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->pluck('id')
            ->map(fn ($id) => (int) $id);

        foreach (['from_warehouse_id' => $fromId, 'to_warehouse_id' => $toId] as $field => $id) {
            if (! $found->contains($id)) {
                throw ValidationException::withMessages([$field => 'Gudang tidak aktif atau bukan bagian dari merchant ini.']);
            }
        }
    }

    private function assertNotManualDcTransfer(int $fromWarehouseId, int $merchantId): void
    {
        if (! $this->columnExists('warehouses', 'type')) {
            return;
        }

        $type = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('id', $fromWarehouseId)
            ->value('type');

        if ($type === 'distribution_center') {
            throw ValidationException::withMessages([
                'from_warehouse_id' => 'Kebijakan merchant mewajibkan transfer keluar dari Gudang Pusat (DC) dibuat dari Permintaan Stok yang telah disetujui.',
            ]);
        }
    }

    /** Item berurutan (varian, id): baris stok selalu dikunci dalam urutan yang sama. */
    private function ordered(StockTransfer $transfer): Collection
    {
        return $transfer->items->sortBy([['product_variant_id', 'asc'], ['id', 'asc']])->values();
    }

    private function assertDraft(StockTransfer $transfer): void
    {
        if (! $transfer->status->isEditable()) {
            throw ValidationException::withMessages(['status' => 'Dokumen hanya dapat diubah saat berstatus draft.']);
        }
    }

    /** Kunci baris dan baca ulang (status model dari pemanggil bisa sudah basi). */
    private function lock(int|StockTransfer $transfer, bool $withItems = false): StockTransfer
    {
        $id = $transfer instanceof StockTransfer ? $transfer->getKey() : $transfer;

        $query = StockTransfer::query()->where('merchant_id', $this->requireMerchant())->lockForUpdate();
        if ($withItems) {
            $query->with('items');
        }

        return $query->findOrFail($id);
    }

    /** @return array<int, string> */
    private function aggregateBaseQuantityByVariant(StockTransfer $transfer): array
    {
        $map = [];
        foreach ($transfer->items as $item) {
            $vid = (int) $item->product_variant_id;
            $map[$vid] = bcadd($map[$vid] ?? '0', (string) $item->base_quantity, 4);
        }

        return $map;
    }

    private function requireMerchant(): int
    {
        abort_unless(MerchantContext::check(), 403, 'Merchant context is required.');

        return (int) MerchantContext::id();
    }

    private function buildBaseQuery(int $merchantId, ?array $accessibleWarehouseIds): Builder
    {
        $hasStockRequest = $this->hasStockRequestSchema();

        $query = StockTransfer::query()
            ->leftJoin('warehouses as fw', function ($join) use ($merchantId) {
                $join->on('fw.id', '=', 'stock_transfers.from_warehouse_id')
                    ->where('fw.merchant_id', '=', $merchantId)
                    ->whereNull('fw.deleted_at');
            })
            ->leftJoin('warehouses as tw', function ($join) use ($merchantId) {
                $join->on('tw.id', '=', 'stock_transfers.to_warehouse_id')
                    ->where('tw.merchant_id', '=', $merchantId)
                    ->whereNull('tw.deleted_at');
            })
            ->where('stock_transfers.merchant_id', $merchantId);

        if ($hasStockRequest) {
            $query->leftJoin('stock_requests as sr', function ($join) use ($merchantId) {
                $join->on('sr.id', '=', 'stock_transfers.stock_request_id')
                    ->where('sr.merchant_id', '=', $merchantId)
                    ->whereNull('sr.deleted_at');
            });
        }

        $selects = [
            'stock_transfers.*',
            'fw.name as from_warehouse_name',
            'tw.name as to_warehouse_name',
            $hasStockRequest ? 'sr.document_number as stock_request_number' : DB::raw('NULL as stock_request_number'),
        ];

        $query->select($selects);
        $this->applyBranchVisibilityScope($query, $merchantId, $accessibleWarehouseIds);

        return $query;
    }

    private function buildAllowedFilters(int $merchantId): array
    {
        $hasStockRequestCol = $this->columnExists('stock_transfers', 'stock_request_id');

        $filters = [
            AllowedFilter::exact('status', 'stock_transfers.status'),
            AllowedFilter::exact('from_warehouse_id', 'stock_transfers.from_warehouse_id'),
            AllowedFilter::exact('to_warehouse_id', 'stock_transfers.to_warehouse_id'),
            AllowedFilter::callback('date_from', function (Builder $query, $value): void {
                $date = trim((string) $value);
                if ($date !== '') {
                    $query->whereDate('stock_transfers.transfer_date', '>=', $date);
                }
            }),
            AllowedFilter::callback('date_to', function (Builder $query, $value): void {
                $date = trim((string) $value);
                if ($date !== '') {
                    $query->whereDate('stock_transfers.transfer_date', '<=', $date);
                }
            }),
        ];

        if ($hasStockRequestCol) {
            $filters[] = AllowedFilter::exact('stock_request_id', 'stock_transfers.stock_request_id');
        }

        return $filters;
    }

    private function applySearchFilter(Builder $query, Request $request, bool $hasStockRequest): void
    {
        $search = trim((string) ($request->input('filter.search') ?? $request->query('search', '')));
        if ($search === '') {
            return;
        }

        $likeOp = $this->likeOperator();
        $pattern = '%'.$this->escapeLike($search).'%';

        $query->where(function (Builder $q) use ($likeOp, $pattern, $hasStockRequest): void {
            $q->whereRaw("stock_transfers.document_number {$likeOp} ? ESCAPE '\\'", [$pattern])
                ->orWhereRaw("COALESCE(stock_transfers.notes, '') {$likeOp} ? ESCAPE '\\'", [$pattern])
                ->orWhereRaw("COALESCE(fw.name, '') {$likeOp} ? ESCAPE '\\'", [$pattern])
                ->orWhereRaw("COALESCE(tw.name, '') {$likeOp} ? ESCAPE '\\'", [$pattern]);

            if ($hasStockRequest) {
                $q->orWhereRaw("COALESCE(sr.document_number, '') {$likeOp} ? ESCAPE '\\'", [$pattern]);
            }
        });
    }

    private function hydrateListRows(Collection $rows, int $merchantId): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $warehouseIds = $rows
            ->flatMap(fn ($row) => [(int) $row->from_warehouse_id, (int) $row->to_warehouse_id])
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $roleMap = $this->resolveWarehouseRolesMap($merchantId, $warehouseIds);

        $receivedIds = $rows
            ->filter(function ($row): bool {
                $status = $row->status instanceof StockTransferStatus ? $row->status->value : (string) $row->status;

                return $status === StockTransferStatus::Received->value;
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $varianceIds = [];
        if ($receivedIds !== [] && $this->columnExists('stock_transfer_items', 'received_base_quantity')) {
            $varianceIds = DB::table('stock_transfer_items')
                ->whereIn('stock_transfer_id', $receivedIds)
                ->whereRaw('COALESCE(received_base_quantity, base_quantity) <> base_quantity')
                ->distinct()
                ->pluck('stock_transfer_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }
        $varianceLookup = array_flip($varianceIds);

        $accessibleWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);

        foreach ($rows as $row) {
            $fromRole = $roleMap[(int) $row->from_warehouse_id] ?? ['role' => 'backroom', 'role_label' => 'Gudang Cabang'];
            $toRole = $roleMap[(int) $row->to_warehouse_id] ?? ['role' => 'backroom', 'role_label' => 'Gudang Cabang'];

            $row->fromWarehouseRole = $fromRole['role'];
            $row->fromWarehouseRoleLabel = $fromRole['role_label'];
            $row->toWarehouseRole = $toRole['role'];
            $row->toWarehouseRoleLabel = $toRole['role_label'];
            $row->hasVariance = isset($varianceLookup[(int) $row->id]);
            $this->attachActionFlags($row, $accessibleWarehouseIds);
        }
    }

    private function hydrateDetailTransfer(StockTransfer $transfer, int $merchantId): StockTransfer
    {
        $canViewCost = $this->canViewCost();
        $accessibleWarehouseIds = $this->warehouseAccess->accessibleWarehouseIds($merchantId);
        $roleMap = $this->resolveWarehouseRolesMap(
            $merchantId,
            [(int) $transfer->from_warehouse_id, (int) $transfer->to_warehouse_id],
        );

        $fromRole = $roleMap[(int) $transfer->from_warehouse_id] ?? ['role' => 'backroom', 'role_label' => 'Gudang Cabang'];
        $toRole = $roleMap[(int) $transfer->to_warehouse_id] ?? ['role' => 'backroom', 'role_label' => 'Gudang Cabang'];

        $transfer->fromWarehouseRole = $fromRole['role'];
        $transfer->fromWarehouseRoleLabel = $fromRole['role_label'];
        $transfer->toWarehouseRole = $toRole['role'];
        $transfer->toWarehouseRoleLabel = $toRole['role_label'];
        $transfer->canViewCost = $canViewCost;
        $this->attachActionFlags($transfer, $accessibleWarehouseIds);

        if ($transfer->items->isEmpty()) {
            return $transfer;
        }

        $variantIds = $transfer->items->pluck('product_variant_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $hasPucTable = $this->tableExists('product_unit_conversions');

        $unitsByVariant = $this->loadUnitsByVariantIds($merchantId, $variantIds, $hasPucTable);

        $warehouseIds = array_values(array_unique([(int) $transfer->from_warehouse_id, (int) $transfer->to_warehouse_id]));
        $stocksByWarehouse = DB::table('warehouse_stocks')
            ->where('merchant_id', $merchantId)
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereIn('product_variant_id', $variantIds)
            ->get(['warehouse_id', 'product_variant_id', 'quantity'])
            ->groupBy('warehouse_id');

        foreach ($transfer->items as $item) {
            $vid = (int) $item->product_variant_id;
            $units = ($unitsByVariant->get($vid) ?? collect())
                ->map(fn ($u) => [
                    'unit_id' => (int) $u->unit_id,
                    'unit_name' => $u->unit_name,
                    'unit_code' => $u->unit_code,
                    'conversion_rate' => (float) $u->conversion_rate,
                    'is_base' => (bool) $u->is_base,
                    'unit_cost' => $canViewCost && $u->unit_cost !== null ? (float) $u->unit_cost : null,
                ])
                ->values()
                ->all();

            $baseUnit = collect($units)->firstWhere('is_base', true);
            $sourceStock = ($stocksByWarehouse->get((int) $transfer->from_warehouse_id) ?? collect())
                ->firstWhere('product_variant_id', $vid)?->quantity ?? 0;
            $destStock = ($stocksByWarehouse->get((int) $transfer->to_warehouse_id) ?? collect())
                ->firstWhere('product_variant_id', $vid)?->quantity ?? 0;

            $item->availableUnits = $units;
            $item->baseUnitCode = $baseUnit['unit_code'] ?? ($item->unit?->code ?? null);
            $item->sourceStockQuantity = (float) $sourceStock;
            $item->destinationStockQuantity = (float) $destStock;
            $item->canViewCost = $canViewCost;
        }

        return $transfer;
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

    private function transferLinesMatchExisting(StockTransfer $transfer, array $lines): bool
    {
        if (count($lines) !== $transfer->items->count()) {
            return false;
        }

        $existing = $transfer->items
            ->sortBy([['product_variant_id', 'asc'], ['unit_id', 'asc']])
            ->values();

        $incoming = collect($lines)
            ->sortBy([
                [static fn ($l) => (int) ($l['product_variant_id'] ?? 0), 'asc'],
                [static fn ($l) => (int) ($l['unit_id'] ?? 0), 'asc'],
            ])
            ->values();

        foreach ($existing as $idx => $item) {
            $line = $incoming->get($idx);
            if (! is_array($line)) {
                return false;
            }
            if (
                (int) ($line['product_variant_id'] ?? 0) !== (int) $item->product_variant_id
                || (int) ($line['unit_id'] ?? 0) !== (int) $item->unit_id
                || bccomp(number_format((float) ($line['unit_quantity'] ?? 0), 4, '.', ''), (string) $item->unit_quantity, 4) !== 0
                || ((string) ($line['notes'] ?? '')) !== ((string) ($item->notes ?? ''))
            ) {
                return false;
            }
        }

        return true;
    }

    /** @return array<int, array{role: string, role_label: string}> */
    private function resolveWarehouseRolesMap(int $merchantId, array $warehouseIds): array
    {
        if ($warehouseIds === []) {
            return [];
        }

        $hasType = $this->columnExists('warehouses', 'type');
        $cols = $hasType ? ['id', 'type'] : ['id'];

        $warehouses = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->whereIn('id', $warehouseIds)
            ->get($cols);

        $primaryIds = collect();
        if ($this->tableExists('branch_warehouses') && $this->columnExists('branch_warehouses', 'is_primary')) {
            $primaryIds = DB::table('branch_warehouses')
                ->where('merchant_id', $merchantId)
                ->whereIn('warehouse_id', $warehouseIds)
                ->where('is_active', true)
                ->where('is_primary', true)
                ->pluck('warehouse_id')
                ->map(fn ($id) => (int) $id)
                ->flip();
        }

        $result = [];
        foreach ($warehouses as $w) {
            $id = (int) $w->id;
            $type = $hasType ? ($w->type ?? 'storage') : 'storage';
            $role = match (true) {
                $type === 'distribution_center' => 'distribution_center',
                $primaryIds->has($id) => 'pos_primary',
                default => 'backroom',
            };
            $result[$id] = [
                'role' => $role,
                'role_label' => $this->warehouseRoleLabel($role),
            ];
        }

        return $result;
    }

    private function warehouseRoleLabel(string $role): string
    {
        return match ($role) {
            'pos_primary' => 'Stok Outlet (POS)',
            'distribution_center' => 'Gudang Pusat (DC)',
            default => 'Gudang Cabang',
        };
    }

    public function canViewCost(?Authenticatable $user = null): bool
    {
        $user ??= auth()->guard('merchant')->user();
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
     * @param  list<int>|null  $accessibleWarehouseIds
     */
    private function attachActionFlags(StockTransfer $transfer, ?array $accessibleWarehouseIds): void
    {
        $status = $transfer->status instanceof StockTransferStatus
            ? $transfer->status->value
            : (string) $transfer->status;

        $user = auth()->guard('merchant')->user() ?? auth()->user();
        $canFrom = $accessibleWarehouseIds === null || in_array((int) $transfer->from_warehouse_id, $accessibleWarehouseIds, true);
        $canTo = $accessibleWarehouseIds === null || in_array((int) $transfer->to_warehouse_id, $accessibleWarehouseIds, true);

        $transfer->canEdit = $status === StockTransferStatus::Draft->value
            && $canFrom
            && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.transfer.create']);
        $transfer->canDelete = $status === StockTransferStatus::Draft->value
            && $canFrom
            && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.transfer.create']);
        $transfer->canShip = $status === StockTransferStatus::Draft->value
            && $canFrom
            && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.transfer.ship']);
        $transfer->canReceive = $status === StockTransferStatus::Shipped->value
            && $canTo
            && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.transfer.receive']);
        $transfer->canCancel = (
            ($status === StockTransferStatus::Draft->value && ($canFrom || $canTo))
            || ($status === StockTransferStatus::Shipped->value && $canFrom)
        ) && $this->warehouseAccess->userHasAnyPermission($user, ['inventory.transfer.cancel']);
    }

    private function applyBranchVisibilityScope(Builder $query, int $merchantId, ?array $allowedWarehouseIds): void
    {
        if ($allowedWarehouseIds === null) {
            return;
        }

        if ($allowedWarehouseIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $q) use ($allowedWarehouseIds): void {
            $q->whereIn('stock_transfers.from_warehouse_id', $allowedWarehouseIds)
                ->orWhereIn('stock_transfers.to_warehouse_id', $allowedWarehouseIds);
        });
    }

    private function assertCanAccessWarehouse(int $merchantId, int $warehouseId, string $message = 'Anda tidak memiliki akses ke gudang ini.'): void
    {
        abort_unless($this->warehouseAccess->canAccessWarehouse($merchantId, $warehouseId), 403, $message);
    }

    private function assertCanAccessTransfer(
        int $merchantId,
        StockTransfer $transfer,
        ?array $allowedWarehouseIds,
        string $message = 'Anda tidak memiliki akses ke transfer stok ini.',
    ): void {
        if ($allowedWarehouseIds === null) {
            return;
        }

        $allowed = in_array((int) $transfer->from_warehouse_id, $allowedWarehouseIds, true)
            || in_array((int) $transfer->to_warehouse_id, $allowedWarehouseIds, true);

        abort_unless($allowed, 403, $message);
    }

    private function resolveMerchantTimezone(int $merchantId): string
    {
        if (! $this->tableExists('merchants') || ! $this->columnExists('merchants', 'timezone')) {
            return config('app.timezone', 'Asia/Jakarta');
        }

        return DB::table('merchants')->where('id', $merchantId)->value('timezone')
            ?: config('app.timezone', 'Asia/Jakarta');
    }

    private function hasStockRequestSchema(): bool
    {
        return $this->tableExists('stock_requests') && $this->columnExists('stock_transfers', 'stock_request_id');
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

    private function sanitizeCsvCell(string $value): string
    {
        $trimmed = ltrim($value);
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
