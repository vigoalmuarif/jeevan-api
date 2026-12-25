<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Support\DataTableConfig;
use Modules\Core\Support\ServerSideTable;
use Modules\Inventory\Enums\MutationType;
use Modules\Inventory\Services\StockBatchService;
use Modules\Inventory\Services\StockService;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\GoodsReceiptItem;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Support\Numeric;
use Spatie\QueryBuilder\AllowedFilter;

/**
 * Siklus hidup Goods Receipt (penerimaan barang): create/update/delete draft, post, void.
 * Inilah SATU-SATUNYA tempat pembelian menggerakkan stok.
 *
 * Format input (sudah tervalidasi Form Request):
 *   $data  : branch_id?, purchase_order_id?, supplier_id, warehouse_id, receipt_date,
 *            delivery_note_number?, notes?, is_tax_inclusive?, discount_type?, discount_value?
 *   $lines : list of [product_variant_id, unit_id, unit_quantity, unit_price,
 *            discount_type?, discount_value?, tax_rate?, notes?, purchase_order_item_id?]
 *
 * Aturan:
 *  - Penerimaan dari PO: setiap baris wajib merujuk item PO dengan varian yang sama dan
 *    tidak boleh melebihi SISA PO. Barang di luar PO dicatat pada penerimaan tanpa PO.
 *  - Draft hanya diperiksa terhadap sisa PO untuk umpan balik cepat; pemeriksaan YANG
 *    MENENTUKAN dilakukan saat post, di bawah kunci baris PO.
 */
class GoodsReceiptService
{
    private const HEADER_FIELDS = [
        'branch_id',
        'purchase_order_id',
        'supplier_id',
        'warehouse_id',
        'receipt_date',
        'delivery_note_number',
        'notes',
    ];

    public function __construct(
        private readonly PurchaseDocumentPreparer $preparer,
        private readonly PurchaseOrderService $orders,
        private readonly StockService $stock,
        private readonly PurchaseDocumentNumberService $numbers,
        private readonly PurchaseSettingsResolver $settings,
        private readonly SupplierCatalogService $supplierCatalog,
    ) {}

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $invoicedFilter = AllowedFilter::callback('invoiced', function ($query, mixed $value) {
            if ($value === null || $value === '') {
                return;
            }
            $isInvoiced = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isInvoiced === true) {
                $query->whereNotNull('purchase_invoice_id');
            } elseif ($isInvoiced === false) {
                $query->whereNull('purchase_invoice_id');
            }
        });

        $config = new DataTableConfig(
            allowedFilters: [
                AllowedFilter::exact('status'),
                AllowedFilter::exact('supplier_id'),
                AllowedFilter::exact('warehouse_id'),
                AllowedFilter::exact('branch_id'),
                $invoicedFilter,
                AllowedFilter::callback('receipt_date_from', fn ($q, mixed $v) => $q->whereDate('receipt_date', '>=', $v)),
                AllowedFilter::callback('receipt_date_to', fn ($q, mixed $v) => $q->whereDate('receipt_date', '<=', $v)),
            ],
            allowedSorts: ['document_number', 'receipt_date', 'grand_total', 'created_at'],
            searchableColumns: ['document_number', 'delivery_note_number'],
            defaultSort: '-receipt_date',
        );

        $query = GoodsReceipt::query()
            ->with([
                'supplier:id,name',
                'warehouse:id,name',
                'purchaseOrder:id,document_number',
                'invoice:id,document_number',
            ])
            ->withCount('items');

        $this->applyBranchScope($query, $accessibleBranchIds, $merchantId);

        return ServerSideTable::paginate($query, $config, $request);
    }

    public function getSummary(Request $request): array
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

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

        $query = GoodsReceipt::query();
        $this->applyBranchScope($query, $accessibleBranchIds, $merchantId);

        $status = $pick('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('goods_receipts.status', trim($status));
        }
        if ($supplierId = $pickInt($pick('supplier_id'))) {
            $query->where('goods_receipts.supplier_id', $supplierId);
        }
        if ($warehouseId = $pickInt($pick('warehouse_id'))) {
            $query->where('goods_receipts.warehouse_id', $warehouseId);
        }
        if ($branchId = $pickInt($pick('branch_id'))) {
            $query->where('goods_receipts.branch_id', $branchId);
        }

        $invoicedRaw = $pick('invoiced');
        if ($invoicedRaw !== null && $invoicedRaw !== '') {
            $isInvoiced = filter_var($invoicedRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isInvoiced === true) {
                $query->whereNotNull('goods_receipts.purchase_invoice_id');
            } elseif ($isInvoiced === false) {
                $query->whereNull('goods_receipts.purchase_invoice_id');
            }
        }

        $dateFrom = $pick('receipt_date_from');
        if (is_string($dateFrom) && trim($dateFrom) !== '') {
            $query->whereDate('goods_receipts.receipt_date', '>=', trim($dateFrom));
        }
        $dateTo = $pick('receipt_date_to');
        if (is_string($dateTo) && trim($dateTo) !== '') {
            $query->whereDate('goods_receipts.receipt_date', '<=', trim($dateTo));
        }

        $search = $pick('search');
        if (is_string($search) && trim($search) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($search)));
            $like = '%'.$escaped.'%';
            $query->where(function ($nested) use ($like): void {
                $nested->whereRaw('LOWER(goods_receipts.document_number) LIKE ?', [$like])
                    ->orWhereRaw("LOWER(COALESCE(goods_receipts.delivery_note_number, '')) LIKE ?", [$like]);
            });
        }

        $totals = $query
            ->reorder()
            ->select([])
            ->selectRaw("
                COUNT(*) as total_count,
                COALESCE(SUM(CASE WHEN goods_receipts.status = 'draft' THEN 1 ELSE 0 END), 0) as draft_count,
                COALESCE(SUM(CASE WHEN goods_receipts.status = 'posted' THEN 1 ELSE 0 END), 0) as posted_count,
                COALESCE(SUM(CASE WHEN goods_receipts.status = 'voided' THEN 1 ELSE 0 END), 0) as voided_count,
                COALESCE(SUM(CASE WHEN goods_receipts.status = 'posted' AND goods_receipts.purchase_invoice_id IS NULL THEN 1 ELSE 0 END), 0) as unbilled_count,
                COALESCE(SUM(CASE WHEN goods_receipts.status = 'posted' AND goods_receipts.purchase_invoice_id IS NOT NULL THEN 1 ELSE 0 END), 0) as invoiced_count,
                COALESCE(SUM(CASE WHEN goods_receipts.status = 'posted' THEN goods_receipts.grand_total ELSE 0 END), 0) as posted_amount,
                COALESCE(SUM(CASE WHEN goods_receipts.status = 'posted' AND goods_receipts.purchase_invoice_id IS NULL THEN goods_receipts.grand_total ELSE 0 END), 0) as unbilled_amount
            ")
            ->first();

        return [
            'total_count' => (int) ($totals->total_count ?? 0),
            'draft_count' => (int) ($totals->draft_count ?? 0),
            'posted_count' => (int) ($totals->posted_count ?? 0),
            'voided_count' => (int) ($totals->voided_count ?? 0),
            'unbilled_count' => (int) ($totals->unbilled_count ?? 0),
            'invoiced_count' => (int) ($totals->invoiced_count ?? 0),
            'posted_amount' => Numeric::roundHalfUp($totals->posted_amount ?? '0', 2),
            'unbilled_amount' => Numeric::roundHalfUp($totals->unbilled_amount ?? '0', 2),
        ];
    }

    /** Pilihan aktif untuk form penerimaan, dibatasi ke merchant dan cabang/gudang user saat ini. */
    public function getOptions(): array
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $suppliersRaw = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->limit(51)
            ->get(['id', 'name', 'code']);

        $suppliersHasMore = $suppliersRaw->count() > 50;
        $suppliers = $suppliersRaw->take(50)->values();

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

        $settings = $this->settings->get();

        $receivableOrdersQuery = DB::table('purchase_orders')
            ->where('merchant_id', $merchantId)
            ->whereIn('status', ['approved', 'partially_received'])
            ->whereNull('deleted_at');

        $this->applyBranchScope($receivableOrdersQuery, $accessibleBranchIds, $merchantId, 'purchase_orders');

        $hasReceivableOrders = $receivableOrdersQuery->exists();

        return [
            'suppliers' => $suppliers,
            'suppliers_has_more' => $suppliersHasMore,
            'warehouses' => $warehouses,
            'has_physical_warehouses' => $warehouses->contains(fn (array $w) => ! $w['is_system_outlet']),
            'has_receivable_orders' => $hasReceivableOrders,
            'orders' => [],
            'settings' => [
                'require_po' => $settings->requirePo,
                'default_tax_id' => $settings->defaultTaxId,
                'default_tax_rate' => $settings->defaultTaxRate,
                'prices_include_tax' => $settings->pricesIncludeTax,
                'tax_in_cost' => $settings->taxInCost,
            ],
        ];
    }

    /** Search active, stock-tracked product variants and their active units for the GR form. */
    public function searchProductUnits(string $search, ?int $supplierId = null): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $variantsQuery = DB::table('products as p')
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
            ->whereExists(function ($query) use ($merchantId) {
                $query->selectRaw('1')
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
                    ->where(function ($query) use ($merchantId) {
                        $query->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
                    });
            });

        if ($supplierId !== null) {
            $variantsQuery->where(function ($query) use ($merchantId, $supplierId) {
                $query->whereNotExists(function ($supplierQuery) use ($merchantId) {
                    $supplierQuery->selectRaw('1')
                        ->from('product_supplier as ps')
                        ->whereColumn('ps.product_id', 'p.id')
                        ->where('ps.merchant_id', $merchantId);
                })->orWhereExists(function ($supplierQuery) use ($merchantId, $supplierId) {
                    $supplierQuery->selectRaw('1')
                        ->from('product_supplier as ps')
                        ->whereColumn('ps.product_id', 'p.id')
                        ->where('ps.merchant_id', $merchantId)
                        ->where('ps.supplier_id', $supplierId);
                });
            });
        }

        $search = trim($search);
        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $like = '%'.$escaped.'%';
            $variantsQuery->where(function ($query) use ($like, $merchantId) {
                $query->whereRaw('LOWER(p.name) LIKE ?', [$like])
                    ->orWhereRaw("LOWER(COALESCE(pv.name, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(pv.sku, '')) LIKE ?", [$like])
                    ->orWhereExists(function ($unitsQuery) use ($like, $merchantId) {
                        $unitsQuery->selectRaw('1')
                            ->from('product_variant_units as pvu')
                            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
                            ->whereColumn('pvu.product_variant_id', 'pv.id')
                            ->where('pvu.merchant_id', $merchantId)
                            ->where('pvu.is_active', true)
                            ->whereNull('pvu.deleted_at')
                            ->whereNull('u.deleted_at')
                            ->where(function ($unitsQuery) use ($like) {
                                $unitsQuery->whereRaw('LOWER(u.name) LIKE ?', [$like])
                                    ->orWhereRaw("LOWER(COALESCE(u.code, '')) LIKE ?", [$like]);
                            });
                    });
            });
        }

        $hasTrackExpiryCol = Schema::hasColumn('products', 'track_expiry');
        $variantCols = [
            'p.id as product_id',
            'p.name as product_name',
            'pv.id as product_variant_id',
            'pv.name as variant_name',
            'pv.sku',
            'p.tax_rate',
        ];
        if ($hasTrackExpiryCol) {
            $variantCols[] = 'p.track_expiry';
        }

        $variants = $variantsQuery
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->limit(30)
            ->get($variantCols);

        if ($variants->isEmpty()) {
            return [];
        }

        $units = DB::table('product_variant_units as pvu')
            ->join('product_variants as pv_unit', 'pv_unit.id', '=', 'pvu.product_variant_id')
            ->join('product_unit_conversions as puc', function ($join) {
                $join->on('puc.product_id', '=', 'pv_unit.product_id')
                    ->on('puc.unit_id', '=', 'pvu.unit_id');
            })
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->whereIn('pvu.product_variant_id', $variants->pluck('product_variant_id'))
            ->where('pvu.merchant_id', $merchantId)
            ->where('pv_unit.merchant_id', $merchantId)
            ->where('puc.merchant_id', $merchantId)
            ->where('pvu.is_active', true)
            ->where('u.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('u.deleted_at')
            ->where(function ($query) use ($merchantId) {
                $query->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
            })
            ->orderByDesc('puc.is_base')
            ->orderBy('u.name')
            ->get([
                'pvu.product_variant_id',
                'pvu.unit_id',
                'u.name as unit_name',
                'u.code as unit_code',
                'puc.conversion_value as conversion_rate',
                'puc.is_base',
                'pvu.cost as unit_cost',
            ])
            ->groupBy('product_variant_id');

        $productIds = $variants->pluck('product_id')->unique()->values()->all();

        $catalogSuppliersByProduct = $productIds !== []
            ? DB::table('product_supplier')
                ->where('merchant_id', $merchantId)
                ->whereIn('product_id', $productIds)
                ->get(['product_id', 'supplier_id'])
                ->groupBy('product_id')
                ->map(fn ($rows) => $rows->pluck('supplier_id')->map(fn ($id) => (int) $id)->unique()->values()->all())
            : collect();

        $catalogByProduct = $supplierId !== null
            ? DB::table('product_supplier')
                ->where('merchant_id', $merchantId)
                ->where('supplier_id', $supplierId)
                ->whereIn('product_id', $productIds)
                ->get([
                    'product_id',
                    'supplier_sku',
                    'contract_price',
                    'last_purchase_price',
                    'last_purchased_at',
                    'min_order_qty',
                    'lead_time_days',
                    'is_preferred',
                ])
                ->keyBy('product_id')
            : collect();

        return $variants
            ->map(function ($variant) use ($units, $catalogByProduct, $catalogSuppliersByProduct) {
                $catalog = $catalogByProduct->get($variant->product_id);
                $contractBaseStr = $catalog && $catalog->contract_price !== null && bccomp(Numeric::string($catalog->contract_price, '0'), '0', 4) > 0
                    ? Numeric::string($catalog->contract_price, '0')
                    : null;
                $lastBaseStr = $catalog && $catalog->last_purchase_price !== null && bccomp(Numeric::string($catalog->last_purchase_price, '0'), '0', 4) > 0
                    ? Numeric::string($catalog->last_purchase_price, '0')
                    : null;

                return [
                    'product_id' => $variant->product_id,
                    'product_name' => $variant->product_name,
                    'product_variant_id' => $variant->product_variant_id,
                    'variant_name' => $variant->variant_name,
                    'sku' => $variant->sku,
                    'tax_rate' => $variant->tax_rate,
                    'track_expiry' => (bool) ($variant->track_expiry ?? false),
                    'catalog_supplier_ids' => $catalogSuppliersByProduct->get($variant->product_id) ?? [],
                    'supplier_catalog' => $catalog ? [
                        'supplier_sku' => $catalog->supplier_sku,
                        'contract_price' => $catalog->contract_price !== null ? (float) $catalog->contract_price : null,
                        'last_purchase_price' => $catalog->last_purchase_price !== null ? (float) $catalog->last_purchase_price : null,
                        'last_purchased_at' => $catalog->last_purchased_at,
                        'min_order_qty' => $catalog->min_order_qty !== null ? (float) $catalog->min_order_qty : null,
                        'lead_time_days' => $catalog->lead_time_days !== null ? (int) $catalog->lead_time_days : null,
                        'is_preferred' => (bool) $catalog->is_preferred,
                    ] : null,
                    'units' => $units->get($variant->product_variant_id, collect())
                        ->map(function ($unit) use ($contractBaseStr, $lastBaseStr) {
                            $row = (array) $unit;
                            $convStr = Numeric::string($row['conversion_rate'] ?? '1', '1');
                            if ($contractBaseStr !== null) {
                                $row['suggested_unit_price'] = (float) Numeric::roundHalfUp(bcmul($contractBaseStr, $convStr, 10), 4);
                                $row['price_source'] = 'contract';
                            } elseif ($lastBaseStr !== null) {
                                $row['suggested_unit_price'] = (float) Numeric::roundHalfUp(bcmul($lastBaseStr, $convStr, 10), 4);
                                $row['price_source'] = 'last_purchase';
                            } else {
                                $row['suggested_unit_price'] = $row['unit_cost'] !== null ? (float) $row['unit_cost'] : 0.0;
                                $row['price_source'] = 'master_cost';
                            }

                            return $row;
                        })
                        ->values()
                        ->all(),
                ];
            })
            ->all();
    }

    public function find(int $id): GoodsReceipt
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $relations = [
            'supplier:id,name,code',
            'warehouse:id,name,code',
            'purchaseOrder:id,document_number,order_date',
            'items.productVariant.product:id,name,track_expiry',
            'items.unit:id,name,code',
            'items.batches',
            'purchaseReturns' => fn ($q) => $q->select([
                'id', 'merchant_id', 'goods_receipt_id', 'document_number',
                'return_date', 'status', 'settlement_method', 'reason_code', 'grand_total',
            ])->orderByDesc('return_date')->orderByDesc('id'),
            'purchaseReturns.items.productVariant.product:id,name',
            'purchaseReturns.items.unit:id,name,code',
            'creator:id,name',
            'updater:id,name',
            'poster:id,name',
            'voider:id,name',
        ];

        if (Schema::hasTable('branches')) {
            $relations[] = 'branch:id,name';
        }
        if (Schema::hasTable('purchase_invoices')) {
            $relations[] = 'invoice:id,document_number';
        }
        if (Schema::hasTable('purchase_order_items')) {
            $relations[] = 'items.purchaseOrderItem:id,unit_id,unit_quantity,base_quantity,received_base_quantity,conversion_rate,unit_price';
            $relations[] = 'items.purchaseOrderItem.unit:id,name,code';
        }

        $receipt = GoodsReceipt::query()
            ->with($relations)
            ->findOrFail($id);

        $this->assertReceiptAccessible($receipt, $accessibleBranchIds, $merchantId);
        $this->attachAvailableUnits($receipt);
        $this->attachReturnedQuantities($receipt);

        return $receipt;
    }

    private function attachReturnedQuantities(GoodsReceipt $receipt): void
    {
        if ($receipt->status !== DocumentStatus::Posted || ! Schema::hasTable('purchase_return_items')) {
            $receipt->setAttribute('returned_quantities_by_item', []);

            return;
        }

        $returnedQuantities = DB::table('purchase_return_items as pri')
            ->join('purchase_returns as pr', 'pr.id', '=', 'pri.purchase_return_id')
            ->where('pr.merchant_id', $receipt->merchant_id)
            ->where('pri.merchant_id', $receipt->merchant_id)
            ->where('pr.goods_receipt_id', $receipt->id)
            ->where('pr.status', DocumentStatus::Posted->value)
            ->whereNull('pr.deleted_at')
            ->groupBy('pri.goods_receipt_item_id')
            ->selectRaw('pri.goods_receipt_item_id, SUM(pri.unit_quantity) as total_returned')
            ->pluck('total_returned', 'goods_receipt_item_id')
            ->all();

        $receipt->setAttribute('returned_quantities_by_item', $returnedQuantities);
    }

    private function attachAvailableUnits(GoodsReceipt $receipt): void
    {
        $variantIds = $receipt->items->pluck('product_variant_id')->filter()->unique()->values()->all();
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

        foreach ($receipt->items as $item) {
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

    public function create(array $data, array $lines): GoodsReceipt
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($data, $lines, $merchantId, $accessibleBranchIds) {
            if ($this->settings->get()->requirePo && empty($data['purchase_order_id'])) {
                throw new PurchaseRuleException('Pengaturan mewajibkan penerimaan barang dibuat dari Purchase Order.');
            }

            $warehouse = $this->resolveActiveWarehouse((int) ($data['warehouse_id'] ?? 0));
            $order = $this->loadOrderForReceipt($data['purchase_order_id'] ?? null, (int) $data['supplier_id'], (int) $warehouse->id);
            if ($order !== null) {
                $this->assertReceiptDateNotBeforeOrder($order, $data['receipt_date'] ?? null);
                if (! empty($data['branch_id']) && $order->branch_id !== null && (int) $data['branch_id'] !== (int) $order->branch_id) {
                    throw new PurchaseRuleException('Cabang penerimaan harus sama dengan cabang pada PO.');
                }
            }

            if (empty($data['branch_id'])) {
                $data['branch_id'] = $order?->branch_id ?? $this->resolveBranchIdForWarehouse((int) $warehouse->id, $merchantId, $accessibleBranchIds);
            }

            $resolvedBranchId = isset($data['branch_id']) && $data['branch_id'] !== '' ? (int) $data['branch_id'] : null;
            $this->assertWarehouseBranchLink((int) $warehouse->id, $resolvedBranchId);
            $this->assertLocationAccessible((int) $warehouse->id, $resolvedBranchId, $accessibleBranchIds, $merchantId);

            // Defense-in-depth (IDOR/DoS guard): GR tanpa PO tidak boleh menyimpan purchase_order_item_id mentah.
            if ($order === null) {
                $lines = array_map(static fn (array $line): array => array_merge($line, ['purchase_order_item_id' => null]), $lines);
            }
            $prepared = $this->preparer->prepare($data, $lines, forReceipt: true);

            if ($order !== null) {
                $this->assertNoDraftForOrder($order);
                $this->assertWithinOrder($order, $prepared->items, lock: false);
            }

            $receipt = new GoodsReceipt;
            $receipt->fill(array_merge(
                Arr::only($data, self::HEADER_FIELDS),
                $prepared->header,
                ['document_number' => $this->numbers->generate('goods_receipt')],
            ));
            $receipt->save();
            $createdItems = $receipt->items()->createMany($prepared->items);
            $this->syncItemBatches($receipt, $createdItems, array_values($lines));

            return $receipt->load('items.batches');
        });
    }

    /** Hanya draft; item diganti seluruhnya karena belum ada stok yang bergerak. */
    public function update(GoodsReceipt|int $receipt, array $data, array $lines): GoodsReceipt
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($receipt, $data, $lines, $merchantId, $accessibleBranchIds) {
            $receipt = $this->lock($receipt);
            $this->assertReceiptAccessible($receipt, $accessibleBranchIds, $merchantId);

            if (! $receipt->status->isEditable()) {
                throw new PurchaseRuleException('Hanya penerimaan berstatus draft yang dapat diubah.');
            }

            if ($this->settings->get()->requirePo && empty($data['purchase_order_id'])) {
                throw new PurchaseRuleException('Pengaturan mewajibkan penerimaan barang dibuat dari Purchase Order.');
            }

            $warehouse = $this->resolveActiveWarehouse((int) ($data['warehouse_id'] ?? 0));
            $order = $this->loadOrderForReceipt($data['purchase_order_id'] ?? null, (int) $data['supplier_id'], (int) $warehouse->id);
            if ($order !== null) {
                $this->assertReceiptDateNotBeforeOrder($order, $data['receipt_date'] ?? null);
                if (! empty($data['branch_id']) && $order->branch_id !== null && (int) $data['branch_id'] !== (int) $order->branch_id) {
                    throw new PurchaseRuleException('Cabang penerimaan harus sama dengan cabang pada PO.');
                }
            }

            if (empty($data['branch_id'])) {
                $data['branch_id'] = $order?->branch_id ?? $this->resolveBranchIdForWarehouse((int) $warehouse->id, $merchantId, $accessibleBranchIds);
            }

            $resolvedBranchId = isset($data['branch_id']) && $data['branch_id'] !== '' ? (int) $data['branch_id'] : null;
            $this->assertWarehouseBranchLink((int) $warehouse->id, $resolvedBranchId);
            $this->assertLocationAccessible((int) $warehouse->id, $resolvedBranchId, $accessibleBranchIds, $merchantId);

            // Defense-in-depth (IDOR/DoS guard): GR tanpa PO tidak boleh menyimpan purchase_order_item_id mentah.
            if ($order === null) {
                $lines = array_map(static fn (array $line): array => array_merge($line, ['purchase_order_item_id' => null]), $lines);
            }
            $prepared = $this->preparer->prepare($data, $lines, forReceipt: true);

            if ($order !== null) {
                $this->assertNoDraftForOrder($order, $receipt->getKey());
                $this->assertWithinOrder($order, $prepared->items, lock: false);
            }

            $receipt->fill(array_merge(Arr::only($data, self::HEADER_FIELDS), $prepared->header))->save();
            $receipt->items()->delete();
            $createdItems = $receipt->items()->createMany($prepared->items);
            $this->syncItemBatches($receipt, $createdItems, array_values($lines));

            return $receipt->load('items.batches');
        });
    }

    public function delete(GoodsReceipt|int $receipt): void
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        DB::transaction(function () use ($receipt, $merchantId, $accessibleBranchIds) {
            $receipt = $this->lock($receipt);
            $this->assertReceiptAccessible($receipt, $accessibleBranchIds, $merchantId);

            if (! $receipt->status->isEditable()) {
                throw new PurchaseRuleException('Hanya draft yang dapat dihapus. Penerimaan yang sudah diposting dibatalkan (void).');
            }

            $receipt->delete(); // soft delete
        });
    }

    /**
     * Posting: stok bertambah, HPP (moving average) diperbarui, qty diterima pada PO bertambah.
     * Seluruhnya satu transaksi: bila satu item gagal, tidak ada stok yang setengah berubah.
     */
    public function post(GoodsReceipt|int $receipt): GoodsReceipt
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($receipt, $merchantId, $accessibleBranchIds) {
            // Baca ulang dengan kunci: dua klik "Posting" bersamaan tidak boleh sama-sama lolos.
            $receipt = $this->lock($receipt, withItems: true);
            $this->assertReceiptAccessible($receipt, $accessibleBranchIds, $merchantId);

            if (! $receipt->status->canPost()) {
                throw new PurchaseRuleException('Hanya penerimaan berstatus draft yang dapat diposting.');
            }
            if ($receipt->items->isEmpty()) {
                throw new PurchaseRuleException('Penerimaan tanpa item tidak dapat diposting.');
            }

            if ($this->settings->get()->requirePo && $receipt->purchase_order_id === null) {
                throw new PurchaseRuleException('Pengaturan mewajibkan penerimaan barang dibuat dari Purchase Order.');
            }

            // Re-validasi master aktif saat posting (guard terhadap perubahan master setelah draft disimpan).
            $this->resolveActiveWarehouse((int) $receipt->warehouse_id);
            $this->assertActiveSupplier((int) $receipt->supplier_id, $merchantId);
            $this->assertActiveReceiptItems($receipt);

            // Pemeriksaan sisa PO yang MENENTUKAN: baris PO dikunci, sehingga dua penerimaan
            // yang diposting bersamaan tidak bisa sama-sama memakai sisa yang sama.
            $order = null;
            $receivedByOrderItem = [];
            if ($receipt->purchase_order_id !== null) {
                $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($receipt->purchase_order_id);
                if (! $order->status->canReceive()) {
                    throw new PurchaseRuleException('PO sudah tidak dapat menerima barang (status: '.$order->status->label().').');
                }
                $receivedByOrderItem = $this->assertWithinOrder($order, $receipt->items, lock: true);
            }

            // Item diurutkan tetap sebelum memutasi stok: baris warehouse_stocks dikunci
            // berurutan, sehingga dua posting bersamaan tidak saling menunggu (deadlock).
            $items = $receipt->items->sortBy([['product_variant_id', 'asc'], ['id', 'asc']]);

            $stockBatches = app(StockBatchService::class);
            $hasBatchTable = Schema::hasTable('stock_batches');
            $trackExpiryByVariant = $hasBatchTable
                ? DB::table('product_variants as pv')
                    ->join('products as p', 'p.id', '=', 'pv.product_id')
                    ->where('pv.merchant_id', $receipt->merchant_id)
                    ->whereIn('pv.id', $items->pluck('product_variant_id')->unique())
                    ->get(['pv.id', 'p.name', 'p.track_expiry'])
                    ->keyBy('id')
                : collect();

            $mutationTimestamp = $this->resolveMutationTimestamp($receipt->receipt_date);

            foreach ($items as $item) {
                $itemBatches = $item->batches ?? collect();
                $variantMeta = $trackExpiryByVariant->get($item->product_variant_id);
                if ($variantMeta && ! empty($variantMeta->track_expiry)) {
                    if ($itemBatches->isEmpty() || $itemBatches->contains(fn ($b) => $b->expiry_date === null)) {
                        throw new PurchaseRuleException(
                            "Produk \"{$variantMeta->name}\" mewajibkan pencatatan batch & tanggal kedaluwarsa saat penerimaan."
                        );
                    }
                }

                if ($itemBatches->isNotEmpty()) {
                    $batchBaseSum = '0.0000';
                    foreach ($itemBatches as $b) {
                        if ($b->expiry_date !== null && $receipt->receipt_date !== null && $b->expiry_date->toDateString() < $receipt->receipt_date->toDateString()) {
                            throw new PurchaseRuleException(
                                "Tanggal kedaluwarsa batch ({$b->expiry_date->toDateString()}) sudah melewati tanggal penerimaan ({$receipt->receipt_date->toDateString()})."
                            );
                        }
                        $batchBaseSum = bcadd($batchBaseSum, Numeric::roundHalfUp(Numeric::string($b->base_quantity, '0'), 4), 4);
                    }
                    $expectedBaseQty = Numeric::roundHalfUp(Numeric::string($item->base_quantity, '0'), 4);
                    if (bccomp($batchBaseSum, $expectedBaseQty, 4) !== 0) {
                        throw new PurchaseRuleException(
                            "Total kuantitas dasar batch ({$batchBaseSum}) harus sama dengan kuantitas dasar item ({$expectedBaseQty})."
                        );
                    }
                }

                // unit_cost (per SATUAN DASAR) sudah memuat diskon, alokasi diskon header,
                // dan pajak bila tax_in_cost; inilah yang memengaruhi moving average.
                $receiptMutation = $this->stock->recordMutation(
                    warehouseId: $receipt->warehouse_id,
                    productVariantId: $item->product_variant_id,
                    baseQuantity: (float) $item->base_quantity,
                    mutationType: MutationType::PurchaseReceipt->value,
                    incomingUnitCost: (float) $item->unit_cost,
                    referenceType: 'goods_receipt',
                    referenceId: $receipt->id,
                    referenceNumber: $receipt->document_number,
                    notes: $receipt->notes,
                    mutatedAt: $mutationTimestamp,
                );

                if ($hasBatchTable && $itemBatches->isNotEmpty()) {
                    foreach ($itemBatches as $batch) {
                        $stockBatches->addBatch(
                            warehouseId: (int) $receipt->warehouse_id,
                            productVariantId: (int) $item->product_variant_id,
                            batchNumber: (string) $batch->batch_number,
                            expiryDate: $batch->expiry_date?->toDateString(),
                            baseQuantity: (float) $batch->base_quantity,
                            unitCost: (float) $item->unit_cost,
                            goodsReceiptId: (int) $receipt->id,
                            notes: $batch->notes,
                            stockMutationId: (int) $receiptMutation->id,
                        );
                    }
                }
            }

            if ($order !== null) {
                $this->orders->applyReceipt($order, $receivedByOrderItem);
            }

            $receipt->forceFill([
                'status' => DocumentStatus::Posted,
                'posted_at' => now(),
                'posted_by' => auth('merchant')->id(),
            ])->saveQuietly();

            // Perbarui last_purchase_price pada katalog supplier (product_supplier) bila sudah terdaftar
            $productIdsByVariant = DB::table('product_variants')
                ->where('merchant_id', $receipt->merchant_id)
                ->whereIn('id', $items->pluck('product_variant_id')->unique())
                ->pluck('product_id', 'id');

            $basePricesByProduct = [];
            foreach ($items as $item) {
                $productId = $productIdsByVariant->get($item->product_variant_id);
                if (! $productId || bccomp((string) $item->base_quantity, '0', 4) <= 0) {
                    continue;
                }
                $netBasePrice = bccomp((string) $item->subtotal, '0', 4) > 0
                    ? bcdiv((string) $item->subtotal, (string) $item->base_quantity, 4)
                    : (string) $item->unit_cost;
                $basePricesByProduct[(int) $productId] = $netBasePrice;
            }
            $this->supplierCatalog->recordLastPurchasePrices(
                (int) $receipt->supplier_id,
                $basePricesByProduct,
                $receipt->receipt_date ?? now()
            );

            return $receipt;
        });
    }

    /**
     * Void: stok dikembalikan lewat mutasi pembalik (ledger tidak pernah diedit), dan qty
     * diterima pada PO dikurangi. Ditolak bila sudah difakturkan, atau bila pengembalian
     * membuat stok negatif sementara merchant tidak mengizinkannya (diputuskan StockService).
     */
    public function void(GoodsReceipt|int $receipt, string $reason): GoodsReceipt
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new PurchaseRuleException('Alasan pembatalan wajib diisi minimal 3 karakter.');
        }

        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        return DB::transaction(function () use ($receipt, $reason, $merchantId, $accessibleBranchIds) {
            $receipt = $this->lock($receipt, withItems: true);
            $this->assertReceiptAccessible($receipt, $accessibleBranchIds, $merchantId);

            if (! $receipt->status->canVoid()) {
                throw new PurchaseRuleException('Hanya penerimaan yang sudah diposting yang dapat di-void.');
            }
            // Faktur menyalin nilai penerimaan ini; faktur harus di-void lebih dulu agar
            // hutang dan stok tidak saling bertentangan.
            if ($receipt->isInvoiced()) {
                throw new PurchaseRuleException('Penerimaan sudah difakturkan. Batalkan fakturnya terlebih dahulu.');
            }
            // Retur pembelian (draft/posted) merujuk penerimaan ini; harus dihapus/di-void
            // lebih dulu agar tidak terjadi double-reversal stok dan retur yatim.
            if ($receipt->purchaseReturns()
                ->whereIn('status', [DocumentStatus::Draft->value, DocumentStatus::Posted->value])
                ->exists()) {
                throw new PurchaseRuleException('Penerimaan memiliki retur pembelian aktif (draft/posted). Hapus atau batalkan returnya terlebih dahulu.');
            }

            $order = null;
            if ($receipt->purchase_order_id !== null) {
                // Urutan lock diseragamkan dengan post(): goods_receipts -> purchase_orders -> warehouse_stocks -> stock_batches
                // untuk mencegah AB-BA deadlock saat post() dan void() berjalan bersamaan.
                $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($receipt->purchase_order_id);
            }

            $items = $receipt->items->sortBy([['product_variant_id', 'asc'], ['id', 'asc']]);
            $stockBatches = app(StockBatchService::class);
            $hasBatchTable = Schema::hasTable('stock_batches');

            foreach ($items as $item) {
                $voidMutation = $this->stock->recordMutation(
                    warehouseId: $receipt->warehouse_id,
                    productVariantId: $item->product_variant_id,
                    baseQuantity: -(float) $item->base_quantity,
                    mutationType: MutationType::PurchaseReceiptVoid->value,
                    referenceType: 'goods_receipt',
                    referenceId: $receipt->id,
                    referenceNumber: $receipt->document_number,
                    notes: "Void {$receipt->document_number}: {$reason}",
                    reversedUnitCost: (float) $item->unit_cost,
                );

                if ($hasBatchTable && ($item->batches ?? collect())->isNotEmpty()) {
                    foreach ($item->batches as $batch) {
                        // post() hanya mencatat ke stock_batches jika expiry_date terisi; skip bila null agar tidak memotong batch GR lain.
                        if ($batch->expiry_date === null) {
                            continue;
                        }
                        $stockBatches->deductSpecificBatch(
                            warehouseId: (int) $receipt->warehouse_id,
                            productVariantId: (int) $item->product_variant_id,
                            batchNumber: (string) $batch->batch_number,
                            baseQuantity: (float) $batch->base_quantity,
                            expiryDate: $batch->expiry_date->toDateString(),
                            stockMutationId: (int) $voidMutation->id,
                            reversedUnitCost: (float) $item->unit_cost,
                        );
                    }
                }
            }

            if ($order !== null) {
                $this->orders->revertReceipt($order, $this->sumByOrderItem($receipt->items));
            }

            $receipt->forceFill([
                'status' => DocumentStatus::Voided,
                'voided_at' => now(),
                'voided_by' => auth('merchant')->id(),
                'void_reason' => $reason,
            ])->saveQuietly();

            $productIds = DB::table('product_variants')
                ->where('merchant_id', $receipt->merchant_id)
                ->whereIn('id', $items->pluck('product_variant_id')->unique())
                ->pluck('product_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $this->supplierCatalog->recalculateLastPurchasePrices((int) $receipt->supplier_id, $productIds);

            return $receipt;
        });
    }

    /** PO harus terbuka, milik supplier yang sama, dan menuju gudang yang sama dengan penerimaan. */
    private function loadOrderForReceipt(mixed $orderId, int $supplierId, int $warehouseId): ?PurchaseOrder
    {
        if ($orderId === null || $orderId === '') {
            return null;
        }

        // MerchantScope: PO milik merchant lain tidak akan ditemukan.
        // Kunci PO agar pembuatan dua draft untuk PO yang sama berjalan serial.
        $order = PurchaseOrder::query()->lockForUpdate()->findOrFail((int) $orderId);

        if (! $order->status->canReceive()) {
            throw new PurchaseRuleException('PO ini belum disetujui atau sudah tidak dapat menerima barang.');
        }
        if ((int) $order->supplier_id !== $supplierId) {
            throw new PurchaseRuleException('Supplier penerimaan harus sama dengan supplier pada PO.');
        }
        if ((int) $order->warehouse_id !== $warehouseId) {
            throw new PurchaseRuleException('Gudang penerimaan harus sama dengan gudang tujuan pada PO.');
        }

        return $order;
    }

    /**
     * Satu PO hanya boleh memiliki satu draft Goods Receipt aktif.
     * Penerimaan posted tetap boleh lebih dari satu untuk mendukung partial receipt.
     */
    private function assertNoDraftForOrder(PurchaseOrder $order, ?int $ignoreReceiptId = null): void
    {
        $query = GoodsReceipt::query()
            ->where('purchase_order_id', $order->getKey())
            ->where('status', DocumentStatus::Draft->value);

        if ($ignoreReceiptId !== null) {
            $query->whereKeyNot($ignoreReceiptId);
        }

        if ($query->exists()) {
            throw new PurchaseRuleException(
                "PO {$order->document_number} sudah memiliki draft penerimaan barang. Selesaikan, ubah, atau hapus draft tersebut terlebih dahulu."
            );
        }
    }

    /**
     * Pastikan setiap baris merujuk item PO yang benar dan total per item PO tidak melebihi sisa.
     *
     * @param  iterable<array<string,mixed>|GoodsReceiptItem>  $items
     * @return array<int,string> id item PO => total qty satuan dasar yang diminta
     */
    private function assertWithinOrder(PurchaseOrder $order, iterable $items, bool $lock): array
    {
        $query = $order->items()->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $orderItems = $query->get()->keyBy('id');

        $requested = [];
        foreach ($items as $item) {
            $orderItemId = data_get($item, 'purchase_order_item_id');
            if ($orderItemId === null) {
                throw new PurchaseRuleException('Setiap baris penerimaan dari PO harus merujuk item PO. Barang di luar PO dicatat pada penerimaan tanpa PO.');
            }

            $orderItem = $orderItems->get((int) $orderItemId)
                ?? throw new PurchaseRuleException("Item PO #{$orderItemId} bukan bagian dari PO ini.");

            if ((int) data_get($item, 'product_variant_id') !== (int) $orderItem->product_variant_id) {
                throw new PurchaseRuleException("Produk pada baris tidak sesuai dengan item PO #{$orderItemId}.");
            }

            if ($this->settings->get()->blockInvoiceOnVarianceExceeded) {
                $poBaseQty = Numeric::string($orderItem->base_quantity, '0');
                $poSubtotal = Numeric::string($orderItem->subtotal, '0');
                $poConv = Numeric::string($orderItem->conversion_rate, '1');
                $poBasePrice = bccomp($poBaseQty, '0', 4) > 0
                    ? bcdiv($poSubtotal, $poBaseQty, 10)
                    : (bccomp($poConv, '0', 6) > 0
                        ? bcdiv(Numeric::string($orderItem->unit_price, '0'), $poConv, 10)
                        : Numeric::string($orderItem->unit_price, '0'));

                $grBaseQty = Numeric::string(data_get($item, 'base_quantity'), '0');
                $grSubtotal = Numeric::string(data_get($item, 'subtotal'), '0');
                $grConv = Numeric::string(data_get($item, 'conversion_rate', '1'), '1');
                $grUnitPrice = Numeric::string(data_get($item, 'unit_price', '0'), '0');
                $grBasePrice = bccomp($grBaseQty, '0', 4) > 0
                    ? bcdiv($grSubtotal, $grBaseQty, 10)
                    : (bccomp($grConv, '0', 6) > 0
                        ? bcdiv($grUnitPrice, $grConv, 10)
                        : $grUnitPrice);

                $diff = bcsub($grBasePrice, $poBasePrice, 10);
                if (bccomp($diff, '0', 4) !== 0) {
                    $absDiff = bccomp($diff, '0', 10) < 0 ? bcmul($diff, '-1', 10) : $diff;
                    $pct = bccomp($poBasePrice, '0', 10) > 0
                        ? bcdiv(bcmul($absDiff, '100', 10), $poBasePrice, 4)
                        : '100.0000';
                    $tolerance = $this->settings->get()->priceVarianceTolerancePercent;
                    if (bccomp($pct, $tolerance, 4) > 0) {
                        throw new PurchaseRuleException(
                            "Harga penerimaan pada item PO #{$orderItem->id} melebihi batas toleransi varians harga terhadap PO ({$tolerance}%)."
                        );
                    }
                }
            }

            $requested[$orderItem->id] = bcadd($requested[$orderItem->id] ?? '0', (string) data_get($item, 'base_quantity'), 4);
        }

        foreach ($requested as $orderItemId => $qty) {
            if (bccomp($qty, (string) $orderItems->get($orderItemId)->remaining_base_quantity, 4) > 0) {
                throw new PurchaseRuleException("Penerimaan melebihi sisa PO pada item #{$orderItemId}.");
            }
        }

        return $requested;
    }

    /**
     * @param  iterable<GoodsReceiptItem>  $items
     * @return array<int,string>
     */
    private function sumByOrderItem(iterable $items): array
    {
        $sum = [];
        foreach ($items as $item) {
            if ($item->purchase_order_item_id === null) {
                continue;
            }
            $sum[$item->purchase_order_item_id] = bcadd($sum[$item->purchase_order_item_id] ?? '0', (string) $item->base_quantity, 4);
        }

        return $sum;
    }

    /**
     * Simpan pecahan batch/expiry per baris item GR (mendukung multi-expiry per item).
     * Nomor batch di-generate otomatis jika kosong (mis. GR-202611-0001-L1-B1).
     */
    private function syncItemBatches(GoodsReceipt $receipt, Collection $createdItems, array $rawLines): void
    {
        if (! Schema::hasTable('goods_receipt_item_batches')) {
            return;
        }

        foreach ($createdItems->values() as $lineIdx => $item) {
            $rawBatches = $rawLines[$lineIdx]['batches'] ?? [];
            if (! is_array($rawBatches) || $rawBatches === []) {
                continue;
            }

            $batchList = array_values($rawBatches);
            $lastIdx = count($batchList) - 1;
            $itemUnitQty = Numeric::roundHalfUp(Numeric::string($item->unit_quantity, '0'), 4);
            $itemBaseQty = Numeric::roundHalfUp(Numeric::string($item->base_quantity, '0'), 4);
            $convRate = Numeric::string($item->conversion_rate, '1');

            $sumUnitQty = '0.0000';
            $validated = [];
            foreach ($batchList as $batchIdx => $b) {
                $unitQty = Numeric::roundHalfUp(Numeric::string($b['unit_quantity'] ?? 0, '0'), 4);
                if (bccomp($unitQty, '0', 4) <= 0) {
                    throw new PurchaseRuleException('Kuantitas setiap batch harus lebih besar dari 0.');
                }

                $sumUnitQty = bcadd($sumUnitQty, $unitQty, 4);
                $batchNo = trim((string) ($b['batch_number'] ?? ''));
                if ($batchNo === '') {
                    $batchNo = sprintf('%s-L%d-B%d', $receipt->document_number, $lineIdx + 1, $batchIdx + 1);
                }

                $expiryDate = ! empty($b['expiry_date'])
                    ? Carbon::parse($b['expiry_date'])->toDateString()
                    : null;
                if ($expiryDate !== null && $receipt->receipt_date !== null && $expiryDate < $receipt->receipt_date->toDateString()) {
                    throw new PurchaseRuleException(
                        "Tanggal kedaluwarsa batch ({$expiryDate}) pada baris #".($lineIdx + 1)." sudah melewati tanggal penerimaan ({$receipt->receipt_date->toDateString()})."
                    );
                }

                $validated[] = [
                    'batch_number' => $batchNo,
                    'expiry_date' => $expiryDate,
                    'unit_quantity' => $unitQty,
                    'notes' => isset($b['notes']) && trim((string) $b['notes']) !== '' ? trim((string) $b['notes']) : null,
                ];
            }

            if (bccomp($sumUnitQty, $itemUnitQty, 4) !== 0) {
                throw new PurchaseRuleException(
                    "Total kuantitas batch ({$sumUnitQty}) pada baris #".($lineIdx + 1)." harus sama dengan kuantitas diterima ({$itemUnitQty})."
                );
            }

            $sumBaseQty = '0.0000';
            $records = [];
            foreach ($validated as $batchIdx => $b) {
                if ($batchIdx === $lastIdx) {
                    $baseQty = bcsub($itemBaseQty, $sumBaseQty, 4);
                    if (bccomp($baseQty, '0', 4) <= 0) {
                        throw new PurchaseRuleException(
                            'Pembulatan kuantitas batch pada baris #'.($lineIdx + 1).' tidak valid (melebihi kuantitas dasar item).'
                        );
                    }
                } else {
                    $baseQty = Numeric::roundHalfUp(bcmul($b['unit_quantity'], $convRate, 10), 4);
                    if (bccomp($baseQty, '0', 4) <= 0) {
                        throw new PurchaseRuleException(
                            'Kuantitas dasar batch pada baris #'.($lineIdx + 1).' harus lebih besar dari 0.'
                        );
                    }
                }

                $sumBaseQty = bcadd($sumBaseQty, $baseQty, 4);
                $records[] = array_merge($b, ['base_quantity' => $baseQty]);
            }

            $item->batches()->createMany($records);
        }
    }

    /** Verifikasi gudang aktif milik merchant saat ini (defense-in-depth di level service). */
    private function resolveActiveWarehouse(int $warehouseId): object
    {
        $merchantId = $this->requireMerchant();

        $columns = Schema::hasColumn('warehouses', 'branch_id')
            ? ['id', 'branch_id']
            : ['id'];

        $warehouse = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('id', $warehouseId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first($columns);

        if (! $warehouse) {
            throw new PurchaseRuleException('Gudang tidak ditemukan atau tidak aktif.');
        }

        return $warehouse;
    }

    private function assertActiveSupplier(int $supplierId, int $merchantId): void
    {
        $exists = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('id', $supplierId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw new PurchaseRuleException('Supplier tidak ditemukan atau tidak aktif.');
        }
    }

    private function assertActiveReceiptItems(GoodsReceipt $receipt): void
    {
        $variantIds = $receipt->items->pluck('product_variant_id')->unique()->values()->all();
        if ($variantIds === []) {
            return;
        }

        $query = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('pv.merchant_id', $receipt->merchant_id)
            ->where('p.merchant_id', $receipt->merchant_id)
            ->whereIn('pv.id', $variantIds)
            ->where('pv.is_active', true)
            ->whereNull('pv.deleted_at')
            ->where('p.is_active', true)
            ->whereNull('p.deleted_at')
            ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
            ->where('p.track_stock', true);

        if (Schema::hasColumn('products', 'can_be_purchased')) {
            $query->where('p.can_be_purchased', true);
        }

        $validVariantCount = $query->count();
        if ($validVariantCount !== count($variantIds)) {
            throw new PurchaseRuleException('Sebagian produk atau varian pada penerimaan ini sudah tidak aktif atau tidak lagi melacak stok.');
        }
    }

    private function resolveMutationTimestamp(mixed $receiptDate): Carbon
    {
        if (! $receiptDate instanceof Carbon) {
            return now();
        }

        if ($receiptDate->isToday()) {
            return now();
        }

        return $receiptDate->copy()->setTimeFrom(now());
    }

    private function assertReceiptDateNotBeforeOrder(PurchaseOrder $order, mixed $receiptDate): void
    {
        if (! $order->order_date || ! $receiptDate) {
            return;
        }

        $recDate = Carbon::parse($receiptDate)->toDateString();
        $ordDate = $order->order_date->toDateString();

        if ($recDate < $ordDate) {
            throw new PurchaseRuleException(
                "Tanggal penerimaan ({$recDate}) tidak boleh sebelum tanggal Purchase Order ({$ordDate})."
            );
        }
    }

    /** Kunci baris dan baca ulang (status model dari pemanggil bisa sudah basi). */
    private function lock(GoodsReceipt|int $receipt, bool $withItems = false): GoodsReceipt
    {
        $id = $receipt instanceof GoodsReceipt ? $receipt->getKey() : $receipt;
        $query = GoodsReceipt::query()->lockForUpdate();
        if ($withItems) {
            $query->with(Schema::hasTable('goods_receipt_item_batches') ? ['items.batches'] : ['items']);
        }

        return $query->findOrFail($id);
    }

    private function requireMerchant(): int
    {
        $id = MerchantContext::id();
        abort_unless($id !== null, 403, 'Merchant context is required.');

        return (int) $id;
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
    private function applyBranchScope($query, ?array $accessibleBranchIds, int $merchantId, string $alias = 'goods_receipts'): void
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
    private function assertReceiptAccessible(GoodsReceipt $receipt, ?array $accessibleBranchIds, int $merchantId): void
    {
        if ($accessibleBranchIds === null) {
            return;
        }

        if ($accessibleBranchIds === []) {
            abort(403, 'Anda tidak memiliki akses ke cabang pada penerimaan barang ini.');
        }

        if ($receipt->branch_id !== null) {
            abort_unless(
                in_array((int) $receipt->branch_id, $accessibleBranchIds, true),
                403,
                'Anda tidak memiliki akses ke penerimaan barang cabang lain.',
            );

            return;
        }

        if (! Schema::hasTable('branch_warehouses')) {
            abort(403, 'Anda tidak memiliki akses ke penerimaan barang gudang lain.');
        }

        $allowedViaWarehouse = DB::table('branch_warehouses')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', (int) $receipt->warehouse_id)
            ->where('is_active', true)
            ->whereIn('branch_id', $accessibleBranchIds)
            ->exists();

        abort_unless($allowedViaWarehouse, 403, 'Anda tidak memiliki akses ke penerimaan barang gudang lain.');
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
}
