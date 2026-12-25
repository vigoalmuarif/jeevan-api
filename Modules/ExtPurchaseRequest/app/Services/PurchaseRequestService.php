<?php

declare(strict_types=1);

namespace Modules\ExtPurchaseRequest\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\ExtPurchaseRequest\Enums\PurchaseRequestSource;
use Modules\ExtPurchaseRequest\Enums\PurchaseRequestStatus;
use Modules\ExtPurchaseRequest\Models\PurchaseRequest;
use Modules\ExtPurchaseRequest\Models\PurchaseRequestItem;
use Modules\Inventory\Services\StockRequestService;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\PurchaseApprovalRule;
use Modules\Purchase\Models\PurchaseApprovalStep;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Services\PurchaseApprovalService;
use Modules\Purchase\Services\PurchaseDocumentNumberService;
use Modules\Purchase\Services\PurchaseLineResolver;
use Modules\Purchase\Services\PurchaseOrderService;
use Modules\Purchase\Services\PurchaseSettingsResolver;
use Modules\Purchase\Support\Numeric;
use Modules\Purchase\Support\Quantity;
use Modules\Purchase\Support\SeparationOfDuties;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Purchase Request (PR): permintaan pembelian internal. Tidak menggerakkan stok maupun hutang.
 * Fitur ini OPSIONAL: aktif hanya bila setting merchant purchase.request_enabled = true.
 */
class PurchaseRequestService
{
    private const HEADER_FIELDS = ['branch_id', 'warehouse_id', 'stock_request_id', 'request_date', 'required_date', 'notes'];

    /** @var array<string, bool> */
    private static array $columnCache = [];

    /** @var array<string, bool> */
    private static array $tableCache = [];

    public static function resetSchemaCache(): void
    {
        self::$columnCache = [];
        self::$tableCache = [];
    }

    public function __construct(
        private readonly PurchaseLineResolver $lineResolver,
        private readonly PurchaseDocumentNumberService $numbers,
        private readonly PurchaseSettingsResolver $settings,
        private readonly PurchaseOrderService $orders,
        private readonly PurchaseRequestOrderLinker $links,
        private readonly PurchaseApprovalService $approvals,
    ) {}

    // -------------------------------------------------------
    // Query / Listing
    // -------------------------------------------------------

    public function getPaginated(array $filters = [], int $perPage = 15)
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $perPage = min(max($perPage, 1), 100);

        $estimatedTotalSub = DB::table('purchase_request_items as pri')
            ->whereColumn('pri.merchant_id', 'purchase_requests.merchant_id')
            ->whereColumn('pri.purchase_request_id', 'purchase_requests.id')
            ->selectRaw('COALESCE(SUM(CASE WHEN pri.estimated_unit_price IS NOT NULL THEN pri.unit_quantity * pri.estimated_unit_price ELSE 0 END), 0)');

        $query = PurchaseRequest::query()
            ->select('purchase_requests.*')
            ->selectSub($estimatedTotalSub, 'estimated_total_sum')
            ->with([
                'warehouse' => fn ($q) => $q->withTrashed()->select(['id', 'name', 'code']),
                'branch' => fn ($q) => $q->withTrashed()->select(['id', 'name', 'code']),
                'stockRequest' => fn ($q) => $q->withTrashed()->select(['id', 'document_number']),
                'creator:id,name',
            ])
            ->withCount('items');

        $this->applyListFilters($query, $filters, $merchantId, $accessibleBranchIds);
        $this->applyListSorting($query, $filters);

        $paginator = $query->paginate($perPage);
        $this->hydrateListMetadata($paginator->getCollection(), $merchantId);

        return $paginator;
    }

    public function getSummary(array $filters = []): array
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $baseQuery = PurchaseRequest::query();
        $this->applyListFilters($baseQuery, $filters, $merchantId, $accessibleBranchIds);

        $counts = (clone $baseQuery)
            ->reorder()
            ->select([])
            ->selectRaw("
                COUNT(*) as total_count,
                COALESCE(SUM(CASE WHEN purchase_requests.status = 'draft' THEN 1 ELSE 0 END), 0) as draft_count,
                COALESCE(SUM(CASE WHEN purchase_requests.status = 'submitted' THEN 1 ELSE 0 END), 0) as submitted_count,
                COALESCE(SUM(CASE WHEN purchase_requests.status = 'revision_requested' THEN 1 ELSE 0 END), 0) as revision_requested_count,
                COALESCE(SUM(CASE WHEN purchase_requests.status IN ('approved', 'partially_ordered') THEN 1 ELSE 0 END), 0) as approved_open_count,
                COALESCE(SUM(CASE WHEN purchase_requests.status = 'ordered' THEN 1 ELSE 0 END), 0) as ordered_count,
                COALESCE(SUM(CASE WHEN purchase_requests.status IN ('rejected', 'closed', 'cancelled') THEN 1 ELSE 0 END), 0) as closed_cancelled_count
            ")
            ->first();

        $totalEstimated = DB::table('purchase_request_items as pri')
            ->where('pri.merchant_id', $merchantId)
            ->whereIn('pri.purchase_request_id', (clone $baseQuery)->select('purchase_requests.id'))
            ->selectRaw('COALESCE(SUM(CASE WHEN pri.estimated_unit_price IS NOT NULL THEN pri.unit_quantity * pri.estimated_unit_price ELSE 0 END), 0) as total_estimated')
            ->value('total_estimated');

        return [
            'total_count' => (int) ($counts->total_count ?? 0),
            'draft_count' => (int) ($counts->draft_count ?? 0),
            'submitted_count' => (int) ($counts->submitted_count ?? 0),
            'revision_requested_count' => (int) ($counts->revision_requested_count ?? 0),
            'approved_open_count' => (int) ($counts->approved_open_count ?? 0),
            'ordered_count' => (int) ($counts->ordered_count ?? 0),
            'closed_cancelled_count' => (int) ($counts->closed_cancelled_count ?? 0),
            'total_estimated_amount' => Numeric::roundHalfUp($totalEstimated ?? '0', 2),
        ];
    }

    public function streamExportCsv(array $filters = []): StreamedResponse
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $tz = data_get(MerchantContext::get()?->metadata, 'timezone') ?: config('app.timezone', 'Asia/Jakarta');

        $estimatedTotalSub = DB::table('purchase_request_items as pri')
            ->whereColumn('pri.merchant_id', 'purchase_requests.merchant_id')
            ->whereColumn('pri.purchase_request_id', 'purchase_requests.id')
            ->selectRaw('COALESCE(SUM(CASE WHEN pri.estimated_unit_price IS NOT NULL THEN pri.unit_quantity * pri.estimated_unit_price ELSE 0 END), 0)');

        $query = PurchaseRequest::query()
            ->select('purchase_requests.*')
            ->selectSub($estimatedTotalSub, 'estimated_total_sum')
            ->with([
                'warehouse' => fn ($q) => $q->withTrashed()->select(['id', 'name', 'code']),
                'branch' => fn ($q) => $q->withTrashed()->select(['id', 'name', 'code']),
                'stockRequest' => fn ($q) => $q->withTrashed()->select(['id', 'document_number']),
                'creator:id,name',
            ])
            ->withCount('items');

        $this->applyListFilters($query, $filters, $merchantId, $accessibleBranchIds);
        $this->applyListSorting($query, $filters);

        $filename = 'purchase-request-'.now($tz)->format('Ymd-His').'.csv';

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
                'Sumber',
                'No. Permintaan Stok',
                'Lokasi / Gudang',
                'Cabang Peminta',
                'Jumlah Item',
                'Estimasi Total',
                'Status',
                'Pemohon',
                'Catatan',
            ]);

            $query->chunk(500, function (Collection $chunk) use ($out) {
                foreach ($chunk as $row) {
                    $sourceLabel = $row->source instanceof PurchaseRequestSource
                        ? $row->source->label()
                        : (string) $row->source;
                    $statusLabel = $row->status instanceof PurchaseRequestStatus
                        ? $row->status->label()
                        : (string) $row->status;

                    fputcsv($out, [
                        $this->csvSafe((string) $row->document_number),
                        $row->request_date?->format('Y-m-d') ?? '',
                        $row->required_date?->format('Y-m-d') ?? '',
                        $this->csvSafe($sourceLabel),
                        $this->csvSafe((string) ($row->stockRequest?->document_number ?? '')),
                        $this->csvSafe((string) ($row->warehouse?->name ?? '')),
                        $this->csvSafe((string) ($row->branch?->name ?? '')),
                        (int) ($row->items_count ?? 0),
                        Numeric::roundHalfUp($row->estimated_total_sum ?? '0', 2),
                        $this->csvSafe($statusLabel),
                        $this->csvSafe((string) ($row->creator?->name ?? '')),
                        $this->csvSafe((string) ($row->notes ?? '')),
                    ]);
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function applyListFilters($query, array $filters, int $merchantId, ?array $accessibleBranchIds): void
    {
        $this->applyBranchScope($query, $accessibleBranchIds, $merchantId);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['warehouse_id'])) {
            $query->where('warehouse_id', $filters['warehouse_id']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', $filters['branch_id']);
        }
        if (! empty($filters['source'])) {
            $query->where('source', $filters['source']);
        }
        if (! empty($filters['date_from']) && is_string($filters['date_from'])) {
            $query->whereDate('request_date', '>=', trim($filters['date_from']));
        }
        if (! empty($filters['date_to']) && is_string($filters['date_to'])) {
            $query->whereDate('request_date', '<=', trim($filters['date_to']));
        }
        if (! empty($filters['pending_my_approval'])) {
            $this->applyPendingMyApprovalFilter($query, $merchantId);
        }
        if (! empty($filters['search'])) {
            $term = '%'.$this->escapeLike(mb_strtolower(trim((string) $filters['search']))).'%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw("LOWER(document_number) LIKE ? ESCAPE '\\'", [$term])
                    ->orWhereRaw("LOWER(COALESCE(notes, '')) LIKE ? ESCAPE '\\'", [$term]);
            });
        }
    }

    private function applyListSorting($query, array $filters): void
    {
        $allowedSorts = ['document_number', 'request_date', 'required_date', 'status', 'created_at', 'id'];
        $sortBy = is_string($filters['sort_by'] ?? null) && in_array($filters['sort_by'], $allowedSorts, true)
            ? $filters['sort_by']
            : null;
        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        if ($sortBy !== null) {
            $query->orderBy($sortBy, $sortDir)->orderByDesc('id');
        } else {
            $query->orderByDesc('request_date')->orderByDesc('id');
        }
    }

    private function csvSafe(string $value): string
    {
        return preg_match('/^[\t\r\n]*[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    public function find(int $id): PurchaseRequest
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $request = PurchaseRequest::query()
            ->with([
                'warehouse' => fn ($q) => $q->withTrashed()->select(['id', 'name', 'code']),
                'branch' => fn ($q) => $q->withTrashed()->select(['id', 'name', 'code']),
                'stockRequest' => fn ($q) => $q->withTrashed()->select(['id', 'document_number']),
                'creator:id,name',
                'submitter:id,name',
                'approver:id,name',
                'rejecter:id,name',
                'canceller:id,name',
                'closer:id,name',
                'items.productVariant' => fn ($q) => $q->withTrashed()->select(['id', 'product_id', 'sku', 'name']),
                'items.productVariant.product' => fn ($q) => $q->withTrashed()->select(['id', 'name', 'can_be_sold']),
                'items.unit:id,name,code',
                'items.suggestedSupplier:id,name,code',
                'items.orderLinks.orderItem.purchaseOrder:id,document_number,status,order_date',
            ])
            ->findOrFail($id);

        $this->assertRequestAccessible($request, $accessibleBranchIds, $merchantId);
        $this->attachAvailableUnits($request);

        return $request;
    }

    private function attachAvailableUnits(PurchaseRequest $request): void
    {
        $variantIds = $request->items->pluck('product_variant_id')->filter()->unique()->values()->all();
        if ($variantIds === [] || ! MerchantContext::check()) {
            return;
        }

        $merchantId = (int) MerchantContext::id();
        $unitsByVariant = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('product_variant_units as pvu', 'pvu.product_variant_id', '=', 'pv.id')
            ->join('product_unit_conversions as puc', function ($join) {
                $join->on('puc.product_id', '=', 'p.id')
                    ->on('puc.unit_id', '=', 'pvu.unit_id');
            })
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->whereIn('pv.id', $variantIds)
            ->where('p.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->where('pvu.merchant_id', $merchantId)
            ->where('puc.merchant_id', $merchantId)
            ->where(function ($builder) use ($merchantId) {
                $builder->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
            })
            ->where('pvu.is_active', true)
            ->where('u.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('u.deleted_at')
            ->select([
                'pv.id as product_variant_id',
                'u.id as unit_id',
                'u.name as unit_name',
                'u.code as unit_code',
                'puc.conversion_value as conversion_rate',
                'puc.is_base',
                'pvu.cost as unit_cost',
            ])
            ->orderByDesc('puc.is_base')
            ->orderBy('u.name')
            ->get()
            ->groupBy('product_variant_id');

        foreach ($request->items as $item) {
            $units = ($unitsByVariant->get($item->product_variant_id) ?? collect())->map(fn ($u) => [
                'unit_id' => (int) $u->unit_id,
                'unit_name' => $u->unit_name,
                'unit_code' => $u->unit_code,
                'conversion_rate' => (float) $u->conversion_rate,
                'is_base' => (bool) $u->is_base,
                'unit_cost' => $u->unit_cost !== null ? (float) $u->unit_cost : 0.0,
            ])->values()->all();

            $item->setAttribute('available_units', $units);
        }
    }

    public function getOptions(): array
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $hasSystemOutletCol = $this->hasColumn('warehouses', 'is_system_outlet');
        $warehouseCols = ['id', 'name', 'code', 'type'];
        if ($hasSystemOutletCol) {
            $warehouseCols[] = 'is_system_outlet';
        }

        $branchWarehousesQuery = DB::table('branch_warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true);

        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $branchWarehousesQuery->whereRaw('1 = 0');
            } else {
                $branchWarehousesQuery->whereIn('branch_id', $accessibleBranchIds);
            }
        }

        $branchWarehouses = $branchWarehousesQuery->get(['branch_id', 'warehouse_id', 'is_primary']);
        $accessibleWarehouseIds = $accessibleBranchIds !== null
            ? $branchWarehouses->pluck('warehouse_id')->map(fn ($id) => (int) $id)->unique()->values()->all()
            : null;

        $branchByWarehouse = $branchWarehouses
            ->sortByDesc('is_primary')
            ->groupBy('warehouse_id')
            ->map(fn ($rows) => (int) $rows->first()->branch_id);

        $warehousesQuery = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at');

        if ($accessibleWarehouseIds !== null) {
            if ($accessibleWarehouseIds === []) {
                $warehousesQuery->whereRaw('1 = 0');
            } else {
                $warehousesQuery->whereIn('id', $accessibleWarehouseIds);
            }
        }

        $warehouses = $warehousesQuery
            ->orderBy('name')
            ->get($warehouseCols)
            ->map(function ($w) use ($hasSystemOutletCol, $branchByWarehouse) {
                return [
                    'id' => (int) $w->id,
                    'name' => $w->name,
                    'code' => $w->code,
                    'type' => $w->type ?? 'storage',
                    'is_system_outlet' => $hasSystemOutletCol ? (bool) ($w->is_system_outlet ?? false) : false,
                    'branch_id' => $branchByWarehouse->get($w->id),
                ];
            })
            ->values();

        $branchesQuery = DB::table('branches')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at');

        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $branchesQuery->whereRaw('1 = 0');
            } else {
                $branchesQuery->whereIn('id', $accessibleBranchIds);
            }
        }

        $branches = $branchesQuery
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $suppliers = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $settings = $this->settings->get();

        return [
            'warehouses' => $warehouses,
            'has_physical_warehouses' => $warehouses->contains(fn (array $w) => ! $w['is_system_outlet']),
            'branches' => $branches,
            'branch_warehouses' => $branchWarehouses,
            'suppliers' => $suppliers,
            'settings' => [
                'request_enabled' => $settings->requestEnabled,
                'separate_approver' => $settings->separateApprover,
                'prices_include_tax' => $settings->pricesIncludeTax,
                'default_tax_rate' => (float) $settings->defaultTaxRate,
                'pr_product_scope' => $settings->prProductScope,
            ],
        ];
    }

    /**
     * Cari produk/varian untuk item PR:
     * - Menyertakan produk jual (can_be_sold = true, difilter jika cabang punya assortment)
     * - Menyertakan produk non-jual (can_be_sold = false: bahan baku / packaging / operasional)
     * - Menyertakan on_hand_stock jika warehouse_id diberikan
     * - Memfilter exclude_variant_ids agar produk yang sudah dipilih tidak muncul kembali
     */
    public function searchProductOptions(array $filters = []): array
    {
        $merchantId = $this->requireMerchant();

        $search = trim((string) ($filters['search'] ?? ''));
        $warehouseId = isset($filters['warehouse_id']) && $filters['warehouse_id'] !== '' ? (int) $filters['warehouse_id'] : null;
        $branchId = isset($filters['branch_id']) && $filters['branch_id'] !== '' ? (int) $filters['branch_id'] : null;
        $canBeSold = isset($filters['can_be_sold']) ? filter_var($filters['can_be_sold'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
        $includeUnassigned = filter_var($filters['include_unassigned'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $perPage = min(max((int) ($filters['per_page'] ?? 30), 1), 50);

        $excludeVariantIds = collect($filters['exclude_variant_ids'] ?? [])
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->all();

        $query = DB::table('products as p')
            ->join('product_variants as pv', 'pv.product_id', '=', 'p.id')
            ->where('p.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
            ->where('p.track_stock', true)
            ->where('p.can_be_purchased', true)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->whereNull('p.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereExists(function ($unitQuery) use ($merchantId) {
                $unitQuery->selectRaw('1')
                    ->from('product_variant_units as pvu')
                    ->join('product_variants as pv_unit', 'pv_unit.id', '=', 'pvu.product_variant_id')
                    ->join('product_unit_conversions as puc', function ($join) {
                        $join->on('puc.product_id', '=', 'pv_unit.product_id')
                            ->on('puc.unit_id', '=', 'pvu.unit_id');
                    })
                    ->join('units as u', 'u.id', '=', 'pvu.unit_id')
                    ->whereColumn('pvu.product_variant_id', 'pv.id')
                    ->where('pvu.merchant_id', $merchantId)
                    ->where('pv_unit.merchant_id', $merchantId)
                    ->where('puc.merchant_id', $merchantId)
                    ->where('pvu.is_active', true)
                    ->where('u.is_active', true)
                    ->whereNull('pvu.deleted_at')
                    ->whereNull('u.deleted_at')
                    ->where(function ($q) use ($merchantId) {
                        $q->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
                    });
            });

        if ($excludeVariantIds !== []) {
            $query->whereNotIn('pv.id', $excludeVariantIds);
        }

        // 1. Validasi relasi Gudang & Cabang jika keduanya dipilih
        if ($warehouseId !== null && $branchId !== null) {
            $isLinked = DB::table('branch_warehouses')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->exists();

            if (! $isLinked) {
                return [];
            }
        }

        // 2. Evaluasi kebijakan cakupan produk PR berdasarkan setting merchant (pr_product_scope)
        $scopeCtx = $this->resolveScopeContext($warehouseId, $branchId, $includeUnassigned);
        $catalogBranchIds = $scopeCtx['catalog_branch_ids'];

        // 3. Terapkan filter assortment cabang jika kebijakan mengharuskan penyaringan
        if ($scopeCtx['should_filter'] && $catalogBranchIds !== []) {
            $query->where(function ($sub) use ($merchantId, $catalogBranchIds) {
                // Selalu sertakan produk non-jual (bahan baku/supplies operasional)
                $sub->where('p.can_be_sold', false);

                // Untuk produk yang dijual, HANYA yang terdaftar di branch_active_products untuk cabang target
                $sub->orWhere(function ($q) use ($merchantId, $catalogBranchIds) {
                    $q->where('p.can_be_sold', true)
                        ->whereExists(function ($bap) use ($merchantId, $catalogBranchIds) {
                            $bap->selectRaw('1')
                                ->from('branch_active_products as bap')
                                ->whereColumn('bap.product_variant_id', 'pv.id')
                                ->whereIn('bap.branch_id', $catalogBranchIds)
                                ->where('bap.merchant_id', $merchantId);
                        });
                });
            });
        }

        // Filter manual can_be_sold jika secara spesifik dikirim
        if ($canBeSold !== null) {
            $query->where('p.can_be_sold', $canBeSold);
        }

        // Filter pencarian (case-insensitive untuk PostgreSQL & SQLite)
        if ($search !== '') {
            $lowerSearch = $this->escapeLike(mb_strtolower($search));
            $like = "%{$lowerSearch}%";
            $query->where(function ($builder) use ($like) {
                $builder->whereRaw("LOWER(p.name) LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(pv.name, '')) LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("LOWER(pv.sku) LIKE ? ESCAPE '\\'", [$like]);
            });
        }

        if ($catalogBranchIds !== [] && ! $scopeCtx['should_filter']) {
            $placeholders = implode(',', array_fill(0, count($catalogBranchIds), '?'));
            $query->orderByRaw(
                "CASE WHEN p.can_be_sold = false OR EXISTS (SELECT 1 FROM branch_active_products bap WHERE bap.product_variant_id = pv.id AND bap.merchant_id = ? AND bap.branch_id IN ({$placeholders})) THEN 0 ELSE 1 END",
                array_merge([$merchantId], $catalogBranchIds)
            );
        }

        $variants = $query
            ->select([
                'pv.id as product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'p.can_be_sold',
            ])
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->limit($perPage)
            ->get();

        if ($variants->isEmpty()) {
            return [];
        }

        $variantIds = $variants->pluck('product_variant_id')->all();
        $productIds = $variants->pluck('product_id')->unique()->all();

        // 1. Ambil konversi satuan
        $unitsByVariant = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('product_variant_units as pvu', 'pvu.product_variant_id', '=', 'pv.id')
            ->join('product_unit_conversions as puc', function ($join) {
                $join->on('puc.product_id', '=', 'p.id')
                    ->on('puc.unit_id', '=', 'pvu.unit_id');
            })
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->whereIn('pv.id', $variantIds)
            ->where('p.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->where('pvu.merchant_id', $merchantId)
            ->where('puc.merchant_id', $merchantId)
            ->where(function ($builder) use ($merchantId) {
                $builder->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
            })
            ->where('pvu.is_active', true)
            ->where('u.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('u.deleted_at')
            ->select([
                'pv.id as product_variant_id',
                'u.id as unit_id',
                'u.name as unit_name',
                'u.code as unit_code',
                'puc.conversion_value as conversion_rate',
                'puc.is_base',
                'pvu.cost as unit_cost',
            ])
            ->orderByDesc('puc.is_base')
            ->orderBy('u.name')
            ->get()
            ->groupBy('product_variant_id');

        // 2. Ambil saldo stok jika warehouse_id diberikan
        $stocksByVariant = $warehouseId
            ? DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('quantity', 'product_variant_id')
            : collect();

        // 3. Ambil supplier utama aktif (prioritaskan is_preferred jika kolom tersedia)
        $hasPreferredCol = $this->hasColumn('product_supplier', 'is_preferred');
        $hasContractCol = $this->hasColumn('product_supplier', 'contract_price');
        $hasLastPriceCol = $this->hasColumn('product_supplier', 'last_purchase_price');
        $supplierSelect = ['ps.product_id', 'ps.supplier_id'];
        if ($hasContractCol) {
            $supplierSelect[] = 'ps.contract_price';
        }
        if ($hasLastPriceCol) {
            $supplierSelect[] = 'ps.last_purchase_price';
        }

        $suppliersByProduct = DB::table('product_supplier as ps')
            ->join('suppliers as s', 's.id', '=', 'ps.supplier_id')
            ->where('ps.merchant_id', $merchantId)
            ->where('s.merchant_id', $merchantId)
            ->where('s.is_active', true)
            ->whereNull('s.deleted_at')
            ->whereIn('ps.product_id', $productIds)
            ->when(
                $hasPreferredCol,
                fn ($q) => $q->orderByDesc('ps.is_preferred'),
            )
            ->orderBy('ps.id')
            ->get($supplierSelect)
            ->groupBy('product_id');

        // 4. Cek keanggotaan katalog cabang untuk penandaan badge & prioritas urutan
        $inBranchCatalogIds = $catalogBranchIds !== []
            ? DB::table('branch_active_products')
                ->where('merchant_id', $merchantId)
                ->whereIn('branch_id', $catalogBranchIds)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('product_variant_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
            : collect();

        $mapped = $variants->map(function ($variant) use ($unitsByVariant, $stocksByVariant, $suppliersByProduct, $inBranchCatalogIds, $catalogBranchIds, $warehouseId) {
            $units = ($unitsByVariant->get($variant->product_variant_id) ?? collect())->map(fn ($u) => [
                'unit_id' => (int) $u->unit_id,
                'unit_name' => $u->unit_name,
                'unit_code' => $u->unit_code,
                'conversion_rate' => (float) $u->conversion_rate,
                'is_base' => (bool) $u->is_base,
                'unit_cost' => $u->unit_cost !== null ? (float) $u->unit_cost : 0.0,
            ])->values()->all();

            $onHandStock = (float) ($stocksByVariant->get($variant->product_variant_id) ?? 0.0);
            $isInBranchCatalog = ! $variant->can_be_sold
                || $catalogBranchIds === []
                || $inBranchCatalogIds->has((int) $variant->product_variant_id);
            $typeLabel = $variant->can_be_sold
                ? ($isInBranchCatalog ? '[Jual]' : '[Di Luar Katalog]')
                : '[Non-Jual]';
            $stockLabel = $warehouseId ? ' (Stok: '.rtrim(rtrim(number_format($onHandStock, 4, '.', ''), '0'), '.').')' : '';
            $variantSuffix = $variant->variant_name ? ' / '.$variant->variant_name : '';
            $label = "{$variant->product_name}{$variantSuffix} · SKU {$variant->sku} {$typeLabel}{$stockLabel}";

            $preferredSupplier = $suppliersByProduct->get($variant->product_id)?->first();
            $suggestedSupplierId = $preferredSupplier?->supplier_id;
            $suggestedUnitPrice = null;
            if ($preferredSupplier) {
                $contract = property_exists($preferredSupplier, 'contract_price') && $preferredSupplier->contract_price !== null
                    ? (float) $preferredSupplier->contract_price
                    : 0.0;
                $lastPurchase = property_exists($preferredSupplier, 'last_purchase_price') && $preferredSupplier->last_purchase_price !== null
                    ? (float) $preferredSupplier->last_purchase_price
                    : 0.0;
                if ($contract > 0) {
                    $suggestedUnitPrice = $contract;
                } elseif ($lastPurchase > 0) {
                    $suggestedUnitPrice = $lastPurchase;
                }
            }

            return [
                'selection' => (string) $variant->product_variant_id,
                'product_variant_id' => (int) $variant->product_variant_id,
                'product_id' => (int) $variant->product_id,
                'product_name' => $variant->product_name,
                'variant_name' => $variant->variant_name,
                'sku' => $variant->sku,
                'can_be_sold' => (bool) $variant->can_be_sold,
                'is_in_branch_catalog' => $isInBranchCatalog,
                'on_hand_stock' => $onHandStock,
                'suggested_supplier_id' => $suggestedSupplierId ? (int) $suggestedSupplierId : null,
                'suggested_unit_price' => $suggestedUnitPrice,
                'label' => $label,
                'units' => $units,
            ];
        });

        return $mapped->values()->all();
    }

    /**
     * Auto-Replenishment: rekomendasikan item di gudang yang stok efektifnya
     * (on_hand + on_order PO aktif) berada di bawah min_quantity pada warehouse_stock_thresholds,
     * lengkap dengan supplier prioritas, MOQ, dan estimasi harga dari katalog supplier.
     */
    public function getLowStockSuggestions(int $warehouseId, ?int $branchId = null): array
    {
        $merchantId = $this->requireMerchant();
        if ($warehouseId <= 0) {
            return [];
        }

        $this->assertLocationAccessible($warehouseId, $branchId, $this->accessibleBranchIds($merchantId), $merchantId);

        if ($branchId !== null) {
            $isLinked = DB::table('branch_warehouses')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->exists();

            if (! $isLinked) {
                return [];
            }
        }

        $query = DB::table('warehouse_stock_thresholds as wst')
            ->join('product_variants as pv', 'pv.id', '=', 'wst.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('warehouse_stocks as ws', function ($join) use ($warehouseId, $merchantId) {
                $join->on('ws.product_variant_id', '=', 'wst.product_variant_id')
                    ->where('ws.warehouse_id', '=', $warehouseId)
                    ->where('ws.merchant_id', '=', $merchantId);
            })
            ->where('wst.merchant_id', $merchantId)
            ->where('wst.warehouse_id', $warehouseId)
            ->where('wst.is_active', true)
            ->where('p.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
            ->where('p.track_stock', true)
            ->where('p.can_be_purchased', true)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->whereNull('p.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereRaw('COALESCE(ws.quantity, 0) < wst.min_quantity');

        $scopeCtx = $this->resolveScopeContext($warehouseId, $branchId, false);
        if ($scopeCtx['should_filter'] && $scopeCtx['catalog_branch_ids'] !== []) {
            $catalogBranchIds = $scopeCtx['catalog_branch_ids'];
            $query->where(function ($sub) use ($merchantId, $catalogBranchIds) {
                $sub->where('p.can_be_sold', false)
                    ->orWhere(function ($q) use ($merchantId, $catalogBranchIds) {
                        $q->where('p.can_be_sold', true)
                            ->whereExists(function ($bap) use ($merchantId, $catalogBranchIds) {
                                $bap->selectRaw('1')
                                    ->from('branch_active_products as bap')
                                    ->whereColumn('bap.product_variant_id', 'pv.id')
                                    ->whereIn('bap.branch_id', $catalogBranchIds)
                                    ->where('bap.merchant_id', $merchantId);
                            });
                    });
            });
        }

        $thresholds = $query
            ->select([
                'pv.id as product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'p.can_be_sold',
                'wst.min_quantity',
                'wst.max_quantity',
                DB::raw('COALESCE(ws.quantity, 0) as current_stock'),
            ])
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->get();

        if ($thresholds->isEmpty()) {
            return [];
        }

        $variantIds = $thresholds->pluck('product_variant_id')->all();
        $productIds = $thresholds->pluck('product_id')->unique()->all();

        // Hitung qty on-order dari seluruh PO terbuka (termasuk draft & pending approval) untuk gudang ini
        $onOrderByVariant = DB::table('purchase_order_items as poi')
            ->join('purchase_orders as po', 'po.id', '=', 'poi.purchase_order_id')
            ->where('po.merchant_id', $merchantId)
            ->where('poi.merchant_id', $merchantId)
            ->where('po.warehouse_id', $warehouseId)
            ->whereIn('po.status', ['draft', 'pending_approval', 'revision_requested', 'approved', 'partially_received'])
            ->whereNull('po.deleted_at')
            ->whereIn('poi.product_variant_id', $variantIds)
            ->groupBy('poi.product_variant_id')
            ->selectRaw('poi.product_variant_id, SUM(CASE WHEN poi.base_quantity > poi.received_base_quantity THEN poi.base_quantity - poi.received_base_quantity ELSE 0 END) as on_order_qty')
            ->pluck('on_order_qty', 'product_variant_id');

        // Hitung sisa qty permintaan dari PR terbuka (submitted / approved / partially_ordered) agar tidak double-request
        $openPrByVariant = DB::table('purchase_request_items as pri')
            ->join('purchase_requests as pr', 'pr.id', '=', 'pri.purchase_request_id')
            ->where('pr.merchant_id', $merchantId)
            ->where('pri.merchant_id', $merchantId)
            ->where('pr.warehouse_id', $warehouseId)
            ->whereIn('pr.status', [
                PurchaseRequestStatus::Submitted->value,
                PurchaseRequestStatus::Approved->value,
                PurchaseRequestStatus::PartiallyOrdered->value,
            ])
            ->whereNull('pr.deleted_at')
            ->whereIn('pri.product_variant_id', $variantIds)
            ->groupBy('pri.product_variant_id')
            ->selectRaw('pri.product_variant_id, SUM(CASE WHEN pri.base_quantity > pri.ordered_base_quantity THEN pri.base_quantity - pri.ordered_base_quantity ELSE 0 END) as open_pr_qty')
            ->pluck('open_pr_qty', 'product_variant_id');

        $unitsByVariant = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('product_variant_units as pvu', 'pvu.product_variant_id', '=', 'pv.id')
            ->join('product_unit_conversions as puc', function ($join) {
                $join->on('puc.product_id', '=', 'p.id')
                    ->on('puc.unit_id', '=', 'pvu.unit_id');
            })
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->whereIn('pv.id', $variantIds)
            ->where('p.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->where('pvu.merchant_id', $merchantId)
            ->where('puc.merchant_id', $merchantId)
            ->where(function ($builder) use ($merchantId) {
                $builder->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
            })
            ->where('pvu.is_active', true)
            ->where('u.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('u.deleted_at')
            ->select([
                'pv.id as product_variant_id',
                'u.id as unit_id',
                'u.name as unit_name',
                'u.code as unit_code',
                'puc.conversion_value as conversion_rate',
                'puc.is_base',
                'pvu.cost as unit_cost',
            ])
            ->orderByDesc('puc.is_base')
            ->orderBy('u.name')
            ->get()
            ->groupBy('product_variant_id');

        $suppliersByProduct = DB::table('product_supplier as ps')
            ->join('suppliers as s', 's.id', '=', 'ps.supplier_id')
            ->where('ps.merchant_id', $merchantId)
            ->where('s.merchant_id', $merchantId)
            ->where('s.is_active', true)
            ->whereNull('s.deleted_at')
            ->whereIn('ps.product_id', $productIds)
            ->orderByDesc('ps.is_preferred')
            ->orderBy('ps.id')
            ->get(['ps.*'])
            ->groupBy('product_id');

        $suggestions = [];
        foreach ($thresholds as $row) {
            $units = ($unitsByVariant->get($row->product_variant_id) ?? collect())->map(fn ($u) => [
                'unit_id' => (int) $u->unit_id,
                'unit_name' => $u->unit_name,
                'unit_code' => $u->unit_code,
                'conversion_rate' => (float) $u->conversion_rate,
                'is_base' => (bool) $u->is_base,
                'unit_cost' => $u->unit_cost !== null ? (float) $u->unit_cost : 0.0,
            ])->values()->all();

            if ($units === []) {
                continue;
            }

            $currentStock = (float) $row->current_stock;
            $onOrder = (float) ($onOrderByVariant->get($row->product_variant_id) ?? 0.0);
            $openPr = (float) ($openPrByVariant->get($row->product_variant_id) ?? 0.0);
            $effectiveStock = $currentStock + $onOrder + $openPr;
            $minQty = (float) $row->min_quantity;
            $maxQty = (float) ($row->max_quantity ?? $row->min_quantity);

            if ($effectiveStock >= $minQty) {
                continue;
            }

            $catalog = $suppliersByProduct->get($row->product_id)?->first();
            $moq = $catalog && $catalog->min_order_qty !== null ? (float) $catalog->min_order_qty : 0.0;
            $targetQty = max($maxQty - $effectiveStock, $minQty - $effectiveStock, 1.0);
            $suggestedQty = round(max($targetQty, $moq), 4);

            $baseUnit = collect($units)->firstWhere('is_base', true) ?? $units[0];
            $estimatedPrice = $catalog && $catalog->contract_price !== null && (float) $catalog->contract_price > 0
                ? (float) $catalog->contract_price
                : ($catalog && $catalog->last_purchase_price !== null && (float) $catalog->last_purchase_price > 0
                    ? (float) $catalog->last_purchase_price
                    : (float) $baseUnit['unit_cost']);

            $typeLabel = $row->can_be_sold ? '[Jual]' : '[Non-Jual]';
            $stockLabel = ' (Stok: '.rtrim(rtrim(number_format($currentStock, 4, '.', ''), '0'), '.').')';
            $variantSuffix = $row->variant_name ? ' / '.$row->variant_name : '';

            $suggestions[] = [
                'selection' => (string) $row->product_variant_id,
                'product_variant_id' => (int) $row->product_variant_id,
                'product_id' => (int) $row->product_id,
                'product_name' => $row->product_name,
                'variant_name' => $row->variant_name,
                'sku' => $row->sku,
                'can_be_sold' => (bool) $row->can_be_sold,
                'on_hand_stock' => $currentStock,
                'on_order_stock' => $onOrder,
                'open_pr_stock' => $openPr,
                'min_quantity' => $minQty,
                'max_quantity' => $maxQty,
                'suggested_quantity' => $suggestedQty,
                'suggested_unit_id' => (int) $baseUnit['unit_id'],
                'suggested_supplier_id' => $catalog ? (int) $catalog->supplier_id : null,
                'estimated_unit_price' => $estimatedPrice,
                'label' => "{$row->product_name}{$variantSuffix} · SKU {$row->sku} {$typeLabel}{$stockLabel}",
                'units' => $units,
            ];
        }

        return $suggestions;
    }

    public function getApprovedItems(array $filters = [], int $limit = 200): Collection
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $defaultTaxRate = (float) $this->settings->get()->defaultTaxRate;

        $items = PurchaseRequestItem::query()
            ->whereHas('purchaseRequest', function ($q) use ($filters, $accessibleBranchIds, $merchantId) {
                $q->whereIn('status', [PurchaseRequestStatus::Approved, PurchaseRequestStatus::PartiallyOrdered])
                    ->when($filters['purchase_request_id'] ?? null, fn ($q, $id) => $q->whereKey((int) $id))
                    ->when($filters['warehouse_id'] ?? null, fn ($q, $id) => $q->where('warehouse_id', (int) $id))
                    ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', (int) $id));
                $this->applyBranchScope($q, $accessibleBranchIds, $merchantId, 'purchase_requests');
            })
            ->whereHas('productVariant', function ($q) {
                $q->where('is_active', true)
                    ->whereHas('product', fn ($p) => $p
                        ->where('is_active', true)
                        ->whereIn('type', ['product', 'raw_material', 'semi_finished'])
                        ->where('track_stock', true)
                        ->where('can_be_purchased', true));
            })
            ->when($filters['product_variant_id'] ?? null, fn ($q, $id) => $q->where('product_variant_id', (int) $id))
            ->whereRaw('base_quantity > ordered_base_quantity')
            ->with([
                'purchaseRequest:id,document_number,request_date,required_date,warehouse_id,branch_id',
                'purchaseRequest.warehouse:id,name,code',
                'purchaseRequest.branch:id,name',
                'productVariant:id,product_id,sku,name',
                'productVariant.product:id,name,tax_rate',
                'unit:id,name,code',
                'suggestedSupplier:id,name,code,is_active',
            ])
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();

        if ($items->isEmpty()) {
            return $items;
        }

        $productIds = $items
            ->map(fn ($item) => $item->productVariant?->product_id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        // 1 query batch ke katalog harga supplier aktif (product_supplier) agar bebas N+1
        $catalogsByProduct = $productIds !== []
            ? DB::table('product_supplier as ps')
                ->join('suppliers as s', 's.id', '=', 'ps.supplier_id')
                ->where('ps.merchant_id', $merchantId)
                ->where('s.merchant_id', $merchantId)
                ->where('s.is_active', true)
                ->whereNull('s.deleted_at')
                ->whereIn('ps.product_id', $productIds)
                ->orderByDesc('ps.is_preferred')
                ->orderBy('ps.id')
                ->get([
                    'ps.product_id',
                    'ps.supplier_id',
                    'ps.contract_price',
                    'ps.last_purchase_price',
                    'ps.min_order_qty',
                    'ps.lead_time_days',
                    'ps.is_preferred',
                ])
                ->groupBy('product_id')
            : collect();

        foreach ($items as $item) {
            $productId = $item->productVariant?->product_id;
            $rows = $productId ? ($catalogsByProduct->get($productId) ?? collect()) : collect();
            $preferred = $rows->firstWhere('is_preferred', true);
            $productTax = $item->productVariant?->product?->tax_rate;

            $item->setAttribute('resolved_tax_rate', $productTax !== null ? (float) $productTax : $defaultTaxRate);
            $item->setAttribute('preferred_supplier_id', $preferred ? (int) $preferred->supplier_id : null);
            $item->setAttribute('supplier_catalogs', $rows->map(fn ($row) => [
                'supplier_id' => (int) $row->supplier_id,
                'contract_price' => $row->contract_price !== null ? (float) $row->contract_price : null,
                'last_purchase_price' => $row->last_purchase_price !== null ? (float) $row->last_purchase_price : null,
                'min_order_qty' => $row->min_order_qty !== null ? (float) $row->min_order_qty : null,
                'lead_time_days' => $row->lead_time_days !== null ? (int) $row->lead_time_days : null,
                'is_preferred' => (bool) $row->is_preferred,
            ])->values()->all());
        }

        return $items;
    }

    public function getApprovedItemOptions(string $type, string $search = ''): Collection
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $term = mb_strtolower(trim($search));
        $like = '%'.$this->escapeLike($term).'%';
        $statuses = [
            PurchaseRequestStatus::Approved->value,
            PurchaseRequestStatus::PartiallyOrdered->value,
        ];

        if ($type === 'purchase_request') {
            $query = DB::table('purchase_requests as pr')
                ->where('pr.merchant_id', $merchantId)
                ->whereNull('pr.deleted_at')
                ->whereIn('pr.status', $statuses)
                ->whereExists(function ($q) use ($merchantId) {
                    $q->selectRaw('1')
                        ->from('purchase_request_items as pri')
                        ->whereColumn('pri.purchase_request_id', 'pr.id')
                        ->where('pri.merchant_id', $merchantId)
                        ->whereRaw('pri.base_quantity > pri.ordered_base_quantity');
                });

            $this->applyBranchScope($query, $accessibleBranchIds, $merchantId, 'pr');

            if ($term !== '') {
                $query->whereRaw("LOWER(pr.document_number) LIKE ? ESCAPE '\\'", [$like]);
            }

            return $query
                ->orderBy('pr.document_number')
                ->limit(30)
                ->get(['pr.id', 'pr.document_number as label'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'label' => $r->label]);
        }

        if ($type === 'warehouse' || $type === 'branch') {
            $table = $type === 'warehouse' ? 'warehouses' : 'branches';
            $column = $type === 'warehouse' ? 'warehouse_id' : 'branch_id';

            $query = DB::table("{$table} as t")
                ->where('t.merchant_id', $merchantId)
                ->whereNull('t.deleted_at')
                ->whereExists(function ($q) use ($merchantId, $statuses, $column, $accessibleBranchIds) {
                    $q->selectRaw('1')
                        ->from('purchase_requests as pr')
                        ->join('purchase_request_items as pri', 'pri.purchase_request_id', '=', 'pr.id')
                        ->whereColumn("pr.{$column}", 't.id')
                        ->where('pr.merchant_id', $merchantId)
                        ->where('pri.merchant_id', $merchantId)
                        ->whereNull('pr.deleted_at')
                        ->whereIn('pr.status', $statuses)
                        ->whereRaw('pri.base_quantity > pri.ordered_base_quantity');
                    $this->applyBranchScope($q, $accessibleBranchIds, $merchantId, 'pr');
                });

            if ($term !== '') {
                $query->where(function ($q) use ($like) {
                    $q->whereRaw("LOWER(t.name) LIKE ? ESCAPE '\\'", [$like])
                        ->orWhereRaw("LOWER(COALESCE(t.code, '')) LIKE ? ESCAPE '\\'", [$like]);
                });
            }

            return $query
                ->orderBy('t.name')
                ->limit(30)
                ->get(['t.id', 't.name', 't.code'])
                ->map(fn ($r) => [
                    'id' => (int) $r->id,
                    'label' => $r->name.($r->code ? " ({$r->code})" : ''),
                ]);
        }

        if ($type === 'item') {
            $query = DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('pv.merchant_id', $merchantId)
                ->where('p.merchant_id', $merchantId)
                ->whereNull('pv.deleted_at')
                ->whereNull('p.deleted_at')
                ->whereExists(function ($q) use ($merchantId, $statuses, $accessibleBranchIds) {
                    $q->selectRaw('1')
                        ->from('purchase_request_items as pri')
                        ->join('purchase_requests as pr', 'pr.id', '=', 'pri.purchase_request_id')
                        ->whereColumn('pri.product_variant_id', 'pv.id')
                        ->where('pr.merchant_id', $merchantId)
                        ->where('pri.merchant_id', $merchantId)
                        ->whereNull('pr.deleted_at')
                        ->whereIn('pr.status', $statuses)
                        ->whereRaw('pri.base_quantity > pri.ordered_base_quantity');
                    $this->applyBranchScope($q, $accessibleBranchIds, $merchantId, 'pr');
                });

            if ($term !== '') {
                $query->where(function ($q) use ($like) {
                    $q->whereRaw("LOWER(pv.sku) LIKE ? ESCAPE '\\'", [$like])
                        ->orWhereRaw("LOWER(COALESCE(pv.name, '')) LIKE ? ESCAPE '\\'", [$like])
                        ->orWhereRaw("LOWER(p.name) LIKE ? ESCAPE '\\'", [$like]);
                });
            }

            return $query
                ->orderBy('p.name')
                ->orderBy('pv.sku')
                ->limit(30)
                ->get(['pv.id', 'p.name as product_name', 'pv.name as variant_name', 'pv.sku'])
                ->map(fn ($r) => [
                    'id' => (int) $r->id,
                    'label' => $r->product_name.($r->variant_name ? " / {$r->variant_name}" : '')." · SKU {$r->sku}",
                ]);
        }

        return collect();
    }

    // -------------------------------------------------------
    // Siklus dokumen
    // -------------------------------------------------------

    public function create(array $data, array $lines): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($data, $lines) {
            $source = $this->source($data);
            if ($source === PurchaseRequestSource::StockRequest && empty($data['stock_request_id'])) {
                throw ValidationException::withMessages([
                    'source' => 'Sumber Permintaan Stok hanya dapat dibuat melalui eskalasi Permintaan Stok.',
                ]);
            }

            $warehouseId = (int) $data['warehouse_id'];
            $branchId = isset($data['branch_id']) && $data['branch_id'] !== '' ? (int) $data['branch_id'] : null;
            $merchantId = $this->requireMerchant();
            $this->assertLocationAccessible($warehouseId, $branchId, $this->accessibleBranchIds($merchantId), $merchantId);
            $this->assertWarehouse($warehouseId, $branchId);
            $items = $this->prepareItems($lines, $warehouseId, $branchId);

            $request = new PurchaseRequest;
            $request->fill(array_merge(
                Arr::only($data, self::HEADER_FIELDS),
                ['source' => $source, 'document_number' => $this->numbers->generate('purchase_request')],
            ));
            $request->save();
            $request->items()->createMany($items);

            return $request->load('items');
        });
    }

    /** Hanya draft atau perlu revisi; item diganti seluruhnya. */
    public function update(int|PurchaseRequest $request, array $data, array $lines): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request, $data, $lines) {
            $request = $this->lock($request);

            if (! $request->status->isEditable()) {
                throw new PurchaseRuleException('Hanya Purchase Request berstatus draft atau perlu revisi yang dapat diubah.');
            }

            $warehouseId = (int) $data['warehouse_id'];
            $branchId = isset($data['branch_id']) && $data['branch_id'] !== '' ? (int) $data['branch_id'] : null;
            $merchantId = $this->requireMerchant();
            $this->assertLocationAccessible($warehouseId, $branchId, $this->accessibleBranchIds($merchantId), $merchantId);
            $this->assertWarehouse($warehouseId, $branchId);
            $items = $this->prepareItems($lines, $warehouseId, $branchId);

            $headerData = Arr::except(Arr::only($data, self::HEADER_FIELDS), ['stock_request_id']);
            if ($request->stock_request_id !== null) {
                $headerData['source'] = $request->source === PurchaseRequestSource::StockRequest
                    ? $request->source
                    : PurchaseRequestSource::StockRequest;
            } elseif (array_key_exists('source', $data) && $data['source'] !== null && $data['source'] !== '') {
                $parsedSource = $this->source($data);
                if ($parsedSource === PurchaseRequestSource::StockRequest) {
                    throw ValidationException::withMessages([
                        'source' => 'Sumber Permintaan Stok hanya berlaku untuk PR hasil eskalasi Permintaan Stok.',
                    ]);
                }
                $headerData['source'] = $parsedSource;
            }

            $stockRequestId = $request->stock_request_id ? (int) $request->stock_request_id : null;
            $oldBaseByVariant = [];
            if ($stockRequestId !== null) {
                $request->loadMissing('items');
                $oldBaseByVariant = $this->aggregateBaseByVariantForStockRequest($request);
            }

            $request->fill($headerData)->save();
            $request->items()->delete();
            $request->items()->createMany($items);
            $request->load('items');

            if ($stockRequestId !== null && class_exists(StockRequestService::class)) {
                $newBaseByVariant = $this->aggregateBaseByVariantForStockRequest($request);
                app(StockRequestService::class)->syncProcurementFromPurchaseRequestUpdate(
                    $stockRequestId,
                    $oldBaseByVariant,
                    $newBaseByVariant,
                );
            }

            return $request;
        });
    }

    public function delete(int|PurchaseRequest $request): void
    {
        $this->assertEnabled();

        DB::transaction(function () use ($request) {
            $request = $this->lock($request);

            if ($request->status !== PurchaseRequestStatus::Draft) {
                throw new PurchaseRuleException('Hanya Purchase Request berstatus draft yang dapat dihapus. PR lain harus dibatalkan atau ditutup.');
            }

            $request->loadMissing('items');
            $stockRequestId = $request->stock_request_id ? (int) $request->stock_request_id : null;
            $reverted = $this->aggregateBaseByVariantForStockRequest($request);

            $request->delete(); // soft delete

            if ($stockRequestId !== null && $reverted !== [] && class_exists(StockRequestService::class)) {
                app(StockRequestService::class)->rollbackProcurementFromPurchaseRequest($stockRequestId, $reverted);
            }
        });
    }

    public function submit(int|PurchaseRequest $request): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request) {
            $request = $this->lock($request);

            if (! $request->status->canSubmit()) {
                throw new PurchaseRuleException('Hanya Purchase Request berstatus draft atau perlu revisi yang dapat diajukan.');
            }
            if (! $request->items()->exists()) {
                throw new PurchaseRuleException('Purchase Request tanpa item tidak dapat diajukan.');
            }

            $approvalAmount = $this->calculateApprovalAmount($request);

            $this->approvals->initiateApproval(
                PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                (int) $request->id,
                $approvalAmount,
                $request->branch_id !== null ? (int) $request->branch_id : null,
            );

            $request->forceFill([
                'status' => PurchaseRequestStatus::Submitted,
                'submitted_at' => now(),
                'submitted_by' => auth('merchant')->id(),
                'revision_notes' => null,
            ])->save();

            return $request;
        });
    }

    public function approve(int|PurchaseRequest $request, ?string $notes = null): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request, $notes) {
            $request = $this->lock($request);

            if (! $request->status->canDecide()) {
                throw new PurchaseRuleException('Hanya Purchase Request yang sudah diajukan yang dapat disetujui.');
            }

            // Pemisahan tugas: pembuat, pengubah terakhir, maupun pengaju tidak boleh menyetujui PR sendiri.
            $separateApprover = $this->settings->get()->separateApprover;
            $approverId = auth('merchant')->id();
            foreach (array_unique(array_filter([$request->created_by, $request->submitted_by, $request->updated_by])) as $makerId) {
                SeparationOfDuties::assertApprover($separateApprover, $makerId, $approverId, 'PR');
            }

            if ($this->approvals->hasActivePendingStep(
                PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                (int) $request->id
            )) {
                $result = $this->approvals->approveCurrentStep(
                    PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                    (int) $request->id,
                    $notes,
                    enforceDistinctApprover: $separateApprover,
                );

                if (! $result['fully_approved']) {
                    return $request;
                }
            }

            $request->forceFill([
                'status' => PurchaseRequestStatus::Approved,
                'approved_at' => now(),
                'approved_by' => auth('merchant')->id(),
            ])->save();

            return $request;
        });
    }

    public function reject(int|PurchaseRequest $request, string $reason): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request, $reason) {
            $request = $this->lock($request);

            if (! $request->status->canDecide()) {
                throw new PurchaseRuleException('Hanya Purchase Request yang sudah diajukan yang dapat ditolak.');
            }

            if ($this->approvals->hasActivePendingStep(
                PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                (int) $request->id,
            )) {
                $this->approvals->decideNegativeOnCurrentStep(
                    PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                    (int) $request->id,
                    PurchaseApprovalStep::STATUS_REJECTED,
                    $reason,
                );
            }

            $request->forceFill([
                'status' => PurchaseRequestStatus::Rejected,
                'rejected_at' => now(),
                'rejected_by' => auth('merchant')->id(),
                'reject_reason' => $reason,
            ])->save();

            if ($request->stock_request_id !== null && class_exists(StockRequestService::class)) {
                $request->loadMissing('items');
                $reverted = $this->aggregateBaseByVariantForStockRequest($request);
                if ($reverted !== []) {
                    app(StockRequestService::class)->rollbackProcurementFromPurchaseRequest(
                        (int) $request->stock_request_id,
                        $reverted,
                    );
                }
            }

            return $request;
        });
    }

    public function requestRevision(int|PurchaseRequest $request, string $reason): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request, $reason) {
            $request = $this->lock($request);

            if (! $request->status->canDecide()) {
                throw new PurchaseRuleException('Hanya Purchase Request yang sudah diajukan yang dapat diminta revisi.');
            }

            if ($this->approvals->hasActivePendingStep(
                PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                (int) $request->id,
            )) {
                $this->approvals->decideNegativeOnCurrentStep(
                    PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                    (int) $request->id,
                    PurchaseApprovalStep::STATUS_REVISION_REQUESTED,
                    $reason,
                );
            }

            $request->forceFill([
                'status' => PurchaseRequestStatus::RevisionRequested,
                'revision_notes' => $reason,
            ])->save();

            return $request;
        });
    }

    private function calculateEstimatedTotal(PurchaseRequest $request): string
    {
        $items = $request->items()->get(['unit_quantity', 'estimated_unit_price']);
        $total = '0.0000';

        foreach ($items as $item) {
            if ($item->estimated_unit_price !== null) {
                $line = bcmul((string) $item->unit_quantity, (string) $item->estimated_unit_price, 4);
                $total = bcadd($total, $line, 4);
            }
        }

        return Numeric::roundHalfUp($total, 2);
    }

    /**
     * Hitung nilai nominal untuk evaluasi Approval Matrix.
     * Jika item tidak memiliki estimated_unit_price, gunakan fallback bertingkat:
     * contract_price -> last_purchase_price -> product_variant_units.cost (atau base unit cost * conversion_rate)
     * agar rule approval berbasis nominal tidak dapat di-bypass dengan mengosongkan harga estimasi.
     */
    private function calculateApprovalAmount(PurchaseRequest $request): string
    {
        $merchantId = $this->requireMerchant();
        $items = $request->items()->get([
            'product_variant_id',
            'unit_id',
            'unit_quantity',
            'conversion_rate',
            'estimated_unit_price',
            'suggested_supplier_id',
        ]);

        if ($items->isEmpty()) {
            return '0.00';
        }

        $missingItems = $items->filter(fn ($item) => $item->estimated_unit_price === null);
        if ($missingItems->isEmpty()) {
            $total = '0.0000';
            foreach ($items as $item) {
                $line = bcmul((string) $item->unit_quantity, (string) $item->estimated_unit_price, 4);
                $total = bcadd($total, $line, 4);
            }

            return Numeric::roundHalfUp($total, 2);
        }

        $missingVariantIds = $missingItems->pluck('product_variant_id')->unique()->values()->all();

        // 1. Batch query product_id & HPP master (product_variant_units)
        $variantRows = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('product_variant_units as pvu', function ($join) use ($merchantId) {
                $join->on('pvu.product_variant_id', '=', 'pv.id')
                    ->where('pvu.merchant_id', '=', $merchantId)
                    ->where('pvu.is_active', '=', true)
                    ->whereNull('pvu.deleted_at');
            })
            ->leftJoin('product_unit_conversions as puc', function ($join) use ($merchantId) {
                $join->on('puc.product_id', '=', 'p.id')
                    ->on('puc.unit_id', '=', 'pvu.unit_id')
                    ->where('puc.merchant_id', '=', $merchantId);
            })
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->whereIn('pv.id', $missingVariantIds)
            ->get([
                'pv.id as product_variant_id',
                'pv.product_id',
                'pvu.unit_id',
                'pvu.cost as unit_cost',
                'puc.is_base',
            ]);

        $productByVariant = [];
        $unitCostByVariantUnit = [];
        $baseCostByVariant = [];
        foreach ($variantRows as $vr) {
            $vid = (int) $vr->product_variant_id;
            $productByVariant[$vid] = (int) $vr->product_id;
            if ($vr->unit_id !== null && $vr->unit_cost !== null) {
                $costStr = Numeric::string($vr->unit_cost, '0');
                $unitCostByVariantUnit["{$vid}:{$vr->unit_id}"] = $costStr;
                if ((bool) $vr->is_base && ! isset($baseCostByVariant[$vid])) {
                    $baseCostByVariant[$vid] = $costStr;
                }
            }
        }

        // 2. Batch query katalog supplier aktif (contract_price -> last_purchase_price)
        $missingProductIds = array_values(array_unique(array_values($productByVariant)));
        $catalogsByProduct = collect();
        $hasContract = $this->hasColumn('product_supplier', 'contract_price');
        $hasLastPrice = $this->hasColumn('product_supplier', 'last_purchase_price');
        if ($missingProductIds !== [] && ($hasContract || $hasLastPrice) && $this->hasTable('product_supplier')) {
            $cols = ['ps.product_id', 'ps.supplier_id'];
            if ($hasContract) {
                $cols[] = 'ps.contract_price';
            }
            if ($hasLastPrice) {
                $cols[] = 'ps.last_purchase_price';
            }
            $hasPreferred = $this->hasColumn('product_supplier', 'is_preferred');

            $catalogsByProduct = DB::table('product_supplier as ps')
                ->join('suppliers as s', 's.id', '=', 'ps.supplier_id')
                ->where('ps.merchant_id', $merchantId)
                ->where('s.merchant_id', $merchantId)
                ->where('s.is_active', true)
                ->whereNull('s.deleted_at')
                ->whereIn('ps.product_id', $missingProductIds)
                ->when($hasPreferred, fn ($q) => $q->orderByDesc('ps.is_preferred'))
                ->orderBy('ps.id')
                ->get($cols)
                ->groupBy('product_id');
        }

        $total = '0.0000';
        foreach ($items as $item) {
            $unitPrice = null;
            if ($item->estimated_unit_price !== null) {
                $unitPrice = Numeric::string($item->estimated_unit_price, '0');
            } else {
                $vid = (int) $item->product_variant_id;
                $conv = Numeric::string($item->conversion_rate, '1');
                $productId = $productByVariant[$vid] ?? null;
                $catalogs = $productId ? ($catalogsByProduct->get($productId) ?? collect()) : collect();
                $catalog = null;
                if ($item->suggested_supplier_id) {
                    $catalog = $catalogs->firstWhere('supplier_id', (int) $item->suggested_supplier_id);
                }
                $catalog ??= $catalogs->first();

                if ($catalog) {
                    $contract = property_exists($catalog, 'contract_price') && $catalog->contract_price !== null
                        ? Numeric::string($catalog->contract_price, '0')
                        : '0';
                    $lastPrice = property_exists($catalog, 'last_purchase_price') && $catalog->last_purchase_price !== null
                        ? Numeric::string($catalog->last_purchase_price, '0')
                        : '0';

                    if (bccomp($contract, '0', 4) > 0) {
                        $unitPrice = bcmul($contract, $conv, 4);
                    } elseif (bccomp($lastPrice, '0', 4) > 0) {
                        $unitPrice = bcmul($lastPrice, $conv, 4);
                    }
                }

                if ($unitPrice === null) {
                    $directCost = $unitCostByVariantUnit["{$vid}:{$item->unit_id}"] ?? '0';
                    $baseCost = $baseCostByVariant[$vid] ?? '0';
                    if (bccomp($directCost, '0', 4) > 0) {
                        $unitPrice = $directCost;
                    } elseif (bccomp($baseCost, '0', 4) > 0) {
                        $unitPrice = bcmul($baseCost, $conv, 4);
                    } else {
                        $unitPrice = '0';
                    }
                }
            }

            $line = bcmul((string) $item->unit_quantity, $unitPrice, 4);
            $total = bcadd($total, $line, 4);
        }

        return Numeric::roundHalfUp($total, 2);
    }

    public function cancel(int|PurchaseRequest $request, string $reason): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request, $reason) {
            $request = $this->lock($request);

            if (! $request->status->canBeCancelled()) {
                throw new PurchaseRuleException('Purchase Request pada status ini tidak dapat dibatalkan.');
            }
            // Sudah ada qty yang dipesan: PR harus DITUTUP (close), bukan dibatalkan.
            if ($request->items()->where('ordered_base_quantity', '>', 0)->exists()) {
                throw new PurchaseRuleException('PR sudah dipesan sebagian. Gunakan Tutup PR, bukan Batalkan.');
            }

            if ($request->status === PurchaseRequestStatus::Submitted) {
                $this->approvals->cancelActiveSteps(
                    PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                    (int) $request->id,
                );
            }

            $request->forceFill([
                'status' => PurchaseRequestStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => auth('merchant')->id(),
                'cancel_reason' => $reason,
            ])->save();

            if ($request->stock_request_id !== null && class_exists(StockRequestService::class)) {
                $request->loadMissing('items');
                $reverted = $this->aggregateBaseByVariantForStockRequest($request);
                if ($reverted !== []) {
                    app(StockRequestService::class)->rollbackProcurementFromPurchaseRequest(
                        (int) $request->stock_request_id,
                        $reverted,
                    );
                }
            }

            return $request;
        });
    }

    /** Tutup manual PR yang sisanya tidak akan dipesan. */
    public function close(int|PurchaseRequest $request): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request) {
            $request = $this->lock($request);

            if (! $request->status->canBeClosed()) {
                throw new PurchaseRuleException('Hanya PR yang disetujui atau dipesan sebagian yang dapat ditutup.');
            }

            $request->loadMissing('items');
            $remainingByVariant = [];
            foreach ($request->items as $item) {
                $remaining = bcsub((string) $item->base_quantity, (string) $item->ordered_base_quantity, 4);
                if (bccomp($remaining, '0', 4) > 0) {
                    $vid = (int) $item->product_variant_id;
                    $remainingByVariant[$vid] = bcadd($remainingByVariant[$vid] ?? '0', $remaining, 4);
                }
            }

            $request->forceFill([
                'status' => PurchaseRequestStatus::Closed,
                'closed_at' => now(),
                'closed_by' => auth('merchant')->id(),
            ])->save();

            if ($request->stock_request_id !== null && $remainingByVariant !== [] && class_exists(StockRequestService::class)) {
                app(StockRequestService::class)->rollbackProcurementFromPurchaseRequest(
                    (int) $request->stock_request_id,
                    $remainingByVariant,
                );
            }

            return $request;
        });
    }

    // -------------------------------------------------------
    // Konversi ke PO
    // -------------------------------------------------------

    /**
     * @return Collection<int,PurchaseOrder>
     */
    public function convertToOrders(array $groups): Collection
    {
        $this->assertEnabled();

        if ($groups === []) {
            throw ValidationException::withMessages(['groups' => 'Pilih minimal satu item untuk dijadikan PO.']);
        }

        return DB::transaction(function () use ($groups) {
            $itemIds = [];
            foreach ($groups as $group) {
                foreach ($group['items'] ?? [] as $entry) {
                    $itemIds[] = (int) $entry['purchase_request_item_id'];
                }
            }
            $itemIds = array_values(array_unique($itemIds));
            if ($itemIds === []) {
                throw ValidationException::withMessages(['groups' => 'Pilih minimal satu item untuk dijadikan PO.']);
            }

            $found = PurchaseRequestItem::query()->whereIn('id', $itemIds)->get(['id', 'purchase_request_id']);
            if ($found->count() !== count($itemIds)) {
                throw new PurchaseRuleException('Ada item Purchase Request yang tidak ditemukan.');
            }
            $requests = PurchaseRequest::query()
                ->whereIn('id', $found->pluck('purchase_request_id')->unique()->sort()->values())
                ->orderBy('id')->lockForUpdate()->get();
            $items = PurchaseRequestItem::query()->whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            if ($items->count() !== count($itemIds)) {
                throw new PurchaseRuleException('Ada item Purchase Request yang tidak ditemukan atau telah diubah bersamaan.');
            }

            $accessibleBranchIds = $this->accessibleBranchIds($this->requireMerchant());
            $merchantId = $this->requireMerchant();
            foreach ($requests as $request) {
                $this->assertRequestAccessible($request, $accessibleBranchIds, $merchantId);
                if (! $request->status->canConvert()) {
                    throw new PurchaseRuleException("PR {$request->document_number} belum disetujui atau sudah tidak dapat dipesan.");
                }
            }

            $requestsById = $requests->keyBy('id');

            $planned = [];
            $prepared = [];
            foreach ($groups as $g => $group) {
                $prepared[$g] = $this->prepareGroup($g, $group, $items, $requestsById, $planned);
            }

            foreach ($planned as $itemId => $qty) {
                if (bccomp($qty, (string) $items->get($itemId)->remaining_base_quantity, 4) > 0) {
                    throw new PurchaseRuleException("Qty yang dipesan melebihi sisa permintaan pada item PR #{$itemId}.");
                }
            }

            $orders = collect();
            $allocations = [];

            foreach ($prepared as $p) {
                $order = $this->orders->create($p['header'], $p['lines']);

                $orderItems = $order->items->sortBy('id')->values();
                foreach ($p['allocations'] as $a) {
                    $allocations[] = [
                        'purchase_request_item_id' => $a['purchase_request_item_id'],
                        'purchase_order_item_id' => $orderItems[$a['line_index']]->id,
                        'base_quantity' => $a['base_quantity'],
                    ];
                }

                $orders->push($order);
            }

            $this->links->link($allocations);

            return $orders;
        });
    }

    private function prepareGroup(int|string $g, array $group, Collection $items, Collection $requestsById, array &$planned): array
    {
        $entries = array_values($group['items'] ?? []);
        if ($entries === []) {
            throw ValidationException::withMessages(["groups.{$g}.items" => 'Setiap PO harus memiliki minimal satu item.']);
        }

        $groupWarehouseId = (int) $group['warehouse_id'];
        $groupBranchId = isset($group['branch_id']) && $group['branch_id'] !== '' ? (int) $group['branch_id'] : null;

        $merchantId = $this->requireMerchant();
        $this->assertLocationAccessible($groupWarehouseId, $groupBranchId, $this->accessibleBranchIds($merchantId), $merchantId);
        $this->assertSupplier((int) $group['supplier_id'], "groups.{$g}.supplier_id");
        $this->assertWarehouse($groupWarehouseId, $groupBranchId, "groups.{$g}.");

        $lines = [];
        $seenItems = [];
        foreach ($entries as $e => $entry) {
            $itemId = (int) $entry['purchase_request_item_id'];
            if (isset($seenItems[$itemId])) {
                throw ValidationException::withMessages(["groups.{$g}.items.{$e}.purchase_request_item_id" => 'Item PR yang sama dipilih dua kali dalam satu PO.']);
            }
            $seenItems[$itemId] = true;

            $prItem = $items->get($itemId);
            $pr = $requestsById->get($prItem->purchase_request_id);
            if ($pr !== null) {
                $prBranchId = $pr->branch_id !== null ? (int) $pr->branch_id : null;
                if ((int) $pr->warehouse_id !== $groupWarehouseId || $prBranchId !== $groupBranchId) {
                    throw ValidationException::withMessages([
                        "groups.{$g}.warehouse_id" => "Gudang atau cabang PO harus sama dengan tujuan pada PR {$pr->document_number}.",
                    ]);
                }
            }

            $lines[] = array_merge($entry, [
                'product_variant_id' => $prItem->product_variant_id,
                'unit_id' => $entry['unit_id'] ?? $prItem->unit_id,
            ]);
        }

        $resolved = $this->lineResolver->resolve($lines, '0');

        $poLines = [];
        $lineIndexByKey = [];
        $allocations = [];

        foreach ($entries as $e => $entry) {
            $qty = Numeric::string($entry['unit_quantity'] ?? null);
            if (! preg_match('/^\d+(\.\d{1,4})?$/', $qty) || bccomp($qty, '0', 4) <= 0) {
                throw ValidationException::withMessages(["groups.{$g}.items.{$e}.unit_quantity" => 'Jumlah harus angka lebih besar dari 0 (maksimal 4 desimal).']);
            }

            $itemId = (int) $entry['purchase_request_item_id'];
            $base = Quantity::toBase($qty, (string) $resolved[$e]['conversion_rate']);
            $planned[$itemId] = bcadd($planned[$itemId] ?? '0', $base, 4);

            $variantId = (int) $resolved[$e]['product_variant_id'];
            $unitId = (int) $resolved[$e]['unit_id'];
            $key = "{$variantId}:{$unitId}";

            $signature = [
                Numeric::string($entry['unit_price'] ?? null),
                (string) ($entry['discount_type'] ?? ''),
                Numeric::string($entry['discount_value'] ?? null),
                (string) ($entry['tax_rate'] ?? ''),
            ];

            if (! isset($lineIndexByKey[$key])) {
                $lineIndexByKey[$key] = count($poLines);
                $poLines[] = [
                    'product_variant_id' => $variantId,
                    'unit_id' => $unitId,
                    'unit_quantity' => $qty,
                    'unit_price' => $entry['unit_price'] ?? null,
                    'discount_type' => $entry['discount_type'] ?? null,
                    'discount_value' => $entry['discount_value'] ?? null,
                    'tax_rate' => $entry['tax_rate'] ?? null,
                    'notes' => $entry['notes'] ?? null,
                    '_signature' => $signature,
                ];
            } else {
                $index = $lineIndexByKey[$key];
                if ($poLines[$index]['_signature'] !== $signature) {
                    throw ValidationException::withMessages(["groups.{$g}.items.{$e}.unit_price" => 'Harga, diskon, atau pajak berbeda untuk produk yang sama dalam satu PO. Samakan atau pisahkan menjadi PO lain.']);
                }
                $poLines[$index]['unit_quantity'] = bcadd($poLines[$index]['unit_quantity'], $qty, 4);
            }

            $allocations[] = [
                'purchase_request_item_id' => $itemId,
                'line_index' => $lineIndexByKey[$key],
                'base_quantity' => $base,
            ];
        }

        $poLines = array_map(static fn (array $line): array => Arr::except($line, ['_signature']), $poLines);

        return [
            'header' => Arr::only($group, [
                'branch_id', 'supplier_id', 'warehouse_id', 'order_date', 'expected_date', 'notes',
                'is_tax_inclusive', 'discount_type', 'discount_value',
            ]),
            'lines' => $poLines,
            'allocations' => $allocations,
        ];
    }

    private function prepareItems(array $lines, ?int $warehouseId = null, ?int $branchId = null): array
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['items' => 'Purchase Request harus memiliki minimal satu item.']);
        }

        $lines = array_values($lines);
        $resolved = $this->lineResolver->resolve($lines, '0');
        $this->assertSuppliers($lines);

        $variantIds = array_values(array_unique(array_map(
            static fn (array $line): int => (int) $line['product_variant_id'],
            $resolved
        )));

        $this->assertItemsAllowedByScope($variantIds, $warehouseId, $branchId);

        $stocksByVariant = ($warehouseId !== null && $warehouseId > 0 && $variantIds !== [])
            ? DB::table('warehouse_stocks')
                ->where('merchant_id', $this->requireMerchant())
                ->where('warehouse_id', $warehouseId)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('quantity', 'product_variant_id')
            : collect();

        $rows = [];
        $seen = [];
        foreach ($resolved as $i => $line) {
            $qty = Numeric::string($line['unit_quantity'] ?? null);
            if (! preg_match('/^\d+(\.\d{1,4})?$/', $qty) || bccomp($qty, '0', 4) <= 0) {
                throw ValidationException::withMessages(["items.{$i}.unit_quantity" => 'Jumlah harus angka lebih besar dari 0 (maksimal 4 desimal).']);
            }

            $variantId = (int) $line['product_variant_id'];
            if (isset($seen[$variantId])) {
                throw ValidationException::withMessages(["items.{$i}.product_variant_id" => 'Produk tersebut sudah ada pada baris lain.']);
            }
            $seen[$variantId] = true;

            $rawStock = $stocksByVariant->get($variantId);
            $onHandSnapshot = $rawStock !== null ? Numeric::string($rawStock, '0.0000') : '0.0000';

            $rows[] = [
                'product_variant_id' => $variantId,
                'unit_id' => (int) $line['unit_id'],
                'unit_quantity' => $qty,
                'conversion_rate' => Numeric::string($line['conversion_rate']),
                'base_quantity' => Quantity::toBase($qty, Numeric::string($line['conversion_rate'])),
                'on_hand_base_quantity' => $onHandSnapshot,
                'suggested_supplier_id' => isset($line['suggested_supplier_id']) && (int) $line['suggested_supplier_id'] > 0
                    ? (int) $line['suggested_supplier_id']
                    : null,
                'estimated_unit_price' => $this->optionalAmount($line['estimated_unit_price'] ?? null, "items.{$i}.estimated_unit_price"),
                'notes' => $line['notes'] ?? null,
            ];
        }

        return $rows;
    }

    private function optionalAmount(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $amount = Numeric::string($value);
        if (! preg_match('/^\d+(\.\d{1,4})?$/', $amount)) {
            throw ValidationException::withMessages([$field => 'Nilai harus angka tidak negatif (maksimal 4 desimal).']);
        }

        return $amount;
    }

    private function source(array $data): PurchaseRequestSource
    {
        return PurchaseRequestSource::tryFrom((string) ($data['source'] ?? 'manual'))
            ?? throw ValidationException::withMessages(['source' => 'Sumber Purchase Request tidak valid.']);
    }

    private function assertWarehouse(int $warehouseId, mixed $branchId, string $fieldPrefix = ''): void
    {
        $merchantId = $this->requireMerchant();

        $exists = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('id', $warehouseId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages(["{$fieldPrefix}warehouse_id" => 'Gudang tidak aktif atau bukan bagian dari merchant ini.']);
        }

        if ($branchId !== null && $branchId !== '') {
            $linked = DB::table('branch_warehouses as bw')
                ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                ->where('bw.merchant_id', $merchantId)
                ->where('b.merchant_id', $merchantId)
                ->where('bw.warehouse_id', $warehouseId)
                ->where('bw.branch_id', (int) $branchId)
                ->where('bw.is_active', true)
                ->where('b.is_active', true)
                ->whereNull('b.deleted_at')
                ->exists();

            if (! $linked) {
                throw ValidationException::withMessages(["{$fieldPrefix}branch_id" => 'Cabang tidak aktif atau tidak terhubung dengan gudang yang dipilih.']);
            }
        }
    }

    private function assertSupplier(int $supplierId, string $field): void
    {
        $exists = DB::table('suppliers')
            ->where('merchant_id', $this->requireMerchant())
            ->where('id', $supplierId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([$field => 'Supplier tidak aktif atau tidak ditemukan.']);
        }
    }

    private function assertSuppliers(array $lines): void
    {
        $ids = collect($lines)->pluck('suggested_supplier_id')->filter()->map(fn ($id) => (int) $id)->unique();
        if ($ids->isEmpty()) {
            return;
        }

        $valid = DB::table('suppliers')
            ->where('merchant_id', $this->requireMerchant())
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->pluck('id')
            ->map(fn ($id) => (int) $id);

        foreach ($lines as $i => $line) {
            $id = (int) ($line['suggested_supplier_id'] ?? 0);
            if ($id > 0 && ! $valid->contains($id)) {
                throw ValidationException::withMessages(["items.{$i}.suggested_supplier_id" => 'Supplier tidak aktif atau tidak ditemukan.']);
            }
        }
    }

    private function assertEnabled(): void
    {
        if (! $this->settings->get()->requestEnabled) {
            throw new PurchaseRuleException('Fitur Purchase Request belum diaktifkan untuk merchant ini.');
        }
    }

    private function lock(int|PurchaseRequest $request): PurchaseRequest
    {
        $merchantId = $this->requireMerchant();
        $id = $request instanceof PurchaseRequest ? $request->getKey() : $request;

        $locked = PurchaseRequest::query()->lockForUpdate()->findOrFail($id);
        $this->assertRequestAccessible($locked, $this->accessibleBranchIds($merchantId), $merchantId);

        return $locked;
    }

    private function applyPendingMyApprovalFilter($query, int $merchantId): void
    {
        $query->where('status', PurchaseRequestStatus::Submitted->value);

        $user = auth()->guard('merchant')->user() ?? auth()->user();
        $currentUserId = $user?->id ? (int) $user->id : null;
        $separateApprover = $this->settings->get()->separateApprover;

        if ($separateApprover && $currentUserId !== null) {
            $query->where(function ($q) use ($currentUserId) {
                $q->where(fn ($c) => $c->whereNull('created_by')->orWhere('created_by', '!=', $currentUserId))
                    ->where(fn ($s) => $s->whereNull('submitted_by')->orWhere('submitted_by', '!=', $currentUserId))
                    ->where(fn ($u) => $u->whereNull('updated_by')->orWhere('updated_by', '!=', $currentUserId));
            });
        }

        if ($currentUserId === null || ! $this->hasTable('purchase_approval_steps')) {
            return;
        }

        if ($separateApprover) {
            $query->whereNotExists(function ($q) use ($merchantId, $currentUserId) {
                $q->selectRaw('1')
                    ->from('purchase_approval_steps as pas_done')
                    ->join('purchase_approval_steps as pas_pending', function ($join) {
                        $join->on('pas_pending.approvable_type', '=', 'pas_done.approvable_type')
                            ->on('pas_pending.approvable_id', '=', 'pas_done.approvable_id')
                            ->on('pas_pending.cycle', '=', 'pas_done.cycle');
                    })
                    ->whereColumn('pas_done.approvable_id', 'purchase_requests.id')
                    ->where('pas_done.merchant_id', $merchantId)
                    ->where('pas_done.approvable_type', PurchaseApprovalRule::DOC_PURCHASE_REQUEST)
                    ->where('pas_done.status', PurchaseApprovalStep::STATUS_APPROVED)
                    ->where('pas_done.acted_by', $currentUserId)
                    ->where('pas_pending.status', PurchaseApprovalStep::STATUS_PENDING);
            });
        }

        if (! $this->isOwnerUser($user)) {
            $userRoleIds = $this->userRoleIds($user);
            $query->where(function ($q) use ($merchantId, $currentUserId, $userRoleIds) {
                $q->whereNotExists(function ($noStep) use ($merchantId) {
                    $noStep->selectRaw('1')
                        ->from('purchase_approval_steps as pas')
                        ->whereColumn('pas.approvable_id', 'purchase_requests.id')
                        ->where('pas.merchant_id', $merchantId)
                        ->where('pas.approvable_type', PurchaseApprovalRule::DOC_PURCHASE_REQUEST)
                        ->where('pas.status', PurchaseApprovalStep::STATUS_PENDING);
                })->orWhereExists(function ($eligible) use ($merchantId, $currentUserId, $userRoleIds) {
                    $eligible->selectRaw('1')
                        ->from('purchase_approval_steps as pas')
                        ->whereColumn('pas.approvable_id', 'purchase_requests.id')
                        ->where('pas.merchant_id', $merchantId)
                        ->where('pas.approvable_type', PurchaseApprovalRule::DOC_PURCHASE_REQUEST)
                        ->where('pas.status', PurchaseApprovalStep::STATUS_PENDING)
                        ->where(function ($target) use ($currentUserId, $userRoleIds) {
                            $target->where('pas.user_id', $currentUserId);
                            if ($userRoleIds !== []) {
                                $target->orWhereIn('pas.role_id', $userRoleIds);
                            }
                        });
                });
            });
        }
    }

    private function hydrateListMetadata(Collection $rows, int $merchantId): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $prIds = $rows->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $progressByPr = DB::table('purchase_request_items')
            ->where('merchant_id', $merchantId)
            ->whereIn('purchase_request_id', $prIds)
            ->groupBy('purchase_request_id')
            ->selectRaw('purchase_request_id, COALESCE(SUM(base_quantity), 0) as total_base, COALESCE(SUM(ordered_base_quantity), 0) as ordered_base')
            ->get()
            ->keyBy('purchase_request_id');

        $submittedIds = $rows
            ->filter(fn (PurchaseRequest $pr) => $pr->status === PurchaseRequestStatus::Submitted)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $hasStepsTable = $submittedIds !== [] && $this->hasTable('purchase_approval_steps');
        $pendingSteps = $hasStepsTable
            ? $this->approvals->getPendingStepsForDocuments(PurchaseApprovalRule::DOC_PURCHASE_REQUEST, $submittedIds)
            : collect();

        $user = auth()->guard('merchant')->user() ?? auth()->user();
        $currentUserId = $user?->id ? (int) $user->id : null;
        $isOwner = $this->isOwnerUser($user);
        $userRoleIds = $isOwner ? [] : $this->userRoleIds($user);
        $separateApprover = $this->settings->get()->separateApprover;

        $alreadyApprovedKeys = collect();
        if ($hasStepsTable && $separateApprover && $currentUserId !== null) {
            $alreadyApprovedKeys = PurchaseApprovalStep::query()
                ->where('approvable_type', PurchaseApprovalRule::DOC_PURCHASE_REQUEST)
                ->whereIn('approvable_id', $submittedIds)
                ->where('status', PurchaseApprovalStep::STATUS_APPROVED)
                ->where('acted_by', $currentUserId)
                ->get(['approvable_id', 'cycle'])
                ->mapWithKeys(fn ($s) => ["{$s->approvable_id}:{$s->cycle}" => true]);
        }

        foreach ($rows as $row) {
            $agg = $progressByPr->get($row->id);
            $orderedPercentage = 0;
            if ($agg) {
                $totalBase = Numeric::string($agg->total_base, '0');
                $orderedBase = Numeric::string($agg->ordered_base, '0');
                if (bccomp($totalBase, '0', 4) > 0) {
                    $pct = Numeric::roundHalfUp(bcdiv(bcmul($orderedBase, '100', 4), $totalBase, 2), 0);
                    $orderedPercentage = min(100, max(0, (int) $pct));
                }
            }
            $row->setAttribute('ordered_percentage', $orderedPercentage);

            if ($row->status !== PurchaseRequestStatus::Submitted) {
                $row->setAttribute('current_approval_step', null);
                $row->setAttribute('can_current_user_approve', null);

                continue;
            }

            /** @var ?PurchaseApprovalStep $step */
            $step = $pendingSteps->get($row->id);
            $row->setAttribute('current_approval_step', $step ? [
                'id' => $step->id,
                'cycle' => $step->cycle,
                'level' => $step->level,
                'label' => $step->label,
                'role_id' => $step->role_id,
                'role_name' => $step->role_name,
                'user_id' => $step->user_id,
                'user_name' => $step->assignedUser?->name,
            ] : null);

            $isMaker = $separateApprover && $currentUserId !== null && in_array(
                $currentUserId,
                array_map('intval', array_filter([$row->created_by, $row->submitted_by, $row->updated_by])),
                true,
            );

            if ($isMaker) {
                $row->setAttribute('can_current_user_approve', false);

                continue;
            }

            if (! $step) {
                $row->setAttribute('can_current_user_approve', $currentUserId !== null);

                continue;
            }

            if ($separateApprover && $currentUserId !== null && $alreadyApprovedKeys->has("{$row->id}:{$step->cycle}")) {
                $row->setAttribute('can_current_user_approve', false);

                continue;
            }

            $canAct = $isOwner
                || ($step->user_id !== null && (int) $step->user_id === $currentUserId)
                || ($step->role_id !== null && in_array((int) $step->role_id, $userRoleIds, true));

            $row->setAttribute('can_current_user_approve', $canAct);
        }
    }

    /**
     * @return array<int, int>|null null = akses semua cabang
     */
    private function accessibleBranchIds(int $merchantId): ?array
    {
        $user = auth()->guard('merchant')->user() ?? auth()->user();
        if (! $user) {
            return null;
        }

        if ($this->isOwnerUser($user) || (bool) ($user->is_all_branches ?? false)) {
            return null;
        }

        if (! $this->hasTable('user_branches')) {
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

    private function applyBranchScope($query, ?array $accessibleBranchIds, int $merchantId, string $prAlias = 'purchase_requests'): void
    {
        if ($accessibleBranchIds === null) {
            return;
        }

        if ($accessibleBranchIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function ($scope) use ($accessibleBranchIds, $merchantId, $prAlias) {
            $scope->whereIn("{$prAlias}.branch_id", $accessibleBranchIds)
                ->orWhere(function ($whScope) use ($accessibleBranchIds, $merchantId, $prAlias) {
                    $whScope->whereNull("{$prAlias}.branch_id")
                        ->whereExists(function ($bw) use ($accessibleBranchIds, $merchantId, $prAlias) {
                            $bw->selectRaw('1')
                                ->from('branch_warehouses as bw')
                                ->whereColumn('bw.warehouse_id', "{$prAlias}.warehouse_id")
                                ->where('bw.merchant_id', $merchantId)
                                ->where('bw.is_active', true)
                                ->whereIn('bw.branch_id', $accessibleBranchIds);
                        });
                });
        });
    }

    private function assertRequestAccessible(PurchaseRequest $request, ?array $accessibleBranchIds, int $merchantId): void
    {
        if ($accessibleBranchIds === null) {
            return;
        }

        if ($accessibleBranchIds === []) {
            abort(403, 'Anda tidak memiliki akses ke cabang pada Purchase Request ini.');
        }

        if ($request->branch_id !== null) {
            abort_unless(
                in_array((int) $request->branch_id, $accessibleBranchIds, true),
                403,
                'Anda tidak memiliki akses ke Purchase Request cabang lain.',
            );

            return;
        }

        $allowedViaWarehouse = DB::table('branch_warehouses')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', (int) $request->warehouse_id)
            ->where('is_active', true)
            ->whereIn('branch_id', $accessibleBranchIds)
            ->exists();

        abort_unless($allowedViaWarehouse, 403, 'Anda tidak memiliki akses ke Purchase Request gudang lain.');
    }

    private function assertLocationAccessible(int $warehouseId, ?int $branchId, ?array $accessibleBranchIds, int $merchantId): void
    {
        if ($accessibleBranchIds === null) {
            return;
        }

        if ($accessibleBranchIds === []) {
            abort(403, 'Anda tidak memiliki akses ke cabang/gudang ini.');
        }

        if ($branchId !== null) {
            abort_unless(
                in_array($branchId, $accessibleBranchIds, true),
                403,
                'Anda tidak memiliki akses ke cabang ini.',
            );
        }

        $allowedWarehouse = DB::table('branch_warehouses')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->where('is_active', true)
            ->whereIn('branch_id', $accessibleBranchIds)
            ->exists();

        abort_unless($allowedWarehouse, 403, 'Anda tidak memiliki akses ke gudang ini.');
    }

    private function isOwnerUser(mixed $user): bool
    {
        if (! $user) {
            return false;
        }

        if ((bool) ($user->is_owner ?? false)) {
            return true;
        }

        if ($this->hasTable('roles') && $this->hasTable('model_has_roles') && method_exists($user, 'hasRole')) {
            return (bool) $user->hasRole('owner');
        }

        return false;
    }

    /** @return list<int> */
    private function userRoleIds(mixed $user): array
    {
        if (! $user || ! $this->hasTable('roles') || ! $this->hasTable('model_has_roles') || ! method_exists($user, 'roles')) {
            return [];
        }

        return $user->roles()
            ->pluck('roles.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function hasColumn(string $table, string $column): bool
    {
        if (DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:') {
            return Schema::hasColumn($table, $column);
        }

        $key = "{$table}.{$column}";

        return self::$columnCache[$key] ??= Schema::hasColumn($table, $column);
    }

    private function hasTable(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:') {
            return Schema::hasTable($table);
        }

        return self::$tableCache[$table] ??= Schema::hasTable($table);
    }

    /**
     * Resolusi kebijakan cakupan produk PR berdasarkan setting merchant `purchase.pr_product_scope`:
     * - all            : bebas semua produk stok aktif (katalog cabang hanya untuk prioritas & badge)
     * - branch_soft    : PR gudang bebas; PR cabang default katalog cabang + non-jual (bisa override via include_unassigned)
     * - branch_strict  : PR gudang bebas; PR cabang KETAT katalog cabang + non-jual (divalidasi di dropdown & server)
     * - warehouse_type : distribution_center bebas; storage mengikuti katalog cabang (branch_id atau cabang terhubung)
     *
     * @return array{scope: string, warehouse_type: ?string, catalog_branch_ids: list<int>, should_filter: bool, strict_enforce: bool}
     */
    private function resolveScopeContext(?int $warehouseId, ?int $branchId, bool $includeUnassigned = false): array
    {
        $merchantId = $this->requireMerchant();
        $scope = $this->settings->get()->prProductScope;

        $warehouseType = null;
        if ($warehouseId !== null && $warehouseId > 0) {
            $warehouseType = DB::table('warehouses')
                ->where('merchant_id', $merchantId)
                ->where('id', $warehouseId)
                ->value('type');
            $warehouseType = is_string($warehouseType) && $warehouseType !== '' ? $warehouseType : 'storage';
        }

        $catalogBranchIds = [];
        if ($branchId !== null && $branchId > 0) {
            $catalogBranchIds = [$branchId];
        } elseif ($scope === 'warehouse_type' && $warehouseType !== 'distribution_center' && $warehouseId !== null && $warehouseId > 0) {
            $catalogBranchIds = DB::table('branch_warehouses')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('is_active', true)
                ->pluck('branch_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $shouldFilter = match ($scope) {
            'all' => false,
            'branch_soft' => $branchId !== null && $branchId > 0 && ! $includeUnassigned,
            'branch_strict' => $branchId !== null && $branchId > 0,
            'warehouse_type' => $warehouseType !== 'distribution_center' && $catalogBranchIds !== [],
            default => $branchId !== null && $branchId > 0 && ! $includeUnassigned,
        };

        $strictEnforce = match ($scope) {
            'branch_strict' => $branchId !== null && $branchId > 0,
            'warehouse_type' => $warehouseType !== 'distribution_center' && $catalogBranchIds !== [],
            default => false,
        };

        return [
            'scope' => $scope,
            'warehouse_type' => $warehouseType,
            'catalog_branch_ids' => $catalogBranchIds,
            'should_filter' => $shouldFilter,
            'strict_enforce' => $strictEnforce,
        ];
    }

    /**
     * @param  list<int>  $variantIds
     */
    private function assertItemsAllowedByScope(array $variantIds, ?int $warehouseId, ?int $branchId): void
    {
        if ($variantIds === [] || ($warehouseId === null && $branchId === null)) {
            return;
        }

        $scopeCtx = $this->resolveScopeContext($warehouseId, $branchId, false);
        if (! $scopeCtx['strict_enforce'] || $scopeCtx['catalog_branch_ids'] === []) {
            return;
        }

        $merchantId = $this->requireMerchant();
        $sellableVariantIds = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->whereIn('pv.id', $variantIds)
            ->where('p.can_be_sold', true)
            ->pluck('pv.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($sellableVariantIds === []) {
            return;
        }

        $allowedIds = DB::table('branch_active_products')
            ->where('merchant_id', $merchantId)
            ->whereIn('branch_id', $scopeCtx['catalog_branch_ids'])
            ->whereIn('product_variant_id', $sellableVariantIds)
            ->pluck('product_variant_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $disallowed = array_values(array_diff($sellableVariantIds, $allowedIds));
        if ($disallowed !== []) {
            throw new PurchaseRuleException(
                'Terdapat produk jual yang tidak terdaftar pada katalog cabang sesuai kebijakan cakupan produk PR merchant.'
            );
        }
    }

    /** @return array<int, string> */
    private function aggregateBaseByVariantForStockRequest(PurchaseRequest $request): array
    {
        $map = [];
        foreach ($request->items as $item) {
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
}
