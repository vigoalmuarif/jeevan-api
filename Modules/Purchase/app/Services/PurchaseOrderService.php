<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Purchase\Contracts\PurchaseOrderRequestLinkResolver;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\Purchase\Enums\PurchaseOrderStatus;
use Modules\Purchase\Events\PurchaseOrderCancelled;
use Modules\Purchase\Events\PurchaseOrderClosed;
use Modules\Purchase\Events\PurchaseOrderDeleted;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\PurchaseApprovalRule;
use Modules\Purchase\Models\PurchaseApprovalStep;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseOrderItem;
use Modules\Purchase\Support\Numeric;
use Modules\Purchase\Support\SeparationOfDuties;
use Spatie\QueryBuilder\Exceptions\InvalidSortQuery;

/**
 * Siklus hidup Purchase Order: create/update/delete draft, approve, cancel, close,
 * serta pencatatan penerimaan barang (dipanggil GoodsReceiptService).
 *
 * Format input (sudah tervalidasi Form Request):
 *   $data  : branch_id?, supplier_id, warehouse_id, order_date, expected_date?, notes?,
 *            is_tax_inclusive?, discount_type?, discount_value?
 *   $lines : list of [product_variant_id, unit_id, unit_quantity, unit_price,
 *            discount_type?, discount_value?, tax_rate? (null = default), notes?]
 *
 * Semua method yang mengubah data berjalan dalam DB::transaction() dan MENGUNCI baris PO
 * (lockForUpdate) sebelum memeriksa status, sehingga dua aksi bersamaan tidak lolos keduanya.
 */
class PurchaseOrderService
{
    /** Kolom header yang boleh berasal dari input user. */
    private const HEADER_FIELDS = ['branch_id', 'supplier_id', 'warehouse_id', 'order_date', 'expected_date', 'notes'];

    public function __construct(
        private readonly PurchaseDocumentPreparer $preparer,
        private readonly PurchaseDocumentNumberService $numbers,
        private readonly PurchaseSettingsResolver $settings,
        private readonly PurchaseOrderRequestLinkResolver $requestLinks,
        private readonly PurchaseApprovalService $approvals,
    ) {}

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $filters = $this->extractListFilters($request);
        $perPage = max(1, min((int) $request->integer('per_page', 15), 100));

        $query = PurchaseOrder::query()
            ->with(['supplier:id,name,code', 'warehouse:id,name,code', 'branch:id,name'])
            ->withCount('items');

        $this->applyListFilters($query, $filters, $merchantId, $accessibleBranchIds);
        $this->applyListSorting($query, $filters);

        $paginator = $query->paginate($perPage)->appends($request->query());
        $this->hydrateListMetadata($paginator->getCollection(), $merchantId);

        return $paginator;
    }

    public function getSummary(Request $request): array
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $filters = $this->extractListFilters($request);

        $query = PurchaseOrder::query();
        $this->applyListFilters($query, $filters, $merchantId, $accessibleBranchIds);

        $today = today()->toDateString();

        $totals = $query
            ->reorder()
            ->select([])
            ->selectRaw("
                COUNT(*) as total_count,
                COALESCE(SUM(CASE WHEN purchase_orders.status = 'draft' THEN 1 ELSE 0 END), 0) as draft_count,
                COALESCE(SUM(CASE WHEN purchase_orders.status = 'pending_approval' THEN 1 ELSE 0 END), 0) as pending_approval_count,
                COALESCE(SUM(CASE WHEN purchase_orders.status = 'revision_requested' THEN 1 ELSE 0 END), 0) as revision_requested_count,
                COALESCE(SUM(CASE WHEN purchase_orders.status IN ('approved', 'partially_received') THEN 1 ELSE 0 END), 0) as open_receiving_count,
                COALESCE(SUM(CASE WHEN purchase_orders.status IN ('approved', 'partially_received') AND purchase_orders.expected_date IS NOT NULL AND purchase_orders.expected_date < ? THEN 1 ELSE 0 END), 0) as overdue_count,
                COALESCE(SUM(CASE WHEN purchase_orders.status = 'received' THEN 1 ELSE 0 END), 0) as received_count,
                COALESCE(SUM(CASE WHEN purchase_orders.status IN ('closed', 'cancelled', 'rejected') THEN 1 ELSE 0 END), 0) as closed_cancelled_count,
                COALESCE(SUM(purchase_orders.grand_total), 0) as total_amount,
                COALESCE(SUM(CASE WHEN purchase_orders.status NOT IN ('cancelled', 'rejected') THEN purchase_orders.grand_total ELSE 0 END), 0) as active_amount
            ", [$today])
            ->first();

        return [
            'total_count' => (int) ($totals->total_count ?? 0),
            'draft_count' => (int) ($totals->draft_count ?? 0),
            'pending_approval_count' => (int) ($totals->pending_approval_count ?? 0),
            'revision_requested_count' => (int) ($totals->revision_requested_count ?? 0),
            'open_receiving_count' => (int) ($totals->open_receiving_count ?? 0),
            'overdue_count' => (int) ($totals->overdue_count ?? 0),
            'received_count' => (int) ($totals->received_count ?? 0),
            'closed_cancelled_count' => (int) ($totals->closed_cancelled_count ?? 0),
            'total_amount' => Numeric::roundHalfUp($totals->total_amount ?? '0', 2),
            'active_amount' => Numeric::roundHalfUp($totals->active_amount ?? '0', 2),
        ];
    }

    public function searchSuppliers(?string $search = null, int $limit = 30): Collection
    {
        $merchantId = $this->requireMerchant();
        $limit = max(1, min($limit, 100));

        $query = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at');

        $trimmed = $search !== null ? trim($search) : '';
        if ($trimmed !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($trimmed));
            $like = '%'.$escaped.'%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(code, '')) LIKE ? ESCAPE '\\'", [$like]);
            });
        }

        return $query
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'name', 'code', 'payment_term_days'])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'code' => $row->code,
                'payment_term_days' => (int) ($row->payment_term_days ?? 0),
            ]);
    }

    public function find(int $id): PurchaseOrder
    {
        $merchantId = $this->requireMerchant();

        $order = PurchaseOrder::query()->findOrFail($id);
        $this->assertOrderAccessible($order, $this->accessibleBranchIds($merchantId), $merchantId);

        return $this->hydrateForResponse($order);
    }

    public function hydrateForResponse(PurchaseOrder $order): PurchaseOrder
    {
        $merchantId = $this->requireMerchant();

        $supplierCols = ['id', 'name', 'code', 'payment_term_days', 'phone', 'email'];
        if (Schema::hasColumn('suppliers', 'address')) {
            $supplierCols[] = 'address';
        }

        $relations = [
            'supplier:'.implode(',', $supplierCols),
            'warehouse:id,name,code',
            'branch:id,name',
            'items.productVariant.product:id,name',
            'items.unit:id,name,code',
            'goodsReceipts:id,purchase_order_id,document_number,status,receipt_date',
            'creator:id,name',
            'updater:id,name',
            'submitter:id,name',
            'approver:id,name',
            'rejecter:id,name',
            'canceller:id,name',
        ];
        if (Schema::hasColumn('purchase_orders', 'closed_by')) {
            $relations[] = 'closer:id,name';
        }

        $order->load($relations);
        $this->attachAvailableUnits($order);
        $this->attachReturnSummary($order, $merchantId);
        $order->setAttribute(
            'approval_summary',
            Schema::hasTable('purchase_approval_steps')
                ? $this->approvals->getDocumentApprovalSummary(PurchaseApprovalRule::DOC_PURCHASE_ORDER, (int) $order->id)
                : ['approval_steps' => [], 'current_approval_step' => null, 'can_current_user_approve' => null]
        );
        $order->setAttribute('linked_purchase_requests', $this->requestLinks->getLinkedRequestsForOrder($order));

        return $order;
    }

    private function attachReturnSummary(PurchaseOrder $order, int $merchantId): void
    {
        $poItemIds = $order->items->pluck('id')->filter()->values()->all();
        $returnedQuantities = [];

        if ($poItemIds !== [] && Schema::hasTable('purchase_return_items') && Schema::hasTable('purchase_returns')) {
            $returnedQuantities = DB::table('purchase_return_items as pri')
                ->join('purchase_returns as pr', 'pr.id', '=', 'pri.purchase_return_id')
                ->join('goods_receipt_items as gri', 'gri.id', '=', 'pri.goods_receipt_item_id')
                ->where('pr.merchant_id', $merchantId)
                ->where('pri.merchant_id', $merchantId)
                ->where('gri.merchant_id', $merchantId)
                ->whereIn('gri.purchase_order_item_id', $poItemIds)
                ->where('pr.status', DocumentStatus::Posted->value)
                ->whereNull('pr.deleted_at')
                ->groupBy('gri.purchase_order_item_id')
                ->selectRaw('gri.purchase_order_item_id, SUM(pri.base_quantity) as total_returned_base')
                ->pluck('total_returned_base', 'purchase_order_item_id')
                ->all();
        }

        $receiptIds = $order->goodsReceipts->pluck('id')->filter()->values()->all();
        $receiptReturns = [];

        if ($receiptIds !== [] && Schema::hasTable('purchase_returns')) {
            $receiptReturns = DB::table('purchase_returns')
                ->where('merchant_id', $merchantId)
                ->whereIn('goods_receipt_id', $receiptIds)
                ->where('status', DocumentStatus::Posted->value)
                ->whereNull('deleted_at')
                ->groupBy('goods_receipt_id')
                ->selectRaw('goods_receipt_id, COUNT(*) as return_count')
                ->pluck('return_count', 'goods_receipt_id')
                ->all();
        }

        $order->setAttribute('returned_quantities_by_item', $returnedQuantities);
        $order->setAttribute('receipt_return_counts', $receiptReturns);
    }

    private function attachAvailableUnits(PurchaseOrder $order): void
    {
        $variantIds = $order->items->pluck('product_variant_id')->filter()->unique()->values()->all();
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

        $productIds = $order->items
            ->map(fn ($item) => $item->productVariant?->product_id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $hasCatalogTable = $productIds !== [] && Schema::hasTable('product_supplier');

        $catalogSuppliersByProduct = $hasCatalogTable
            ? DB::table('product_supplier')
                ->where('merchant_id', $merchantId)
                ->whereIn('product_id', $productIds)
                ->get(['product_id', 'supplier_id'])
                ->groupBy('product_id')
                ->map(fn ($rows) => $rows->pluck('supplier_id')->map(fn ($id) => (int) $id)->unique()->values()->all())
            : collect();

        $catalogForSupplier = $hasCatalogTable && $order->supplier_id
            ? DB::table('product_supplier')
                ->where('merchant_id', $merchantId)
                ->where('supplier_id', (int) $order->supplier_id)
                ->whereIn('product_id', $productIds)
                ->get(['product_id', 'contract_price', 'last_purchase_price'])
                ->keyBy('product_id')
            : collect();

        foreach ($order->items as $item) {
            $productId = $item->productVariant?->product_id;
            $catalog = $productId ? $catalogForSupplier->get($productId) : null;
            $baseSuggested = null;
            if ($catalog) {
                if ($catalog->contract_price !== null && (float) $catalog->contract_price > 0) {
                    $baseSuggested = (string) $catalog->contract_price;
                } elseif ($catalog->last_purchase_price !== null && (float) $catalog->last_purchase_price > 0) {
                    $baseSuggested = (string) $catalog->last_purchase_price;
                }
            }

            $units = ($unitsByVariant->get($item->product_variant_id) ?? collect())->map(function ($u) use ($baseSuggested) {
                $unitCost = $u->unit_cost !== null ? (float) $u->unit_cost : 0.0;
                $suggested = $baseSuggested !== null
                    ? (float) Numeric::roundHalfUp(bcmul($baseSuggested, Numeric::string($u->conversion_rate, '1'), 6), 4)
                    : $unitCost;

                return [
                    'unit_id' => (int) $u->unit_id,
                    'unit_name' => $u->unit_name,
                    'unit_code' => $u->unit_code,
                    'conversion_rate' => (float) $u->conversion_rate,
                    'is_base' => (bool) $u->is_base,
                    'unit_cost' => $unitCost,
                    'suggested_unit_price' => $suggested,
                ];
            })->values()->all();

            $item->setAttribute('available_units', $units);
            $item->setAttribute('catalog_supplier_ids', $productId ? ($catalogSuppliersByProduct->get($productId) ?? []) : []);
        }
    }

    public function getOptions(): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $supplierRows = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->limit(51)
            ->get(['id', 'name', 'code', 'payment_term_days']);

        $suppliersHasMore = $supplierRows->count() > 50;
        $suppliers = $supplierRows->take(50)->values();

        $hasSystemOutletCol = Schema::hasColumn('warehouses', 'is_system_outlet');
        $hasTypeCol = Schema::hasColumn('warehouses', 'type');
        $warehouseCols = ['id', 'name', 'code'];
        if ($hasTypeCol) {
            $warehouseCols[] = 'type';
        }
        if ($hasSystemOutletCol) {
            $warehouseCols[] = 'is_system_outlet';
        }

        $branchByWarehouse = Schema::hasTable('branch_warehouses')
            ? DB::table('branch_warehouses')
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->orderByDesc('is_primary')
                ->get(['warehouse_id', 'branch_id'])
                ->groupBy('warehouse_id')
                ->map(fn ($rows) => (int) $rows->first()->branch_id)
            : collect();

        $accessibleBranchIds = $this->accessibleBranchIds((int) $merchantId);
        $allowedWarehouseIds = null;
        if ($accessibleBranchIds !== null && Schema::hasTable('branch_warehouses')) {
            $allowedWarehouseIds = $accessibleBranchIds === []
                ? []
                : DB::table('branch_warehouses')
                    ->where('merchant_id', $merchantId)
                    ->where('is_active', true)
                    ->whereIn('branch_id', $accessibleBranchIds)
                    ->pluck('warehouse_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();
        }

        $warehousesQuery = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at');

        if ($allowedWarehouseIds !== null) {
            if ($allowedWarehouseIds === []) {
                $warehousesQuery->whereRaw('1 = 0');
            } else {
                $warehousesQuery->whereIn('id', $allowedWarehouseIds);
            }
        }

        $warehouses = $warehousesQuery
            ->orderBy('name')
            ->get($warehouseCols)
            ->map(function ($w) use ($hasTypeCol, $hasSystemOutletCol, $branchByWarehouse) {
                return [
                    'id' => (int) $w->id,
                    'name' => $w->name,
                    'code' => $w->code,
                    'type' => $hasTypeCol ? ($w->type ?? 'storage') : 'storage',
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

        $settings = $this->settings->get();

        return [
            'suppliers' => $suppliers,
            'suppliers_has_more' => $suppliersHasMore,
            'warehouses' => $warehouses,
            'has_physical_warehouses' => $warehouses->contains(fn (array $w) => ! $w['is_system_outlet']),
            'branches' => $branches,
            'settings' => [
                'default_tax_id' => $settings->defaultTaxId,
                'default_tax_rate' => $settings->defaultTaxRate,
                'tax_in_cost' => $settings->taxInCost,
                'prices_include_tax' => $settings->pricesIncludeTax,
                'require_po' => $settings->requirePo,
                'separate_approver' => $settings->separateApprover,
            ],
        ];
    }

    public function getReceivable(
        ?int $supplierId = null,
        ?string $search = null,
        ?int $warehouseId = null,
        ?int $branchId = null,
        int $limit = 50,
        ?int $orderId = null,
    ): Collection {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        $limit = max(1, min($limit, 100));
        $productCols = Schema::hasColumn('products', 'track_expiry') ? 'id,name,track_expiry' : 'id,name';

        $query = PurchaseOrder::query()
            ->whereIn('status', [PurchaseOrderStatus::Approved, PurchaseOrderStatus::PartiallyReceived])
            ->with([
                'supplier:id,name,code,payment_term_days',
                'warehouse:id,name,code',
                'branch:id,name',
                "items.productVariant.product:{$productCols}",
                'items.unit:id,name,code',
            ]);

        $this->applyBranchScope($query, $accessibleBranchIds, $merchantId);

        if ($orderId !== null) {
            $query->where('id', $orderId);
        }
        if ($supplierId !== null) {
            $query->where('supplier_id', $supplierId);
        }
        if ($warehouseId !== null) {
            $query->where('warehouse_id', $warehouseId);
        }
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $trimmedSearch = $search !== null ? trim($search) : '';
        if ($trimmedSearch !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $trimmedSearch);
            $like = '%'.mb_strtolower($escaped).'%';
            $driver = DB::connection()->getDriverName();

            $query->where(function ($q) use ($like, $escaped, $driver) {
                if ($driver === 'pgsql') {
                    $q->whereRaw("document_number ILIKE ? ESCAPE '\\'", ['%'.$escaped.'%']);
                } else {
                    $q->whereRaw("LOWER(document_number) LIKE ? ESCAPE '\\'", [$like]);
                }

                $q->orWhereHas('supplier', function ($sq) use ($like) {
                    $sq->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like])
                        ->orWhereRaw("LOWER(COALESCE(code, '')) LIKE ? ESCAPE '\\'", [$like]);
                });
            });
        }

        $orders = $query->orderByDesc('order_date')->orderByDesc('id')->limit($limit)->get();
        $this->attachAvailableUnitsForOrders($orders, $merchantId);

        return $orders;
    }

    /** @param Collection<int, PurchaseOrder> $orders */
    private function attachAvailableUnitsForOrders(Collection $orders, int $merchantId): void
    {
        $allItems = $orders->flatMap(fn (PurchaseOrder $o) => $o->items ?? collect());
        $variantIds = $allItems->pluck('product_variant_id')->filter()->unique()->values()->all();
        if ($variantIds === []) {
            return;
        }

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

        foreach ($allItems as $item) {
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

    public function create(array $data, array $lines): PurchaseOrder
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        if (! isset($data['branch_id']) || $data['branch_id'] === '' || $data['branch_id'] === null) {
            $derivedBranchId = $this->resolveBranchIdForWarehouse((int) $data['warehouse_id'], $merchantId, $accessibleBranchIds);
            if ($derivedBranchId !== null) {
                $data['branch_id'] = $derivedBranchId;
            }
        }

        $resolvedBranchId = isset($data['branch_id']) && $data['branch_id'] !== '' ? (int) $data['branch_id'] : null;
        $this->assertWarehouseBranchLink((int) $data['warehouse_id'], $resolvedBranchId);
        $this->assertLocationAccessible((int) $data['warehouse_id'], $resolvedBranchId, $accessibleBranchIds, $merchantId);

        return DB::transaction(function () use ($data, $lines) {
            $prepared = $this->preparer->prepare($data, $lines, forReceipt: false);

            $order = new PurchaseOrder;
            $order->fill(array_merge(
                Arr::only($data, self::HEADER_FIELDS),
                $prepared->header,
                ['document_number' => $this->numbers->generate('purchase_order')],
            ));
            $order->save();
            $order->items()->createMany($prepared->items);

            return $order->load('items');
        });
    }

    /** Hanya draft yang boleh diubah; item diganti seluruhnya (belum ada transaksi yang merujuknya). */
    public function update(PurchaseOrder $order, array $data, array $lines): PurchaseOrder
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($order, $data, $lines, $merchantId, $accessibleBranchIds) {
            $order = $this->lock($order);
            $this->assertOrderAccessible($order, $accessibleBranchIds, $merchantId);

            if (! $order->status->isEditable()) {
                throw new PurchaseRuleException('Hanya PO berstatus draft yang dapat diubah.');
            }

            // PO hasil konversi PR: gudang/cabang/item/qty terkunci agar pembukuan qty PR utuh,
            // tetapi supplier & syarat komersial (harga, diskon, pajak, tanggal, catatan) dapat diubah in-place selama Draft.
            if ($this->requestLinks->hasLinks($order)) {
                $existingBranchId = $order->branch_id !== null ? (int) $order->branch_id : null;
                $this->assertWarehouseBranchLink((int) $order->warehouse_id, $existingBranchId);
                $this->assertLocationAccessible((int) $order->warehouse_id, $existingBranchId, $accessibleBranchIds, $merchantId);

                return $this->updatePrLinkedCommercialTerms($order, $data, $lines);
            }

            if (! isset($data['branch_id']) || $data['branch_id'] === '' || $data['branch_id'] === null) {
                $derivedBranchId = $this->resolveBranchIdForWarehouse((int) $data['warehouse_id'], $merchantId, $accessibleBranchIds);
                if ($derivedBranchId !== null) {
                    $data['branch_id'] = $derivedBranchId;
                }
            }

            $resolvedBranchId = isset($data['branch_id']) && $data['branch_id'] !== '' ? (int) $data['branch_id'] : null;
            $this->assertWarehouseBranchLink((int) $data['warehouse_id'], $resolvedBranchId);
            $this->assertLocationAccessible((int) $data['warehouse_id'], $resolvedBranchId, $accessibleBranchIds, $merchantId);

            $prepared = $this->preparer->prepare($data, $lines, forReceipt: false);

            $order->fill(array_merge(Arr::only($data, self::HEADER_FIELDS), $prepared->header))->save();
            $order->items()->delete();
            $order->items()->createMany($prepared->items);

            return $order->load('items');
        });
    }

    public function delete(PurchaseOrder $order): void
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        DB::transaction(function () use ($order, $merchantId, $accessibleBranchIds) {
            $order = $this->lock($order);
            $this->assertOrderAccessible($order, $accessibleBranchIds, $merchantId);

            if (! $order->status->canBeDeleted()) {
                throw new PurchaseRuleException('Hanya PO berstatus draft yang dapat dihapus. PO lain dibatalkan atau ditutup.');
            }

            event(new PurchaseOrderDeleted($order));

            $order->delete(); // soft delete
        });
    }

    /**
     * Ajukan PO untuk persetujuan.
     * - Jika merchant memiliki aturan approval aktif yang cocok dengan nominal PO -> status menjadi PendingApproval.
     * - Jika tidak ada aturan yang cocok -> langsung Approved (1-klik backward compatible).
     */
    public function submit(PurchaseOrder $order): PurchaseOrder
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($order, $merchantId, $accessibleBranchIds) {
            $order = $this->lock($order);
            $this->assertOrderAccessible($order, $accessibleBranchIds, $merchantId);

            if (! $order->status->canSubmit()) {
                throw new PurchaseRuleException('Hanya PO berstatus draft atau perlu revisi yang dapat diajukan.');
            }
            if (! $order->items()->exists()) {
                throw new PurchaseRuleException('PO tanpa item tidak dapat diajukan.');
            }

            $effectiveBranchId = $order->branch_id !== null
                ? (int) $order->branch_id
                : $this->resolveBranchIdForWarehouse((int) $order->warehouse_id, $merchantId, $accessibleBranchIds);

            $init = $this->approvals->initiateApproval(
                PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                (int) $order->id,
                (string) $order->grand_total,
                $effectiveBranchId,
            );

            if ($init['has_rules']) {
                $order->forceFill([
                    'status' => PurchaseOrderStatus::PendingApproval,
                    'submitted_at' => now(),
                    'submitted_by' => auth('merchant')->id(),
                    'revision_notes' => null,
                ])->saveQuietly();

                return $order;
            }

            // Tanpa approval matrix: hanya user berwenang approve (atau owner) yang boleh langsung meloloskan PO.
            // Jika separate_approver aktif dan pengaju adalah pembuat/pengubah PO, masukkan ke antrean PendingApproval
            // agar approver lain dapat menyetujuinya (jangan lempar 422 saat submit).
            $user = auth('merchant')->user();
            $currentUserId = auth('merchant')->id();
            $hasRbacTables = Schema::hasTable('roles')
                && Schema::hasTable('permissions');
            $canDirectApprove = ! $hasRbacTables
                || ($user !== null && ($user->hasRole('owner') || $user->can('purchase.order.approve')));

            $makerIds = array_unique(array_filter([
                $order->created_by,
                $order->updated_by,
            ]));
            $blockedBySoD = $this->settings->get()->separateApprover
                && $currentUserId !== null
                && in_array((int) $currentUserId, array_map('intval', $makerIds), true);

            if (! $canDirectApprove || $blockedBySoD) {
                $order->forceFill([
                    'status' => PurchaseOrderStatus::PendingApproval,
                    'submitted_at' => now(),
                    'submitted_by' => $currentUserId,
                    'revision_notes' => null,
                ])->saveQuietly();

                return $order;
            }

            $this->assertSeparationOfDuties($order);

            $order->forceFill([
                'status' => PurchaseOrderStatus::Approved,
                'submitted_at' => now(),
                'submitted_by' => $currentUserId,
                'approved_at' => now(),
                'approved_by' => $currentUserId,
                'revision_notes' => null,
            ])->saveQuietly();

            return $order;
        });
    }

    public function approve(PurchaseOrder $order, ?string $notes = null): PurchaseOrder
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($order, $notes, $merchantId, $accessibleBranchIds) {
            $order = $this->lock($order);
            $this->assertOrderAccessible($order, $accessibleBranchIds, $merchantId);

            if ($order->status->canSubmit()) {
                $effectiveBranchId = $order->branch_id !== null
                    ? (int) $order->branch_id
                    : $this->resolveBranchIdForWarehouse((int) $order->warehouse_id, $merchantId, $accessibleBranchIds);

                if ($this->approvals->matchingRules(
                    PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                    (string) $order->grand_total,
                    $effectiveBranchId,
                )->isNotEmpty()) {
                    throw new PurchaseRuleException('PO harus diajukan (submit) terlebih dahulu sebelum diproses melalui alur persetujuan berjenjang.');
                }

                $this->assertSeparationOfDuties($order);

                return $this->submit($order);
            }

            if (! $order->status->canDecide()) {
                throw new PurchaseRuleException('Hanya PO berstatus draft, perlu revisi, atau menunggu persetujuan yang dapat disetujui.');
            }
            if (! $order->items()->exists()) {
                throw new PurchaseRuleException('PO tanpa item tidak dapat disetujui.');
            }

            $this->assertSeparationOfDuties($order);

            if ($this->approvals->hasActivePendingStep(
                PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                (int) $order->id,
            )) {
                $result = $this->approvals->approveCurrentStep(
                    PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                    (int) $order->id,
                    $notes,
                    enforceDistinctApprover: $this->settings->get()->separateApprover,
                );

                if (! $result['fully_approved']) {
                    return $order;
                }
            }

            $order->forceFill([
                'status' => PurchaseOrderStatus::Approved,
                'approved_at' => now(),
                'approved_by' => auth('merchant')->id(),
            ])->saveQuietly();

            return $order;
        });
    }

    public function reject(PurchaseOrder $order, string $reason): PurchaseOrder
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($order, $reason, $merchantId, $accessibleBranchIds) {
            $order = $this->lock($order);
            $this->assertOrderAccessible($order, $accessibleBranchIds, $merchantId);

            if (! $order->status->canDecide()) {
                throw new PurchaseRuleException('Hanya PO berstatus menunggu persetujuan yang dapat ditolak.');
            }

            $this->assertSeparationOfDuties($order);

            if ($this->approvals->hasActivePendingStep(
                PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                (int) $order->id,
            )) {
                $this->approvals->decideNegativeOnCurrentStep(
                    PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                    (int) $order->id,
                    PurchaseApprovalStep::STATUS_REJECTED,
                    $reason,
                );
            }

            $order->forceFill([
                'status' => PurchaseOrderStatus::Rejected,
                'rejected_at' => now(),
                'rejected_by' => auth('merchant')->id(),
                'reject_reason' => $reason,
            ])->saveQuietly();

            event(new PurchaseOrderCancelled($order, $reason));

            return $order;
        });
    }

    public function requestRevision(PurchaseOrder $order, string $reason): PurchaseOrder
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($order, $reason, $merchantId, $accessibleBranchIds) {
            $order = $this->lock($order);
            $this->assertOrderAccessible($order, $accessibleBranchIds, $merchantId);

            if (! $order->status->canDecide()) {
                throw new PurchaseRuleException('Hanya PO berstatus menunggu persetujuan yang dapat diminta revisi.');
            }

            $this->assertSeparationOfDuties($order);

            if ($this->approvals->hasActivePendingStep(
                PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                (int) $order->id,
            )) {
                $this->approvals->decideNegativeOnCurrentStep(
                    PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                    (int) $order->id,
                    PurchaseApprovalStep::STATUS_REVISION_REQUESTED,
                    $reason,
                );
            }

            $order->forceFill([
                'status' => PurchaseOrderStatus::RevisionRequested,
                'revision_notes' => $reason,
            ])->saveQuietly();

            return $order;
        });
    }

    public function cancel(PurchaseOrder $order, string $reason): PurchaseOrder
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($order, $reason, $merchantId, $accessibleBranchIds) {
            $order = $this->lock($order);
            $this->assertOrderAccessible($order, $accessibleBranchIds, $merchantId);

            if (! $order->status->canBeCancelled()) {
                throw new PurchaseRuleException('PO pada status ini tidak dapat dibatalkan.');
            }
            // Setelah ada barang diterima, PO harus DITUTUP (close), bukan dibatalkan.
            if ($order->items()->where('received_base_quantity', '>', 0)->exists()) {
                throw new PurchaseRuleException('PO sudah memiliki penerimaan barang. Gunakan Tutup PO, bukan Batalkan.');
            }
            // Draft penerimaan yang masih menunjuk PO ini akan gagal diposting; minta dihapus dulu.
            if ($order->goodsReceipts()->where('status', 'draft')->exists()) {
                throw new PurchaseRuleException('Masih ada draft penerimaan barang untuk PO ini. Hapus drafnya terlebih dahulu.');
            }

            $this->approvals->cancelActiveSteps(
                PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                (int) $order->id,
            );

            $order->forceFill([
                'status' => PurchaseOrderStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => auth('merchant')->id(),
                'cancel_reason' => $reason,
            ])->saveQuietly();

            event(new PurchaseOrderCancelled($order, $reason));

            return $order;
        });
    }

    /** Tutup manual PO yang sisa barangnya tidak akan dikirim supplier. */
    public function close(PurchaseOrder $order, ?string $reason = null): PurchaseOrder
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($order, $reason, $merchantId, $accessibleBranchIds) {
            $order = $this->lock($order);
            $this->assertOrderAccessible($order, $accessibleBranchIds, $merchantId);

            if (! $order->status->canBeClosed()) {
                throw new PurchaseRuleException('Hanya PO yang disetujui atau diterima sebagian yang dapat ditutup.');
            }

            if ($order->goodsReceipts()->where('status', 'draft')->exists()) {
                throw new PurchaseRuleException('Masih ada draft penerimaan barang untuk PO ini. Hapus atau posting drafnya terlebih dahulu.');
            }

            $attributes = ['status' => PurchaseOrderStatus::Closed];
            if (Schema::hasColumn('purchase_orders', 'closed_at')) {
                $attributes['closed_at'] = now();
            }
            if (Schema::hasColumn('purchase_orders', 'closed_by')) {
                $attributes['closed_by'] = auth('merchant')->id();
            }
            if (Schema::hasColumn('purchase_orders', 'close_reason')) {
                $trimmedReason = $reason !== null ? trim($reason) : null;
                $attributes['close_reason'] = $trimmedReason !== '' ? $trimmedReason : null;
            }

            $order->forceFill($attributes)->saveQuietly();

            // Lepaskan sisa kuantitas PR yang belum diterima (berlaku baik untuk 0 diterima maupun diterima sebagian).
            event(new PurchaseOrderClosed($order, $attributes['close_reason'] ?? 'PO ditutup sebelum terpenuhi seluruhnya.'));

            return $order;
        });
    }

    /**
     * Catat penerimaan: tambahkan qty (satuan dasar) yang diterima per item PO.
     * Dipanggil GoodsReceiptService::post() DI DALAM transaksinya.
     *
     * @param  array<int,string>  $baseQtyByItemId  id item PO => qty satuan dasar
     */
    public function applyReceipt(PurchaseOrder $order, array $baseQtyByItemId): void
    {
        $this->adjustReceived($order, $baseQtyByItemId, add: true);
    }

    /**
     * Batalkan pencatatan penerimaan (saat goods receipt di-void).
     *
     * @param  array<int,string>  $baseQtyByItemId
     */
    public function revertReceipt(PurchaseOrder $order, array $baseQtyByItemId): void
    {
        $this->adjustReceived($order, $baseQtyByItemId, add: false);
    }

    private function adjustReceived(PurchaseOrder $order, array $baseQtyByItemId, bool $add): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('PurchaseOrderService::adjustReceived() harus dipanggil di dalam DB::transaction().');
        }

        $order = $this->lock($order);

        // Menerima barang hanya untuk PO yang masih terbuka. Membatalkan penerimaan (void)
        // tetap boleh pada PO yang sudah ditutup, agar data tidak terkunci.
        if ($add && ! $order->status->canReceive()) {
            throw new PurchaseRuleException('PO pada status ini tidak dapat menerima barang.');
        }

        // Item dikunci berurutan (id ASC) agar bebas deadlock dan dua penerimaan bersamaan tidak lolos.
        $items = $order->items()->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach ($baseQtyByItemId as $itemId => $qty) {
            $item = $items->get((int) $itemId)
                ?? throw new PurchaseRuleException("Item PO #{$itemId} tidak ditemukan.");

            $new = $add
                ? bcadd((string) $item->received_base_quantity, $qty, 4)
                : bcsub((string) $item->received_base_quantity, $qty, 4);

            if (bccomp($new, '0', 4) < 0) {
                throw new PurchaseRuleException("Qty diterima item PO #{$itemId} tidak boleh negatif.");
            }
            if (bccomp($new, (string) $item->base_quantity, 4) > 0) {
                throw new PurchaseRuleException("Penerimaan melebihi jumlah yang dipesan pada item PO #{$itemId}.");
            }

            $item->forceFill(['received_base_quantity' => $new])->save();
        }

        $this->syncStatus($order, $items);

        if (! $add && $order->status === PurchaseOrderStatus::Closed) {
            event(new PurchaseOrderClosed($order, 'Penerimaan barang di-void pada PO yang sudah ditutup.'));
        }
    }

    /**
     * Status PO TURUNAN dari data penerimaan (bukan diisi manual):
     *   semua item terpenuhi -> Received; ada yang diterima -> PartiallyReceived; belum ada -> Approved.
     * Hanya berlaku untuk PO terbuka; Closed/Cancelled/Draft tidak diubah.
     *
     * @param  Collection<int,PurchaseOrderItem>  $items
     */
    private function syncStatus(PurchaseOrder $order, Collection $items): void
    {
        if (! in_array($order->status, [
            PurchaseOrderStatus::Approved,
            PurchaseOrderStatus::PartiallyReceived,
            PurchaseOrderStatus::Received,
        ], true)) {
            return;
        }

        $anyReceived = $items->contains(fn ($i) => bccomp((string) $i->received_base_quantity, '0', 4) > 0);
        $allReceived = $items->every(fn ($i) => bccomp((string) $i->received_base_quantity, (string) $i->base_quantity, 4) >= 0);

        $status = match (true) {
            $allReceived => PurchaseOrderStatus::Received,
            $anyReceived => PurchaseOrderStatus::PartiallyReceived,
            default => PurchaseOrderStatus::Approved,
        };

        if ($status !== $order->status) {
            $order->forceFill(['status' => $status])->saveQuietly();
        }
    }

    /**
     * Kunci baris PO dan baca ULANG dari database: status di model yang dikirim pemanggil
     * bisa sudah basi. MerchantScope membuat PO merchant lain tidak ditemukan.
     */
    private function updatePrLinkedCommercialTerms(PurchaseOrder $order, array $data, array $lines): PurchaseOrder
    {
        $incomingBranchId = isset($data['branch_id']) && $data['branch_id'] !== '' ? (int) $data['branch_id'] : null;
        if (
            (int) $data['warehouse_id'] !== (int) $order->warehouse_id
            || $incomingBranchId !== ($order->branch_id !== null ? (int) $order->branch_id : null)
        ) {
            throw new PurchaseRuleException('Gudang dan cabang pada PO dari Purchase Request tidak dapat diubah. Hapus draft lalu konversi ulang dari PR.');
        }

        // Validasi supplier baru bila diubah pada Draft PO hasil konversi PR
        $incomingSupplierId = (int) $data['supplier_id'];
        if ($incomingSupplierId !== (int) $order->supplier_id) {
            $supplierValid = DB::table('suppliers')
                ->where('merchant_id', $this->requireMerchant())
                ->where('id', $incomingSupplierId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->exists();
            if (! $supplierValid) {
                throw ValidationException::withMessages([
                    'supplier_id' => 'Supplier tidak aktif atau tidak ditemukan.',
                ]);
            }
        }

        $existingItems = $order->items()->orderBy('id')->lockForUpdate()->get();
        if (count($lines) !== $existingItems->count()) {
            throw new PurchaseRuleException('Jumlah baris item pada PO dari Purchase Request tidak dapat ditambah atau dihapus. Hapus draft lalu konversi ulang dari PR.');
        }

        $existingById = $existingItems->keyBy('id');
        $matchedExisting = [];
        $normalizedLines = [];

        foreach (array_values($lines) as $idx => $line) {
            $existing = isset($line['id']) && (int) $line['id'] > 0
                ? $existingById->get((int) $line['id'])
                : $existingItems->get($idx);

            if (! $existing || isset($matchedExisting[$existing->id])) {
                throw new PurchaseRuleException('Struktur item pada PO dari Purchase Request tidak valid atau duplikat.');
            }
            $matchedExisting[$existing->id] = true;

            if (
                (int) $line['product_variant_id'] !== (int) $existing->product_variant_id
                || (int) $line['unit_id'] !== (int) $existing->unit_id
                || bccomp((string) $line['unit_quantity'], (string) $existing->unit_quantity, 4) !== 0
            ) {
                throw new PurchaseRuleException('Produk, satuan, dan jumlah item pada PO dari Purchase Request tidak dapat diubah. Hanya harga beli, diskon, pajak, tanggal, dan catatan yang dapat disesuaikan.');
            }

            $normalizedLines[] = array_merge($line, [
                'product_variant_id' => (int) $existing->product_variant_id,
                'unit_id' => (int) $existing->unit_id,
                'unit_quantity' => (string) $existing->unit_quantity,
            ]);
        }

        $prepared = $this->preparer->prepare($data, $normalizedLines, forReceipt: false);

        $order->fill(array_merge(
            Arr::only($data, ['supplier_id', 'order_date', 'expected_date', 'notes']),
            $prepared->header,
        ))->save();

        foreach (array_values($lines) as $idx => $line) {
            $existing = isset($line['id']) && (int) $line['id'] > 0
                ? $existingById->get((int) $line['id'])
                : $existingItems->get($idx);
            $calc = $prepared->items[$idx];

            $existing->forceFill([
                'unit_price' => $calc['unit_price'],
                'discount_type' => $calc['discount_type'],
                'discount_value' => $calc['discount_value'],
                'discount_amount' => $calc['discount_amount'],
                'allocated_discount_amount' => $calc['allocated_discount_amount'],
                'subtotal' => $calc['subtotal'],
                'tax_rate' => $calc['tax_rate'],
                'tax_amount' => $calc['tax_amount'],
                'line_total' => $calc['line_total'],
                'notes' => $calc['notes'] ?? null,
            ])->save();
        }

        return $order->load('items');
    }

    private function lock(PurchaseOrder $order): PurchaseOrder
    {
        $this->requireMerchant();

        return PurchaseOrder::query()->lockForUpdate()->findOrFail($order->getKey());
    }

    private function requireMerchant(): int
    {
        $id = MerchantContext::id();
        abort_unless($id !== null, 403, 'Merchant context is required.');

        return $id;
    }

    private function assertSeparationOfDuties(PurchaseOrder $order): void
    {
        $separateApprover = $this->settings->get()->separateApprover;
        $approverId = auth('merchant')->id();
        foreach (array_unique(array_filter([$order->created_by, $order->submitted_by, $order->updated_by])) as $makerId) {
            SeparationOfDuties::assertApprover($separateApprover, $makerId, $approverId, 'Purchase Order');
        }
    }

    private function assertWarehouseBranchLink(int $warehouseId, mixed $branchId): void
    {
        if ($branchId === null || $branchId === '') {
            return;
        }
        $merchantId = $this->requireMerchant();
        if (! Schema::hasTable('branch_warehouses')) {
            return;
        }

        $hasAnyLinks = DB::table('branch_warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->exists();
        if (! $hasAnyLinks) {
            return;
        }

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
            throw ValidationException::withMessages([
                'branch_id' => 'Cabang tidak aktif atau tidak terhubung dengan gudang yang dipilih.',
            ]);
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

        if (! Schema::hasTable('user_branches')) {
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

    private function isOwnerUser(mixed $user): bool
    {
        if (! $user) {
            return false;
        }

        if ((bool) ($user->is_owner ?? false)) {
            return true;
        }

        if (Schema::hasTable('roles') && Schema::hasTable('model_has_roles') && method_exists($user, 'hasRole')) {
            return (bool) $user->hasRole('owner');
        }

        return false;
    }

    /** @param  array<int, int>|null  $accessibleBranchIds */
    private function applyBranchScope($query, ?array $accessibleBranchIds, int $merchantId, string $alias = 'purchase_orders'): void
    {
        if ($accessibleBranchIds === null) {
            return;
        }

        if ($accessibleBranchIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function ($scope) use ($accessibleBranchIds, $merchantId, $alias) {
            $scope->whereIn("{$alias}.branch_id", $accessibleBranchIds)
                ->orWhere(function ($whScope) use ($accessibleBranchIds, $merchantId, $alias) {
                    $whScope->whereNull("{$alias}.branch_id")
                        ->whereExists(function ($bw) use ($accessibleBranchIds, $merchantId, $alias) {
                            $bw->selectRaw('1')
                                ->from('branch_warehouses as bw')
                                ->whereColumn('bw.warehouse_id', "{$alias}.warehouse_id")
                                ->where('bw.merchant_id', $merchantId)
                                ->where('bw.is_active', true)
                                ->whereIn('bw.branch_id', $accessibleBranchIds);
                        });
                });
        });
    }

    /** @param  array<int, int>|null  $accessibleBranchIds */
    private function assertOrderAccessible(PurchaseOrder $order, ?array $accessibleBranchIds, int $merchantId): void
    {
        if ($accessibleBranchIds === null) {
            return;
        }

        if ($accessibleBranchIds === []) {
            abort(403, 'Anda tidak memiliki akses ke cabang pada Purchase Order ini.');
        }

        if ($order->branch_id !== null) {
            abort_unless(
                in_array((int) $order->branch_id, $accessibleBranchIds, true),
                403,
                'Anda tidak memiliki akses ke Purchase Order cabang lain.',
            );

            return;
        }

        if (! Schema::hasTable('branch_warehouses')) {
            abort(403, 'Anda tidak memiliki akses ke Purchase Order gudang lain.');
        }

        $allowedViaWarehouse = DB::table('branch_warehouses')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', (int) $order->warehouse_id)
            ->where('is_active', true)
            ->whereIn('branch_id', $accessibleBranchIds)
            ->exists();

        abort_unless($allowedViaWarehouse, 403, 'Anda tidak memiliki akses ke Purchase Order gudang lain.');
    }

    /** @param  array<int, int>|null  $accessibleBranchIds */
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

        if (! Schema::hasTable('branch_warehouses')) {
            return;
        }

        $allowedWarehouse = DB::table('branch_warehouses')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->where('is_active', true)
            ->whereIn('branch_id', $accessibleBranchIds)
            ->exists();

        abort_unless($allowedWarehouse, 403, 'Anda tidak memiliki akses ke gudang ini.');
    }

    /** @param  array<int, int>|null  $accessibleBranchIds */
    private function resolveBranchIdForWarehouse(int $warehouseId, int $merchantId, ?array $accessibleBranchIds = null): ?int
    {
        if (Schema::hasTable('branch_warehouses')) {
            $hasIsPrimary = Schema::hasColumn('branch_warehouses', 'is_primary');
            $cols = ['bw.branch_id'];
            if ($hasIsPrimary) {
                $cols[] = 'bw.is_primary';
            }

            $query = DB::table('branch_warehouses as bw')
                ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                ->where('bw.merchant_id', $merchantId)
                ->where('b.merchant_id', $merchantId)
                ->where('bw.warehouse_id', $warehouseId)
                ->where('bw.is_active', true)
                ->where('b.is_active', true)
                ->whereNull('b.deleted_at');

            if ($hasIsPrimary) {
                $query->orderByDesc('bw.is_primary');
            }
            $rows = $query->orderBy('bw.branch_id')->get($cols);

            if ($rows->count() === 1) {
                return (int) $rows[0]->branch_id;
            }

            if ($rows->count() > 1) {
                if ($accessibleBranchIds !== null) {
                    $filtered = $rows->filter(fn ($r) => in_array((int) $r->branch_id, $accessibleBranchIds, true))->values();
                    if ($filtered->count() === 1) {
                        return (int) $filtered[0]->branch_id;
                    }
                }

                if ($hasIsPrimary) {
                    $primaries = $rows->filter(fn ($r) => (bool) $r->is_primary)->values();
                    if ($primaries->count() === 1) {
                        return (int) $primaries[0]->branch_id;
                    }
                }
            }
        }

        if (Schema::hasColumn('warehouses', 'branch_id')) {
            $branchId = DB::table('warehouses')
                ->where('merchant_id', $merchantId)
                ->where('id', $warehouseId)
                ->value('branch_id');

            return $branchId !== null ? (int) $branchId : null;
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function extractListFilters(Request $request): array
    {
        $filterBag = $request->query('filter');
        $filterArray = is_array($filterBag) ? $filterBag : [];

        $pick = static fn (string $key): mixed => $filterArray[$key] ?? $request->query($key);
        $pickInt = static function (mixed $value): ?int {
            if ($value === null || $value === '' || ! is_numeric($value)) {
                return null;
            }
            $int = (int) $value;

            return $int > 0 ? $int : null;
        };

        $sortBy = $request->query('sort_by');
        $sortDir = $request->query('sort_dir');
        $sortParam = $request->query('sort');
        if (is_string($sortParam) && trim($sortParam) !== '' && ! is_string($sortBy)) {
            $trimmed = trim($sortParam);
            if (str_starts_with($trimmed, '-')) {
                $sortBy = substr($trimmed, 1);
                $sortDir = 'desc';
            } else {
                $sortBy = $trimmed;
                $sortDir = 'asc';
            }
        }

        return [
            'status' => $pick('status'),
            'supplier_id' => $pickInt($pick('supplier_id')),
            'warehouse_id' => $pickInt($pick('warehouse_id')),
            'branch_id' => $pickInt($pick('branch_id')),
            'date_from' => $pick('date_from'),
            'date_to' => $pick('date_to'),
            'pending_my_approval' => filter_var($pick('pending_my_approval'), FILTER_VALIDATE_BOOLEAN),
            'overdue' => filter_var($pick('overdue'), FILTER_VALIDATE_BOOLEAN),
            'search' => $pick('search'),
            'sort_by' => $sortBy,
            'sort_dir' => $sortDir,
        ];
    }

    private function applyListFilters($query, array $filters, int $merchantId, ?array $accessibleBranchIds): void
    {
        $this->applyBranchScope($query, $accessibleBranchIds, $merchantId);

        if (! empty($filters['status']) && is_string($filters['status'])) {
            $query->where('purchase_orders.status', trim($filters['status']));
        }
        if (! empty($filters['supplier_id'])) {
            $query->where('purchase_orders.supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['warehouse_id'])) {
            $query->where('purchase_orders.warehouse_id', (int) $filters['warehouse_id']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('purchase_orders.branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['date_from']) && is_string($filters['date_from'])) {
            $query->whereDate('purchase_orders.order_date', '>=', trim($filters['date_from']));
        }
        if (! empty($filters['date_to']) && is_string($filters['date_to'])) {
            $query->whereDate('purchase_orders.order_date', '<=', trim($filters['date_to']));
        }
        if (! empty($filters['overdue'])) {
            $query->whereIn('purchase_orders.status', [
                PurchaseOrderStatus::Approved->value,
                PurchaseOrderStatus::PartiallyReceived->value,
            ])->whereNotNull('purchase_orders.expected_date')
                ->where('purchase_orders.expected_date', '<', today()->toDateString());
        }
        if (! empty($filters['pending_my_approval'])) {
            $this->applyPendingMyApprovalFilter($query, $merchantId);
        }
        if (! empty($filters['search']) && is_string($filters['search'])) {
            $trimmed = trim($filters['search']);
            if ($trimmed !== '') {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($trimmed));
                $term = '%'.$escaped.'%';
                $query->where(function ($q) use ($term, $merchantId) {
                    $q->whereRaw("LOWER(purchase_orders.document_number) LIKE ? ESCAPE '\\'", [$term])
                        ->orWhereRaw("LOWER(COALESCE(purchase_orders.notes, '')) LIKE ? ESCAPE '\\'", [$term])
                        ->orWhereExists(function ($sq) use ($term, $merchantId) {
                            $sq->selectRaw('1')
                                ->from('suppliers as s')
                                ->whereColumn('s.id', 'purchase_orders.supplier_id')
                                ->where('s.merchant_id', $merchantId)
                                ->whereRaw("(LOWER(s.name) LIKE ? ESCAPE '\\' OR LOWER(COALESCE(s.code, '')) LIKE ? ESCAPE '\\')", [$term, $term]);
                        });
                });
            }
        }
    }

    private function applyListSorting($query, array $filters): void
    {
        $allowedSorts = ['document_number', 'order_date', 'expected_date', 'grand_total', 'created_at'];
        $rawSortBy = is_string($filters['sort_by'] ?? null) ? trim($filters['sort_by']) : null;

        if ($rawSortBy !== null && $rawSortBy !== '' && ! in_array($rawSortBy, $allowedSorts, true)) {
            throw InvalidSortQuery::sortsNotAllowed(collect([$rawSortBy]), collect($allowedSorts));
        }

        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        if ($rawSortBy !== null && $rawSortBy !== '') {
            $query->orderBy("purchase_orders.{$rawSortBy}", $sortDir)->orderByDesc('purchase_orders.id');
        } else {
            $query->orderByDesc('purchase_orders.order_date')->orderByDesc('purchase_orders.id');
        }
    }

    private function applyPendingMyApprovalFilter($query, int $merchantId): void
    {
        $query->where('purchase_orders.status', PurchaseOrderStatus::PendingApproval->value);

        $user = auth()->guard('merchant')->user() ?? auth()->user();
        $currentUserId = $user?->id ? (int) $user->id : null;
        $separateApprover = $this->settings->get()->separateApprover;

        if ($separateApprover && $currentUserId !== null) {
            $query->where(function ($q) use ($currentUserId) {
                $q->where(fn ($c) => $c->whereNull('purchase_orders.created_by')->orWhere('purchase_orders.created_by', '!=', $currentUserId))
                    ->where(fn ($s) => $s->whereNull('purchase_orders.submitted_by')->orWhere('purchase_orders.submitted_by', '!=', $currentUserId))
                    ->where(fn ($u) => $u->whereNull('purchase_orders.updated_by')->orWhere('purchase_orders.updated_by', '!=', $currentUserId));
            });
        }

        if ($currentUserId === null || ! Schema::hasTable('purchase_approval_steps')) {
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
                    ->whereColumn('pas_done.approvable_id', 'purchase_orders.id')
                    ->where('pas_done.merchant_id', $merchantId)
                    ->where('pas_done.approvable_type', PurchaseApprovalRule::DOC_PURCHASE_ORDER)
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
                        ->whereColumn('pas.approvable_id', 'purchase_orders.id')
                        ->where('pas.merchant_id', $merchantId)
                        ->where('pas.approvable_type', PurchaseApprovalRule::DOC_PURCHASE_ORDER)
                        ->where('pas.status', PurchaseApprovalStep::STATUS_PENDING);
                })->orWhereExists(function ($eligible) use ($merchantId, $currentUserId, $userRoleIds) {
                    $eligible->selectRaw('1')
                        ->from('purchase_approval_steps as pas')
                        ->whereColumn('pas.approvable_id', 'purchase_orders.id')
                        ->where('pas.merchant_id', $merchantId)
                        ->where('pas.approvable_type', PurchaseApprovalRule::DOC_PURCHASE_ORDER)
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

        $poIds = $rows->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $progressByPo = DB::table('purchase_order_items')
            ->where('merchant_id', $merchantId)
            ->whereIn('purchase_order_id', $poIds)
            ->groupBy('purchase_order_id')
            ->selectRaw('purchase_order_id, COALESCE(SUM(base_quantity), 0) as total_base, COALESCE(SUM(received_base_quantity), 0) as received_base')
            ->get()
            ->keyBy('purchase_order_id');

        $pendingIds = $rows
            ->filter(fn (PurchaseOrder $po) => $po->status === PurchaseOrderStatus::PendingApproval)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $hasStepsTable = $pendingIds !== [] && Schema::hasTable('purchase_approval_steps');
        $pendingSteps = $hasStepsTable
            ? $this->approvals->getPendingStepsForDocuments(PurchaseApprovalRule::DOC_PURCHASE_ORDER, $pendingIds)
            : collect();

        $user = auth()->guard('merchant')->user() ?? auth()->user();
        $currentUserId = $user?->id ? (int) $user->id : null;
        $isOwner = $this->isOwnerUser($user);
        $userRoleIds = $isOwner ? [] : $this->userRoleIds($user);
        $separateApprover = $this->settings->get()->separateApprover;

        $alreadyApprovedKeys = collect();
        if ($hasStepsTable && $separateApprover && $currentUserId !== null) {
            $alreadyApprovedKeys = PurchaseApprovalStep::query()
                ->where('approvable_type', PurchaseApprovalRule::DOC_PURCHASE_ORDER)
                ->whereIn('approvable_id', $pendingIds)
                ->where('status', PurchaseApprovalStep::STATUS_APPROVED)
                ->where('acted_by', $currentUserId)
                ->get(['approvable_id', 'cycle'])
                ->mapWithKeys(fn ($s) => ["{$s->approvable_id}:{$s->cycle}" => true]);
        }

        $today = today();

        foreach ($rows as $row) {
            $agg = $progressByPo->get($row->id);
            $receivedPercentage = 0;
            if ($agg) {
                $totalBase = Numeric::string($agg->total_base, '0');
                $receivedBase = Numeric::string($agg->received_base, '0');
                if (bccomp($totalBase, '0', 4) > 0) {
                    $pct = Numeric::roundHalfUp(bcdiv(bcmul($receivedBase, '100', 4), $totalBase, 2), 0);
                    $receivedPercentage = min(100, max(0, (int) $pct));
                }
            }
            $row->setAttribute('received_percentage', $receivedPercentage);

            $isOverdue = $row->expected_date !== null
                && $row->expected_date->lt($today)
                && in_array($row->status, [PurchaseOrderStatus::Approved, PurchaseOrderStatus::PartiallyReceived], true);
            $row->setAttribute('is_overdue', $isOverdue);

            if ($row->status !== PurchaseOrderStatus::PendingApproval) {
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

    /** @return list<int> */
    private function userRoleIds(mixed $user): array
    {
        if (! $user || ! Schema::hasTable('roles') || ! Schema::hasTable('model_has_roles') || ! method_exists($user, 'roles')) {
            return [];
        }

        return $user->roles()
            ->pluck('roles.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
