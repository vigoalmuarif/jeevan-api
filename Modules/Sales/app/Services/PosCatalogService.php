<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Helpers\SchemaCache;
use Modules\Core\Models\PaymentMethod;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Models\ProductVariantUnit;
use Modules\Product\Services\PriceResolverService;
use Modules\Sales\Enums\SalesOrderType;
use Modules\Sales\Enums\SalesPaymentMethod;

class PosCatalogService
{
    public function __construct(
        private readonly PriceResolverService $priceResolver,
        private readonly PosConfigResolver $configResolver,
    ) {}

    /**
     * Resolve active branch and its primary warehouse for POS operations.
     *
     * @return array{branch_id:int,branch_name:string,warehouse_id:int,warehouse_name:string}
     */
    public function resolveBranchWarehouse(int $branchId): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $branch = DB::table('branches')
            ->where('id', $branchId)
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first();

        if (! $branch) {
            throw ValidationException::withMessages([
                'branch_id' => 'Cabang tidak ditemukan atau tidak aktif.',
            ]);
        }

        $warehouse = null;

        if (! empty($branch->primary_warehouse_id)) {
            $warehouse = DB::table('warehouses')
                ->where('id', (int) $branch->primary_warehouse_id)
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->first(['id', 'name']);
        }

        if ($warehouse === null && SchemaCache::hasTable('branch_warehouses')) {
            $warehouse = DB::table('branch_warehouses')
                ->join('warehouses', 'warehouses.id', '=', 'branch_warehouses.warehouse_id')
                ->where('branch_warehouses.merchant_id', $merchantId)
                ->where('branch_warehouses.branch_id', $branchId)
                ->where('branch_warehouses.is_active', true)
                ->where('warehouses.merchant_id', $merchantId)
                ->where('warehouses.is_active', true)
                ->whereNull('warehouses.deleted_at')
                ->orderByDesc('branch_warehouses.is_primary')
                ->orderBy('branch_warehouses.id')
                ->select('warehouses.id', 'warehouses.name')
                ->first();
        }

        if ($warehouse === null) {
            throw ValidationException::withMessages([
                'branch_id' => 'Cabang ini belum memiliki gudang utama aktif untuk transaksi POS.',
            ]);
        }

        return [
            'branch_id' => (int) $branch->id,
            'branch_name' => (string) $branch->name,
            'warehouse_id' => (int) $warehouse->id,
            'warehouse_name' => (string) $warehouse->name,
        ];
    }

    /**
     * Ambil daftar katalog produk siap jual pada cabang aktif beserta stok gudang utama & harga jual.
     *
     * @return array<string, mixed>
     */
    public function catalog(array $filters): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $branchId = (int) $filters['branch_id'];
        $branchInfo = $this->resolveBranchWarehouse($branchId);
        $warehouseId = $branchInfo['warehouse_id'];
        $priceListId = ! empty($filters['price_list_id']) ? (int) $filters['price_list_id'] : null;

        if ($priceListId === null && ! empty($filters['order_type'])) {
            $branchConfig = $this->configResolver->resolveForBranch($branchId);
            $mappedId = $branchConfig['channel_price_lists'][(string) $filters['order_type']] ?? null;
            if ($mappedId !== null && (int) $mappedId > 0) {
                $priceListId = (int) $mappedId;
            }
        }

        $query = ProductVariant::query()
            ->where('product_variants.merchant_id', $merchantId)
            ->where('product_variants.is_active', true)
            ->whereHas('product', function ($q) use ($merchantId, $filters) {
                $q->where('merchant_id', $merchantId)
                    ->where('is_active', true)
                    ->where('can_be_sold', true);

                if (! empty($filters['category_id'])) {
                    $categoryId = (int) $filters['category_id'];
                    $q->whereHas('categories', fn ($c) => $c->where('categories.id', $categoryId));
                }
            })
            ->whereHas('units', fn ($u) => $u->where('merchant_id', $merchantId)->where('is_active', true));

        // Hanya tampilkan produk/varian yang di-assign ke cabang aktif melalui branch_active_products.
        $query->whereExists(function ($sub) use ($merchantId, $branchId) {
            $sub->select(DB::raw(1))
                ->from('branch_active_products')
                ->whereColumn('branch_active_products.product_variant_id', 'product_variants.id')
                ->where('branch_active_products.merchant_id', $merchantId)
                ->where('branch_active_products.branch_id', $branchId);
        });

        if (! empty($filters['barcode'])) {
            $barcode = mb_strtolower(trim((string) $filters['barcode']));
            $query->where(function ($q) use ($barcode, $merchantId) {
                $q->whereRaw('LOWER(COALESCE(product_variants.sku, \'\')) = ?', [$barcode])
                    ->orWhereHas('units', fn ($u) => $u
                        ->where('merchant_id', $merchantId)
                        ->where('is_active', true)
                        ->whereRaw('LOWER(COALESCE(barcode, \'\')) = ?', [$barcode]));
            });
        } elseif (! empty($filters['search'])) {
            $search = mb_strtolower(trim((string) $filters['search']));
            $like = "%{$search}%";
            $query->where(function ($q) use ($like, $merchantId) {
                $q->whereRaw('LOWER(COALESCE(product_variants.name, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(product_variants.sku, \'\')) LIKE ?', [$like])
                    ->orWhereHas('product', fn ($p) => $p->whereRaw('LOWER(products.name) LIKE ?', [$like]))
                    ->orWhereHas('units', fn ($u) => $u
                        ->where('merchant_id', $merchantId)
                        ->where('is_active', true)
                        ->whereRaw('LOWER(COALESCE(barcode, \'\')) LIKE ?', [$like]));
            });
        }

        $hasTaxSchema = SchemaCache::hasTable('taxes') && SchemaCache::hasColumn('products', 'tax_id');
        $hasSendToKitchen = SchemaCache::hasColumn('products', 'send_to_kitchen');
        $productCols = 'id,name,track_stock,can_be_sold,is_taxable,tax_id,tax_rate'.($hasSendToKitchen ? ',send_to_kitchen' : '');
        $productSelect = 'product:'.$productCols;

        $with = [
            $productSelect,
            'product.categories:id,name',
            'product.images:id,product_id,path,sort_order',
            'images:id,product_variant_id,path,sort_order',
            'units' => fn ($u) => $u->where('merchant_id', $merchantId)->where('is_active', true)->orderByDesc('is_base')->orderBy('id'),
            'units.unit:id,name,code',
        ];
        if ($hasTaxSchema) {
            $with[] = 'product.tax:id,code,name,rate,type';
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 40), 1), 100);
        $paginator = $query
            ->with($with)
            ->orderBy('product_variants.id')
            ->paginate($perPage);

        $variantIds = $paginator->getCollection()->pluck('id')->all();
        $stocksByVariant = empty($variantIds)
            ? collect()
            : DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('quantity', 'product_variant_id');

        $allUnits = $paginator->getCollection()->flatMap(fn (ProductVariant $variant) => $variant->units);
        $resolvedPrices = $this->priceResolver->resolveMany(
            units: $allUnits,
            quantity: 1.0,
            priceListId: $priceListId,
            branchId: $branchId,
            skipScopeValidation: $priceListId === null,
        );

        // Batch-load modifier groups & options for all products on this page (ZERO N+1 queries).
        $productIds = $paginator->getCollection()->pluck('product_id')->unique()->values()->all();
        $modifiersByProduct = $this->batchLoadProductModifiers($merchantId, $productIds);

        // Batch-load Product Bundles & component stocks/86/prices (ZERO N+1 queries).
        $bundlesByProduct = $this->batchLoadProductBundles(
            merchantId: $merchantId,
            branchId: $branchId,
            warehouseId: $warehouseId,
            productIds: $productIds,
            priceListId: $priceListId,
        );

        // Batch-load estimasi porsi tersedia dari resep aktif berdasarkan stok bahan baku gudang utama (ZERO N+1).
        $recipeAvailableByVariant = $this->batchResolveRecipeAvailableStocks($merchantId, $warehouseId, $variantIds);

        // Batch-load Quick 86 (Sold Out today) status for all variants on this page (1 query, ZERO N+1).
        $soldOutVariantMap = [];
        if (! empty($variantIds) && SchemaCache::hasTable('branch_sold_out_items')) {
            $today = now()->toDateString();
            $soldOutIds = DB::table('branch_sold_out_items')
                ->where('merchant_id', $merchantId)
                ->where('branch_id', $branchId)
                ->whereIn('product_variant_id', $variantIds)
                ->where(function ($q) use ($today) {
                    $q->whereNull('sold_out_date')
                        ->orWhere('sold_out_date', '>=', $today);
                })
                ->pluck('product_variant_id')
                ->all();
            foreach ($soldOutIds as $sid) {
                $soldOutVariantMap[(int) $sid] = true;
            }
        }

        $items = $paginator->getCollection()->map(function (ProductVariant $variant) use ($stocksByVariant, $resolvedPrices, $modifiersByProduct, $bundlesByProduct, $recipeAvailableByVariant, $soldOutVariantMap, $hasTaxSchema) {
            $onHand = round((float) ($stocksByVariant[$variant->id] ?? 0), 4);
            $product = $variant->product;
            $imagePath = $variant->images->first()?->path ?? $product?->images?->first()?->path;
            $productTax = $hasTaxSchema && $product?->relationLoaded('tax') ? $product->tax : null;
            $bundleMeta = $bundlesByProduct[(int) $variant->product_id] ?? null;
            $hasRecipe = array_key_exists((int) $variant->id, $recipeAvailableByVariant);

            $units = $variant->units->map(function ($vu) use ($resolvedPrices, $bundleMeta) {
                $resolved = $resolvedPrices[(int) $vu->id] ?? [
                    'price' => (float) $vu->default_price,
                    'source' => 'default_price',
                ];

                $effectivePrice = (float) $resolved['price'];
                if ($bundleMeta !== null && ($bundleMeta['pricing_mode'] ?? '') === 'sum_minus_discount' && isset($bundleMeta['estimated_price'])) {
                    $effectivePrice = (float) $bundleMeta['estimated_price'];
                }

                return [
                    'product_variant_unit_id' => (int) $vu->id,
                    'unit_id' => (int) $vu->unit_id,
                    'unit_name' => (string) ($vu->unit?->name ?? 'Pcs'),
                    'unit_code' => $vu->unit?->code,
                    'conversion_value' => (float) $vu->conversion_value,
                    'is_base' => (bool) $vu->is_base,
                    'barcode' => $vu->barcode,
                    'default_price' => (float) $vu->default_price,
                    'resolved_price' => $effectivePrice,
                    'pricing_source' => $resolved['source'],
                ];
            })->values()->all();

            $isSoldOut = (bool) ($soldOutVariantMap[(int) $variant->id] ?? false);
            if (! $isSoldOut && $bundleMeta !== null && ! empty($bundleMeta['has_sold_out_fixed_component'])) {
                $isSoldOut = true;
            }

            $availableStock = $bundleMeta !== null
                ? $bundleMeta['available_stock']
                : ($hasRecipe ? $recipeAvailableByVariant[(int) $variant->id] : null);

            return [
                'product_id' => (int) $variant->product_id,
                'product_variant_id' => (int) $variant->id,
                'product_name' => (string) ($product?->name ?? ''),
                'variant_name' => $variant->name,
                'sku' => $variant->sku,
                'track_stock' => (bool) ($product?->track_stock ?? true),
                'send_to_kitchen' => (bool) ($product?->send_to_kitchen ?? true),
                'has_recipe' => $hasRecipe,
                'is_sold_out' => $isSoldOut,
                'is_taxable' => (bool) ($product?->is_taxable ?? false),
                'tax_id' => $hasTaxSchema && $product?->tax_id !== null ? (int) $product->tax_id : null,
                'tax_name' => $productTax?->name,
                'tax_type' => $productTax ? (string) $productTax->type : 'exclusive',
                'tax_rate' => (float) ($product?->tax_rate ?? 0),
                'on_hand_stock' => $onHand,
                'available_stock' => $availableStock,
                'image_url' => $imagePath ? asset('storage/'.ltrim((string) $imagePath, '/')) : null,
                'categories' => $product?->categories?->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name])->values()->all() ?? [],
                'units' => $units,
                'modifier_groups' => $modifiersByProduct[(int) $variant->product_id] ?? [],
                'bundle' => $bundleMeta !== null ? [
                    'id' => $bundleMeta['id'],
                    'bundle_type' => $bundleMeta['bundle_type'],
                    'pricing_mode' => $bundleMeta['pricing_mode'],
                    'discount_type' => $bundleMeta['discount_type'],
                    'discount_value' => $bundleMeta['discount_value'],
                    'available_stock' => $bundleMeta['available_stock'],
                    'estimated_price' => $bundleMeta['estimated_price'],
                    'fixed_items' => $bundleMeta['fixed_items'],
                    'groups' => $bundleMeta['groups'],
                ] : null,
            ];
        })->values()->all();

        return [
            'branch' => $branchInfo,
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    /**
     * Ambil peta stok gudang utama cabang untuk daftar product_variant_id secara ringan (tanpa memuat katalog penuh).
     *
     * @param  array<int, int>  $variantIds
     * @return array<int, float>
     */
    public function stocks(int $branchId, array $variantIds): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $branchInfo = $this->resolveBranchWarehouse($branchId);
        $warehouseId = $branchInfo['warehouse_id'];

        $ids = array_values(array_unique(array_filter(array_map('intval', $variantIds), fn (int $id) => $id > 0)));
        if (empty($ids)) {
            return [];
        }

        $stocksByVariant = DB::table('warehouse_stocks')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_variant_id', $ids)
            ->pluck('quantity', 'product_variant_id');

        $recipeAvailableByVariant = $this->batchResolveRecipeAvailableStocks($merchantId, $warehouseId, $ids);

        $result = [];
        foreach ($ids as $id) {
            $result[$id] = array_key_exists($id, $recipeAvailableByVariant)
                ? $recipeAvailableByVariant[$id]
                : round((float) ($stocksByVariant[$id] ?? 0), 4);
        }

        return $result;
    }

    /**
     * Resolusi harga jual per satuan untuk layar kasir POS.
     *
     * @return array<string, mixed>
     */
    public function resolvePrice(int $variantUnitId, float $quantity, ?int $priceListId = null, ?int $branchId = null): array
    {
        return $this->priceResolver->resolve($variantUnitId, $quantity, $priceListId, $branchId);
    }

    /**
     * Resolusi harga jual batch untuk seluruh keranjang kasir POS dalam 1 request (0 N+1).
     *
     * @param  array<int, array{product_variant_unit_id: int|string, quantity: float|int|string}>  $items
     * @return array<int, array<string, mixed>>
     */
    public function resolvePricesBatch(array $items, ?int $priceListId = null, ?int $branchId = null): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $unitIds = array_values(array_unique(array_map(
            static fn (array $item): int => (int) $item['product_variant_unit_id'],
            $items,
        )));

        $units = ProductVariantUnit::query()
            ->where('merchant_id', $merchantId)
            ->whereIn('id', $unitIds)
            ->get()
            ->keyBy('id');

        $lines = [];
        $lineIndexes = [];
        foreach ($items as $idx => $item) {
            $unitId = (int) $item['product_variant_unit_id'];
            $unit = $units->get($unitId);
            if (! $unit) {
                continue;
            }
            $lines[$idx] = [
                'unit' => $unit,
                'quantity' => (float) $item['quantity'],
            ];
            $lineIndexes[] = $idx;
        }

        if ($lines === []) {
            return [];
        }

        $resolved = $this->priceResolver->resolveManyForLines($lines, $priceListId, $branchId);

        $output = [];
        foreach ($lineIndexes as $idx) {
            if (! isset($resolved[$idx])) {
                continue;
            }
            $output[] = array_merge($resolved[$idx], [
                'index' => $idx,
                'product_variant_unit_id' => (int) $items[$idx]['product_variant_unit_id'],
                'quantity' => (float) $items[$idx]['quantity'],
            ]);
        }

        return $output;
    }

    /**
     * Quick 86: Daftar produk aktif cabang beserta status Habis Hari Ini (untuk POS & KDS).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSoldOutMenu(int $branchId, ?string $search = null, bool $onlySoldOut = false): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $this->resolveBranchWarehouse($branchId);
        $today = now()->toDateString();

        $query = DB::table('branch_active_products as bap')
            ->join('product_variants as pv', 'pv.id', '=', 'bap.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('branch_sold_out_items as bso', function ($join) use ($merchantId, $branchId, $today) {
                $join->on('bso.product_variant_id', '=', 'pv.id')
                    ->where('bso.merchant_id', '=', $merchantId)
                    ->where('bso.branch_id', '=', $branchId)
                    ->where(function ($q) use ($today) {
                        $q->whereNull('bso.sold_out_date')
                            ->orWhere('bso.sold_out_date', '>=', $today);
                    });
            })
            ->where('bap.merchant_id', $merchantId)
            ->where('bap.branch_id', $branchId)
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->where('pv.is_active', true)
            ->where('p.is_active', true)
            ->where('p.can_be_sold', true)
            ->select([
                'pv.id as product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'p.track_stock',
                'bso.id as sold_out_id',
                'bso.sold_out_date',
                'bso.reason',
            ]);

        if ($onlySoldOut) {
            $query->whereNotNull('bso.id');
        }

        if ($search !== null && trim($search) !== '') {
            $like = '%'.mb_strtolower(trim($search)).'%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(p.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(pv.name, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(pv.sku, \'\')) LIKE ?', [$like]);
            });
        }

        return $query
            ->orderByRaw('CASE WHEN bso.id IS NOT NULL THEN 0 ELSE 1 END')
            ->orderBy('p.name')
            ->orderBy('pv.id')
            ->limit(150)
            ->get()
            ->map(fn ($row) => [
                'product_variant_id' => (int) $row->product_variant_id,
                'product_id' => (int) $row->product_id,
                'product_name' => (string) $row->product_name,
                'variant_name' => $row->variant_name,
                'sku' => $row->sku,
                'track_stock' => (bool) $row->track_stock,
                'is_sold_out' => $row->sold_out_id !== null,
                'sold_out_date' => $row->sold_out_date,
                'reason' => $row->reason,
            ])
            ->values()
            ->all();
    }

    /**
     * Quick 86: Toggle status Habis Hari Ini (Sold Out) untuk suatu varian pada cabang tertentu.
     *
     * @return array<string, mixed>
     */
    public function toggleSoldOut(int $branchId, int $productVariantId, bool $isSoldOut, ?string $reason = null): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $this->resolveBranchWarehouse($branchId);

        $variantExists = DB::table('product_variants')
            ->where('id', $productVariantId)
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $variantExists) {
            throw ValidationException::withMessages([
                'product_variant_id' => 'Varian produk tidak ditemukan atau bukan milik merchant ini.',
            ]);
        }

        $today = now()->toDateString();
        $now = now();
        $userId = Auth::guard('merchant')->id() ?? Auth::id();

        if ($isSoldOut) {
            $cleanReason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
            DB::table('branch_sold_out_items')->updateOrInsert(
                [
                    'merchant_id' => $merchantId,
                    'branch_id' => $branchId,
                    'product_variant_id' => $productVariantId,
                ],
                [
                    'sold_out_date' => $today,
                    'reason' => $cleanReason,
                    'marked_by' => $userId,
                    'updated_at' => $now,
                    'created_at' => $now,
                ],
            );
        } else {
            DB::table('branch_sold_out_items')
                ->where('merchant_id', $merchantId)
                ->where('branch_id', $branchId)
                ->where('product_variant_id', $productVariantId)
                ->delete();
        }

        return [
            'branch_id' => $branchId,
            'product_variant_id' => $productVariantId,
            'is_sold_out' => $isSoldOut,
            'sold_out_date' => $isSoldOut ? $today : null,
        ];
    }

    /**
     * Pencarian pelanggan server-side untuk combobox layar kasir POS.
     *
     * @return array<int, array{id:int,code:?string,name:string,phone:?string}>
     */
    public function searchCustomers(array $filters = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $limit = min(max((int) ($filters['limit'] ?? 30), 1), 50);

        $query = DB::table('customers')
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at');

        if (! empty($filters['search'])) {
            $search = mb_strtolower(trim((string) $filters['search']));
            $like = "%{$search}%";
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(phone, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(code, \'\')) LIKE ?', [$like]);
            });
        }

        return $query
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'code', 'name', 'phone'])
            ->map(fn ($c) => [
                'id' => (int) $c->id,
                'code' => $c->code,
                'name' => (string) $c->name,
                'phone' => $c->phone,
            ])
            ->values()
            ->all();
    }

    /**
     * Opsi dropdown awal untuk layar POS & riwayat penjualan.
     *
     * @return array<string, mixed>
     */
    public function options(?int $branchId = null): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $branches = DB::table('branches')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderByDesc('is_main')
            ->orderBy('name')
            ->get(['id', 'name', 'primary_warehouse_id', 'is_main'])
            ->map(fn ($b) => [
                'id' => (int) $b->id,
                'name' => (string) $b->name,
                'primary_warehouse_id' => $b->primary_warehouse_id ? (int) $b->primary_warehouse_id : null,
                'is_main' => (bool) $b->is_main,
            ])
            ->values()
            ->all();

        $categories = DB::table('categories')
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name])
            ->values()
            ->all();

        $customers = $this->searchCustomers(['limit' => 30]);

        $paymentMethods = [];
        if (SchemaCache::hasTable('payment_methods')) {
            $query = PaymentMethod::query()
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereIn('scope', ['sales', 'both']);

            if (SchemaCache::hasTable('cash_bank_accounts')) {
                $query->with('cashBankAccount:id,name,account_type');
            }

            $masterMethods = $query
                ->orderByDesc('is_default_sales')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get();

            if ($masterMethods->isNotEmpty()) {
                $paymentMethods = $masterMethods->map(fn (PaymentMethod $pm) => [
                    'id' => (int) $pm->id,
                    'code' => (string) $pm->code,
                    'value' => $pm->toSalesPaymentMethod(),
                    'label' => (string) $pm->name,
                    'is_cash' => $pm->isCash(),
                    'category' => (string) $pm->category,
                    'cash_bank_account_id' => $pm->cash_bank_account_id !== null ? (int) $pm->cash_bank_account_id : null,
                    'cash_bank_account_name' => $pm->relationLoaded('cashBankAccount') ? $pm->cashBankAccount?->name : null,
                    'mdr_rate' => (float) $pm->mdr_rate,
                    'fixed_fee' => (float) $pm->fixed_fee,
                    'requires_reference' => (bool) $pm->requires_reference,
                    'is_default_sales' => (bool) $pm->is_default_sales,
                ])->values()->all();
            }
        }

        if ($paymentMethods === []) {
            $paymentMethods = array_map(fn (SalesPaymentMethod $m) => [
                'value' => $m->value,
                'label' => $m->label(),
                'is_cash' => $m->isCash(),
            ], SalesPaymentMethod::cases());
        }

        $orderTypes = array_map(fn (SalesOrderType $t) => [
            'value' => $t->value,
            'label' => $t->label(),
            'applies_service_charge' => $t->appliesServiceCharge(),
        ], SalesOrderType::cases());

        $branchIds = array_map(fn (array $b) => $b['id'], $branches);
        $branchPosConfigs = $this->configResolver->resolveForBranches($branchIds);
        $defaultBranchId = ($branchId !== null && array_key_exists($branchId, $branchPosConfigs))
            ? $branchId
            : ($branchIds[0] ?? null);
        $activePosConfig = $defaultBranchId !== null
            ? $branchPosConfigs[$defaultBranchId]
            : $this->configResolver->resolveForBranch(null);

        $priceLists = [];
        if (SchemaCache::hasTable('price_lists')) {
            $hasMarkupCol = SchemaCache::hasColumn('price_lists', 'default_markup_percent');
            $columns = $hasMarkupCol
                ? ['id', 'code', 'name', 'default_markup_percent']
                : ['id', 'code', 'name'];
            $priceLists = DB::table('price_lists')
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->orderBy('name')
                ->get($columns)
                ->map(fn ($pl) => [
                    'id' => (int) $pl->id,
                    'code' => $pl->code,
                    'name' => (string) $pl->name,
                    'default_markup_percent' => $hasMarkupCol && $pl->default_markup_percent !== null
                        ? (float) $pl->default_markup_percent
                        : null,
                ])
                ->values()
                ->all();
        }

        return [
            'branches' => $branches,
            'categories' => $categories,
            'customers' => $customers,
            'payment_methods' => $paymentMethods,
            'order_types' => $orderTypes,
            'price_lists' => $priceLists,
            'pos_config' => $activePosConfig,
            'branch_pos_configs' => $branchPosConfigs,
        ];
    }

    /**
     * Batch-load active modifier groups & options keyed by product_id (2 constant queries, 0 N+1).
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function batchLoadProductModifiers(int $merchantId, array $productIds): array
    {
        if (empty($productIds) || ! SchemaCache::hasTable('product_modifier_groups')) {
            return [];
        }

        $links = DB::table('product_modifier_groups')
            ->join('modifier_groups', 'modifier_groups.id', '=', 'product_modifier_groups.modifier_group_id')
            ->where('product_modifier_groups.merchant_id', $merchantId)
            ->whereIn('product_modifier_groups.product_id', $productIds)
            ->where('modifier_groups.merchant_id', $merchantId)
            ->where('modifier_groups.is_active', true)
            ->whereNull('modifier_groups.deleted_at')
            ->orderBy('product_modifier_groups.sort_order')
            ->orderBy('modifier_groups.sort_order')
            ->orderBy('modifier_groups.id')
            ->select([
                'product_modifier_groups.product_id',
                'modifier_groups.id as group_id',
                'modifier_groups.name',
                'modifier_groups.selection_type',
                'modifier_groups.is_required',
                'modifier_groups.min_select',
                'modifier_groups.max_select',
            ])
            ->get();

        if ($links->isEmpty()) {
            return [];
        }

        $groupIds = $links->pluck('group_id')->unique()->values()->all();

        $optionsByGroup = DB::table('modifier_options')
            ->where('merchant_id', $merchantId)
            ->whereIn('modifier_group_id', $groupIds)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get([
                'id',
                'modifier_group_id',
                'name',
                'price_adjustment',
                'is_default',
            ])
            ->groupBy('modifier_group_id');

        $result = [];
        foreach ($links as $link) {
            $groupId = (int) $link->group_id;
            $rawOptions = $optionsByGroup->get($groupId, collect());
            if ($rawOptions->isEmpty()) {
                continue;
            }

            $result[(int) $link->product_id][] = [
                'id' => $groupId,
                'name' => (string) $link->name,
                'selection_type' => (string) $link->selection_type,
                'is_required' => (bool) $link->is_required,
                'min_select' => (int) $link->min_select,
                'max_select' => $link->max_select !== null ? (int) $link->max_select : null,
                'options' => $rawOptions->map(fn ($opt) => [
                    'id' => (int) $opt->id,
                    'name' => (string) $opt->name,
                    'price_adjustment' => (float) $opt->price_adjustment,
                    'is_default' => (bool) $opt->is_default,
                ])->values()->all(),
            ];
        }

        return $result;
    }

    /**
     * Batch-load active product bundles, groups, options, component stocks, Quick 86 & resolved prices (ZERO N+1).
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array<string, mixed>>
     */
    private function batchLoadProductBundles(
        int $merchantId,
        int $branchId,
        int $warehouseId,
        array $productIds,
        ?int $priceListId = null,
    ): array {
        if (empty($productIds) || ! SchemaCache::hasTable('product_bundles') || ! SchemaCache::hasTable('product_bundle_items')) {
            return [];
        }

        $bundles = DB::table('product_bundles')
            ->where('merchant_id', $merchantId)
            ->whereIn('product_id', $productIds)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get([
                'id',
                'product_id',
                'bundle_type',
                'pricing_mode',
                'discount_type',
                'discount_value',
            ]);

        if ($bundles->isEmpty()) {
            return [];
        }

        $bundleIds = $bundles->pluck('id')->map(fn ($id) => (int) $id)->all();

        $groupsByBundle = SchemaCache::hasTable('product_bundle_groups')
            ? DB::table('product_bundle_groups')
                ->where('merchant_id', $merchantId)
                ->whereIn('product_bundle_id', $bundleIds)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'product_bundle_id', 'name', 'min_select', 'max_select', 'sort_order'])
                ->groupBy('product_bundle_id')
            : collect();

        $rawItems = DB::table('product_bundle_items as pbi')
            ->join('product_variant_units as pvu', 'pvu.id', '=', 'pbi.product_variant_unit_id')
            ->join('product_variants as pv', 'pv.id', '=', 'pbi.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('units as u', 'u.id', '=', 'pvu.unit_id')
            ->where('pbi.merchant_id', $merchantId)
            ->whereIn('pbi.product_bundle_id', $bundleIds)
            ->whereNull('pvu.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->orderBy('pbi.sort_order')
            ->orderBy('pbi.id')
            ->get([
                'pbi.id',
                'pbi.product_bundle_id',
                'pbi.product_bundle_group_id',
                'pbi.product_variant_id',
                'pbi.product_variant_unit_id',
                'pbi.quantity',
                'pbi.upcharge_amount',
                'pbi.is_default',
                'pbi.sort_order',
                'pvu.conversion_value',
                'pvu.default_price',
                'pv.product_id',
                'pv.name as variant_name',
                'pv.sku',
                'p.name as product_name',
                'p.track_stock',
                'u.name as unit_name',
                'u.code as unit_code',
            ]);

        $componentVariantIds = $rawItems->pluck('product_variant_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $componentUnitIds = $rawItems->pluck('product_variant_unit_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $compStocks = empty($componentVariantIds)
            ? collect()
            : DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->whereIn('product_variant_id', $componentVariantIds)
                ->pluck('quantity', 'product_variant_id');

        $compSoldOut = [];
        if (! empty($componentVariantIds) && SchemaCache::hasTable('branch_sold_out_items')) {
            $today = now()->toDateString();
            $soIds = DB::table('branch_sold_out_items')
                ->where('merchant_id', $merchantId)
                ->where('branch_id', $branchId)
                ->whereIn('product_variant_id', $componentVariantIds)
                ->where(function ($q) use ($today) {
                    $q->whereNull('sold_out_date')
                        ->orWhere('sold_out_date', '>=', $today);
                })
                ->pluck('product_variant_id')
                ->all();
            foreach ($soIds as $sid) {
                $compSoldOut[(int) $sid] = true;
            }
        }

        // Komponen yang punya resep aktif tidak dibatasi oleh warehouse_stocks produk jadi
        $recipeVariantMap = [];
        if (! empty($componentVariantIds) && SchemaCache::hasTable('product_recipes')) {
            $recVarIds = DB::table('product_recipes')
                ->where('merchant_id', $merchantId)
                ->whereIn('product_variant_id', $componentVariantIds)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->pluck('product_variant_id')
                ->all();
            foreach ($recVarIds as $rvId) {
                $recipeVariantMap[(int) $rvId] = true;
            }
        }

        $compUnitModels = empty($componentUnitIds)
            ? collect()
            : ProductVariantUnit::query()
                ->where('merchant_id', $merchantId)
                ->whereIn('id', $componentUnitIds)
                ->get();

        $compResolvedPrices = $compUnitModels->isEmpty()
            ? []
            : $this->priceResolver->resolveMany(
                units: $compUnitModels,
                quantity: 1.0,
                priceListId: $priceListId,
                branchId: $branchId,
                skipScopeValidation: $priceListId === null,
            );

        $itemsByBundle = $rawItems->groupBy('product_bundle_id');

        $formatItem = static function ($row) use ($compStocks, $compSoldOut, $compResolvedPrices): array {
            $vid = (int) $row->product_variant_id;
            $uid = (int) $row->product_variant_unit_id;
            $resolvedPrice = isset($compResolvedPrices[$uid]['price'])
                ? round((float) $compResolvedPrices[$uid]['price'], 2)
                : round((float) $row->default_price, 2);

            return [
                'id' => (int) $row->id,
                'product_bundle_group_id' => $row->product_bundle_group_id !== null ? (int) $row->product_bundle_group_id : null,
                'product_id' => (int) $row->product_id,
                'product_variant_id' => $vid,
                'product_variant_unit_id' => $uid,
                'product_name' => (string) $row->product_name,
                'variant_name' => $row->variant_name,
                'sku' => $row->sku,
                'unit_name' => (string) ($row->unit_name ?? 'Pcs'),
                'unit_code' => $row->unit_code,
                'conversion_value' => round((float) $row->conversion_value, 4),
                'quantity' => round((float) $row->quantity, 4),
                'upcharge_amount' => round((float) $row->upcharge_amount, 2),
                'is_default' => (bool) $row->is_default,
                'track_stock' => (bool) $row->track_stock,
                'on_hand_stock' => round((float) ($compStocks[$vid] ?? 0), 4),
                'is_sold_out' => (bool) ($compSoldOut[$vid] ?? false),
                'resolved_price' => $resolvedPrice,
            ];
        };

        $result = [];
        foreach ($bundles as $bundle) {
            $bId = (int) $bundle->id;
            $bItems = $itemsByBundle->get($bId, collect());
            $fixedRaw = $bItems->filter(fn ($r) => $r->product_bundle_group_id === null);
            $fixedFormatted = $fixedRaw->map($formatItem)->values()->all();

            $groupsFormatted = [];
            foreach ($groupsByBundle->get($bId, collect()) as $grp) {
                $gId = (int) $grp->id;
                $opts = $bItems->filter(fn ($r) => (int) ($r->product_bundle_group_id ?? 0) === $gId)
                    ->map($formatItem)
                    ->values()
                    ->all();

                $groupsFormatted[] = [
                    'id' => $gId,
                    'name' => (string) $grp->name,
                    'min_select' => (int) $grp->min_select,
                    'max_select' => (int) $grp->max_select,
                    'sort_order' => (int) $grp->sort_order,
                    'options' => $opts,
                ];
            }

            // Hitung available_stock efektif untuk Paket Tetap berbasis komponen berstok (Retail-Aware)
            $availableStock = null;
            $hasSoldOutFixed = false;
            if ((string) $bundle->bundle_type === 'fixed') {
                $neededBaseByVariant = [];
                foreach ($fixedFormatted as $fi) {
                    if ($fi['is_sold_out']) {
                        $hasSoldOutFixed = true;
                    }
                    if ($fi['track_stock'] && ! isset($recipeVariantMap[$fi['product_variant_id']])) {
                        $reqBase = round((float) $fi['quantity'] * max(0.0001, (float) $fi['conversion_value']), 4);
                        if ($reqBase > 0) {
                            $vid = (int) $fi['product_variant_id'];
                            $neededBaseByVariant[$vid] = round(($neededBaseByVariant[$vid] ?? 0.0) + $reqBase, 4);
                        }
                    }
                }
                if (! empty($neededBaseByVariant)) {
                    $minPacks = null;
                    foreach ($neededBaseByVariant as $vid => $reqBase) {
                        $stockQty = max(0.0, (float) ($compStocks[$vid] ?? 0));
                        $possible = floor(($stockQty + 0.0000001) / $reqBase);
                        $minPacks = $minPacks === null ? $possible : min($minPacks, $possible);
                    }
                    $availableStock = (float) max(0, (int) ($minPacks ?? 0));
                }
            }

            // Estimasi harga tampilan untuk mode sum_minus_discount
            $estimatedPrice = null;
            if ((string) $bundle->pricing_mode === 'sum_minus_discount') {
                $compSum = 0.0;
                $upchargeSum = 0.0;
                if ((string) $bundle->bundle_type === 'fixed') {
                    foreach ($fixedFormatted as $fi) {
                        $compSum += $fi['resolved_price'] * $fi['quantity'];
                    }
                } else {
                    foreach ($groupsFormatted as $grp) {
                        $opts = $grp['options'];
                        $defaults = array_values(array_filter($opts, fn (array $o) => $o['is_default']));
                        $picked = ! empty($defaults) ? $defaults : array_slice($opts, 0, max(1, (int) $grp['min_select']));
                        foreach (array_slice($picked, 0, max(1, (int) $grp['min_select'])) as $opt) {
                            $compSum += $opt['resolved_price'] * $opt['quantity'];
                            $upchargeSum += $opt['upcharge_amount'];
                        }
                    }
                }
                $discVal = (float) $bundle->discount_value;
                $discAmt = match ((string) ($bundle->discount_type ?? '')) {
                    'percentage' => round(min($compSum, $compSum * (min($discVal, 100.0) / 100)), 2),
                    'fixed' => round(min($compSum, $discVal), 2),
                    default => 0.0,
                };
                $estimatedPrice = round(max(0.0, $compSum - $discAmt) + $upchargeSum, 2);
            }

            $result[(int) $bundle->product_id] = [
                'id' => $bId,
                'bundle_type' => (string) $bundle->bundle_type,
                'pricing_mode' => (string) $bundle->pricing_mode,
                'discount_type' => $bundle->discount_type,
                'discount_value' => round((float) $bundle->discount_value, 2),
                'available_stock' => $availableStock,
                'estimated_price' => $estimatedPrice,
                'has_sold_out_fixed_component' => $hasSoldOutFixed,
                'fixed_items' => $fixedFormatted,
                'groups' => $groupsFormatted,
            ];
        }

        return $result;
    }

    /**
     * Hitung estimasi porsi tersedia secara batch untuk varian yang memiliki resep aktif
     * berdasarkan stok bahan baku aktual di gudang utama cabang (ZERO N+1).
     *
     * @param  array<int, int>  $variantIds
     * @return array<int, float>
     */
    private function batchResolveRecipeAvailableStocks(int $merchantId, int $warehouseId, array $variantIds): array
    {
        if (empty($variantIds) || ! SchemaCache::hasTable('product_recipes') || ! SchemaCache::hasTable('product_recipe_items')) {
            return [];
        }

        $recipes = DB::table('product_recipes')
            ->where('merchant_id', $merchantId)
            ->whereIn('product_variant_id', $variantIds)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get(['id', 'product_variant_id', 'yield_qty']);

        if ($recipes->isEmpty()) {
            return [];
        }

        $recipeIds = $recipes->pluck('id')->map(fn ($id) => (int) $id)->all();

        $recipeItems = DB::table('product_recipe_items as pri')
            ->join('product_variant_units as pvu', 'pvu.id', '=', 'pri.ingredient_variant_unit_id')
            ->where('pri.merchant_id', $merchantId)
            ->whereIn('pri.product_recipe_id', $recipeIds)
            ->whereNull('pvu.deleted_at')
            ->get([
                'pri.product_recipe_id',
                'pri.quantity',
                'pri.waste_percent',
                'pvu.product_variant_id as ingredient_variant_id',
                'pvu.conversion_value',
            ]);

        if ($recipeItems->isEmpty()) {
            return [];
        }

        $ingredientVariantIds = $recipeItems
            ->pluck('ingredient_variant_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $ingredientStocks = DB::table('warehouse_stocks')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_variant_id', $ingredientVariantIds)
            ->pluck('quantity', 'product_variant_id');

        $itemsByRecipe = $recipeItems->groupBy('product_recipe_id');
        $result = [];

        foreach ($recipes as $rec) {
            $items = $itemsByRecipe->get($rec->id, collect());
            if ($items->isEmpty()) {
                continue;
            }

            $yieldQty = max(0.0001, (float) $rec->yield_qty);
            $neededByIngredient = [];

            foreach ($items as $ri) {
                $effectiveQty = ((float) $ri->quantity * (1 + ((float) $ri->waste_percent / 100))) / $yieldQty;
                $conv = max(0.0001, (float) $ri->conversion_value);
                $reqBase = round($effectiveQty * $conv, 4);
                if ($reqBase <= 0) {
                    continue;
                }
                $ingVarId = (int) $ri->ingredient_variant_id;
                $neededByIngredient[$ingVarId] = round(($neededByIngredient[$ingVarId] ?? 0.0) + $reqBase, 4);
            }

            if (empty($neededByIngredient)) {
                continue;
            }

            $minPortions = null;
            foreach ($neededByIngredient as $ingVarId => $reqBase) {
                $stockQty = max(0.0, (float) ($ingredientStocks[$ingVarId] ?? 0));
                $possible = floor(($stockQty + 0.0000001) / $reqBase);
                $minPortions = $minPortions === null ? $possible : min($minPortions, $possible);
            }

            $result[(int) $rec->product_variant_id] = (float) max(0, (int) ($minPortions ?? 0));
        }

        return $result;
    }
}
