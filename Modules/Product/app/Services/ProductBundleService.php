<?php

declare(strict_types=1);

namespace Modules\Product\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Product\Enums\BundlePricingMode;
use Modules\Product\Enums\BundleType;
use Modules\Product\Models\ProductBundle;
use Modules\Product\Models\ProductBundleGroup;
use Modules\Product\Models\ProductBundleItem;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Models\ProductVariantUnit;

class ProductBundleService
{
    public function __construct(
        private readonly ProductService $productService,
        private readonly AssortmentService $assortmentService,
    ) {}

    /**
     * Daftar paginated master Paket & Combo (ZERO N+1).
     *
     * @param  array<string, mixed>  $params
     */
    public function list(array $params = []): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();

        $filter = is_array($params['filter'] ?? null) ? $params['filter'] : [];
        $search = trim((string) ($filter['search'] ?? $params['search'] ?? ''));
        $bundleType = trim((string) ($filter['bundle_type'] ?? $params['bundle_type'] ?? ''));
        $pricingMode = trim((string) ($filter['pricing_mode'] ?? $params['pricing_mode'] ?? ''));
        $isActiveRaw = $filter['is_active'] ?? $params['is_active'] ?? null;

        $query = ProductBundle::query()
            ->where('product_bundles.merchant_id', $merchantId)
            ->with($this->detailRelations());

        if ($bundleType !== '' && $bundleType !== 'all') {
            $query->where('product_bundles.bundle_type', $bundleType);
        }

        if ($pricingMode !== '' && $pricingMode !== 'all') {
            $query->where('product_bundles.pricing_mode', $pricingMode);
        }

        if ($isActiveRaw !== null && $isActiveRaw !== '' && $isActiveRaw !== 'all') {
            $query->where('product_bundles.is_active', filter_var($isActiveRaw, FILTER_VALIDATE_BOOLEAN));
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->whereHas('product', function ($p) use ($like) {
                $p->whereRaw('LOWER(products.name) LIKE ?', [$like])
                    ->orWhereHas('variants', fn ($v) => $v->whereRaw("LOWER(COALESCE(product_variants.sku, '')) LIKE ?", [$like]));
            });
        }

        $perPage = min(max((int) ($params['per_page'] ?? 15), 1), 100);
        $paginator = $query->orderByDesc('product_bundles.id')->paginate($perPage);

        $this->attachBranchIds($merchantId, $paginator->getCollection());

        return $paginator;
    }

    public function show(int $id): ProductBundle
    {
        $merchantId = $this->requireMerchant();

        $bundle = ProductBundle::query()
            ->where('merchant_id', $merchantId)
            ->with($this->detailRelations())
            ->findOrFail($id);

        $this->attachBranchIds($merchantId, collect([$bundle]));

        return $bundle;
    }

    /**
     * Pencarian produk/varian/satuan aktif yang dapat dijadikan komponen paket (anti-rekursif: mengecualikan produk paket lain).
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function searchComponents(array $filters = []): array
    {
        $merchantId = $this->requireMerchant();
        $search = trim((string) ($filters['search'] ?? ''));
        $limit = min(max((int) ($filters['limit'] ?? 20), 1), 40);

        $query = ProductVariantUnit::query()
            ->select([
                'product_variant_units.id',
                'product_variant_units.product_variant_id',
                'product_variant_units.unit_id',
                'product_variant_units.conversion_value',
                'product_variant_units.default_price',
                'product_variant_units.is_base',
            ])
            ->join('product_variants', 'product_variants.id', '=', 'product_variant_units.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('product_variant_units.merchant_id', $merchantId)
            ->where('product_variant_units.is_active', true)
            ->whereNull('product_variant_units.deleted_at')
            ->where('product_variants.merchant_id', $merchantId)
            ->where('product_variants.is_active', true)
            ->whereNull('product_variants.deleted_at')
            ->where('products.merchant_id', $merchantId)
            ->where('products.is_active', true)
            ->where('products.can_be_sold', true)
            ->where('products.type', '<>', 'raw_material')
            ->whereNull('products.deleted_at')
            ->whereNotExists(function ($sub) use ($merchantId) {
                $sub->select(DB::raw(1))
                    ->from('product_bundles')
                    ->whereColumn('product_bundles.product_id', 'products.id')
                    ->where('product_bundles.merchant_id', $merchantId)
                    ->whereNull('product_bundles.deleted_at');
            });

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(products.name) LIKE ?', [$like])
                    ->orWhereRaw("LOWER(COALESCE(product_variants.name, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(product_variants.sku, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(product_variant_units.barcode, '')) LIKE ?", [$like]);
            });
        }

        return $query
            ->with([
                'unit:id,name,code',
                'variant:id,product_id,name,sku',
                'variant.product:id,name,track_stock',
            ])
            ->orderBy('products.name')
            ->orderBy('product_variants.id')
            ->orderByDesc('product_variant_units.is_base')
            ->limit($limit)
            ->get()
            ->map(fn (ProductVariantUnit $vu) => [
                'product_id' => (int) $vu->variant->product_id,
                'product_variant_id' => (int) $vu->product_variant_id,
                'product_variant_unit_id' => (int) $vu->id,
                'product_name' => (string) ($vu->variant?->product?->name ?? ''),
                'variant_name' => $vu->variant?->name,
                'sku' => $vu->variant?->sku,
                'unit_name' => (string) ($vu->unit?->name ?? 'Pcs'),
                'unit_code' => $vu->unit?->code,
                'conversion_value' => round((float) $vu->conversion_value, 4),
                'default_price' => round((float) $vu->default_price, 2),
                'track_stock' => (bool) ($vu->variant?->product?->track_stock ?? true),
            ])
            ->values()
            ->all();
    }

    /**
     * Buat Paket / Combo baru + produk katalog 1-to-1 (`track_stock = false`, `can_be_sold = true`) + branch assignment.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): ProductBundle
    {
        $merchantId = $this->requireMerchant();
        $userId = Auth::guard('merchant')->id() ?? Auth::id();

        $bundleType = BundleType::from((string) $data['bundle_type']);
        $pricingMode = BundlePricingMode::from((string) $data['pricing_mode']);
        $this->validatePricingConfig($pricingMode, $data);

        return DB::transaction(function () use ($merchantId, $userId, $bundleType, $pricingMode, $data) {
            $componentUnitMap = $this->validateAndResolveComponentUnits($merchantId, $bundleType, $data);
            $baseUnitId = $this->resolveBundleBaseUnitId($merchantId, ! empty($data['base_unit_id']) ? (int) $data['base_unit_id'] : null);
            $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
            $price = $pricingMode === BundlePricingMode::FixedPrice
                ? round(max(0.0, (float) ($data['price'] ?? 0)), 2)
                : round(max(0.0, (float) ($data['price'] ?? 0)), 2);

            $branchIds = array_key_exists('branch_ids', $data)
                ? array_values(array_unique(array_filter(array_map('intval', $data['branch_ids'] ?? []), fn (int $id) => $id > 0)))
                : DB::table('branches')
                    ->where('merchant_id', $merchantId)
                    ->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

            $branchOverrides = array_map(
                static fn (int $branchId): array => [
                    'branch_id' => $branchId,
                    'override_type' => 'include',
                ],
                $branchIds,
            );

            $productPayload = [
                'type' => 'product',
                'name' => trim((string) $data['name']),
                'description' => isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null,
                'track_stock' => false,
                'can_be_sold' => true,
                'can_be_purchased' => false,
                'is_taxable' => (bool) ($data['is_taxable'] ?? false),
                'tax_id' => ! empty($data['tax_id']) ? (int) $data['tax_id'] : null,
                'tax_rate' => isset($data['tax_rate']) && $data['tax_rate'] !== '' ? (float) $data['tax_rate'] : null,
                'is_active' => $isActive,
                'category_ids' => $data['category_ids'] ?? [],
                'sku' => trim((string) $data['sku']),
                'barcode' => isset($data['barcode']) && trim((string) $data['barcode']) !== '' ? trim((string) $data['barcode']) : null,
                'base_unit_id' => $baseUnitId,
                'cost' => 0,
                'default_price' => $price,
                'branch_overrides' => $branchOverrides,
            ];

            $product = $this->productService->create($productPayload);

            $bundle = new ProductBundle([
                'product_id' => (int) $product->id,
                'bundle_type' => $bundleType->value,
                'pricing_mode' => $pricingMode->value,
                'discount_type' => $pricingMode === BundlePricingMode::SumMinusDiscount ? ($data['discount_type'] ?? null) : null,
                'discount_value' => $pricingMode === BundlePricingMode::SumMinusDiscount ? round(max(0.0, (float) ($data['discount_value'] ?? 0)), 2) : 0,
                'is_active' => $isActive,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
            $bundle->merchant_id = $merchantId;
            $bundle->save();

            $this->replaceStructure($merchantId, $bundle, $bundleType, $data, $componentUnitMap);

            return $this->show((int) $bundle->id);
        });
    }

    /**
     * Perbarui Paket / Combo, sinkronkan produk katalog, harga, cabang, serta struktur komponen.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data): ProductBundle
    {
        $merchantId = $this->requireMerchant();
        $userId = Auth::guard('merchant')->id() ?? Auth::id();

        try {
            return DB::transaction(function () use ($merchantId, $userId, $id, $data) {
                $bundle = ProductBundle::query()
                    ->where('merchant_id', $merchantId)
                    ->lockForUpdate()
                    ->findOrFail($id);

                $bundleType = array_key_exists('bundle_type', $data)
                    ? BundleType::from((string) $data['bundle_type'])
                    : $bundle->bundle_type;

                $pricingMode = array_key_exists('pricing_mode', $data)
                    ? BundlePricingMode::from((string) $data['pricing_mode'])
                    : $bundle->pricing_mode;

                $shouldReplaceStructure = array_key_exists('items', $data)
                    || array_key_exists('groups', $data)
                    || (array_key_exists('bundle_type', $data) && $bundleType !== $bundle->bundle_type);

                $componentUnitMap = [];
                if ($shouldReplaceStructure) {
                    $componentUnitMap = $this->validateAndResolveComponentUnits($merchantId, $bundleType, $data, (int) $bundle->product_id);
                }

                $mergedPricingData = [
                    'price' => array_key_exists('price', $data) ? $data['price'] : null,
                    'discount_type' => array_key_exists('discount_type', $data) ? $data['discount_type'] : $bundle->discount_type,
                    'discount_value' => array_key_exists('discount_value', $data) ? $data['discount_value'] : (float) $bundle->discount_value,
                ];
                if (array_key_exists('pricing_mode', $data) || array_key_exists('discount_type', $data) || array_key_exists('discount_value', $data)) {
                    $this->validatePricingConfig($pricingMode, $mergedPricingData);
                }

                // Sinkronkan master Product
                $productUpdate = [];
                foreach (['name', 'description', 'is_taxable', 'tax_id', 'tax_rate', 'is_active', 'category_ids'] as $field) {
                    if (array_key_exists($field, $data)) {
                        $productUpdate[$field] = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                    }
                }
                if ($productUpdate !== []) {
                    $this->productService->update((int) $bundle->product_id, $productUpdate);
                }

                // Sinkronkan default Variant (SKU) & default VariantUnit (default_price, barcode)
                $defaultVariant = ProductVariant::query()
                    ->where('merchant_id', $merchantId)
                    ->where('product_id', (int) $bundle->product_id)
                    ->orderByDesc('is_default')
                    ->orderBy('id')
                    ->first();

                if ($defaultVariant) {
                    if (array_key_exists('sku', $data) && trim((string) $data['sku']) !== (string) $defaultVariant->sku) {
                        $defaultVariant->sku = trim((string) $data['sku']);
                        $defaultVariant->updated_by = $userId;
                        $defaultVariant->save();
                    }

                    $defaultUnit = ProductVariantUnit::query()
                        ->where('merchant_id', $merchantId)
                        ->where('product_variant_id', (int) $defaultVariant->id)
                        ->orderByDesc('is_base')
                        ->orderBy('id')
                        ->first();

                    if ($defaultUnit) {
                        $unitChanged = false;
                        if (array_key_exists('price', $data) && $data['price'] !== null) {
                            $defaultUnit->default_price = round(max(0.0, (float) $data['price']), 2);
                            $unitChanged = true;
                        }
                        if (array_key_exists('barcode', $data)) {
                            $defaultUnit->barcode = $data['barcode'] !== null && trim((string) $data['barcode']) !== ''
                                ? trim((string) $data['barcode'])
                                : null;
                            $unitChanged = true;
                        }
                        if ($unitChanged) {
                            $defaultUnit->save();
                        }
                    }

                    // Sinkronkan ketersediaan cabang jika branch_ids dikirim
                    if (array_key_exists('branch_ids', $data)) {
                        $this->syncVariantBranches($merchantId, (int) $defaultVariant->id, $data['branch_ids'] ?? []);
                    }
                }

                $bundle->bundle_type = $bundleType;
                $bundle->pricing_mode = $pricingMode;
                $bundle->discount_type = $pricingMode === BundlePricingMode::SumMinusDiscount
                    ? ($mergedPricingData['discount_type'] ?: null)
                    : null;
                $bundle->discount_value = $pricingMode === BundlePricingMode::SumMinusDiscount
                    ? round(max(0.0, (float) ($mergedPricingData['discount_value'] ?? 0)), 2)
                    : 0;
                if (array_key_exists('is_active', $data)) {
                    $bundle->is_active = (bool) $data['is_active'];
                }
                $bundle->updated_by = $userId;
                $bundle->save();

                if ($shouldReplaceStructure) {
                    $this->replaceStructure($merchantId, $bundle, $bundleType, $data, $componentUnitMap);
                }

                return $this->show((int) $bundle->id);
            });
        } catch (UniqueConstraintViolationException $e) {
            $msg = strtolower($e->getMessage());
            if (str_contains($msg, 'sku')) {
                throw ValidationException::withMessages(['sku' => 'SKU sudah digunakan oleh produk atau paket lain.']);
            }
            if (str_contains($msg, 'barcode')) {
                throw ValidationException::withMessages(['barcode' => 'Barcode sudah digunakan oleh produk atau paket lain.']);
            }
            throw $e;
        }
    }

    public function delete(int $id): void
    {
        $merchantId = $this->requireMerchant();
        $userId = Auth::guard('merchant')->id() ?? Auth::id();

        DB::transaction(function () use ($merchantId, $userId, $id) {
            $bundle = ProductBundle::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            $productId = (int) $bundle->product_id;
            $bundle->is_active = false;
            $bundle->updated_by = $userId;
            $bundle->save();
            $bundle->delete();

            // Nonaktifkan & soft-delete produk katalog pendamping agar keluar dari POS & branch_active_products
            if (DB::table('products')->where('id', $productId)->where('merchant_id', $merchantId)->whereNull('deleted_at')->exists()) {
                $this->productService->delete($productId);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validatePricingConfig(BundlePricingMode $pricingMode, array $data): void
    {
        if ($pricingMode === BundlePricingMode::SumMinusDiscount) {
            $discType = $data['discount_type'] ?? null;
            $discValue = (float) ($data['discount_value'] ?? 0);
            if ($discType === 'percentage' && $discValue > 100) {
                throw ValidationException::withMessages([
                    'discount_value' => 'Diskon persentase paket maksimal 100%.',
                ]);
            }
        }
    }

    /**
     * Validasi seluruh komponen paket (milik merchant, aktif, tidak rekursif, batas min/max grup valid).
     *
     * @param  array<string, mixed>  $data
     * @return array<int, ProductVariantUnit>
     */
    private function validateAndResolveComponentUnits(
        int $merchantId,
        BundleType $bundleType,
        array $data,
        ?int $selfProductId = null,
    ): array {
        $requestedUnitIds = [];

        if ($bundleType === BundleType::Fixed) {
            $items = $data['items'] ?? [];
            if (! is_array($items) || count($items) < 1) {
                throw ValidationException::withMessages([
                    'items' => 'Paket Tetap wajib memiliki minimal 1 produk komponen.',
                ]);
            }
            foreach ($items as $item) {
                $requestedUnitIds[] = (int) ($item['product_variant_unit_id'] ?? 0);
            }
        } else {
            $groups = $data['groups'] ?? [];
            if (! is_array($groups) || count($groups) < 1) {
                throw ValidationException::withMessages([
                    'groups' => 'Paket Pilihan (Combo) wajib memiliki minimal 1 grup pilihan.',
                ]);
            }
            foreach ($groups as $gIdx => $group) {
                $minSelect = (int) ($group['min_select'] ?? 0);
                $maxSelect = (int) ($group['max_select'] ?? 1);
                $options = $group['options'] ?? [];
                if ($maxSelect < $minSelect) {
                    throw ValidationException::withMessages([
                        "groups.{$gIdx}.max_select" => 'Maksimal pilih tidak boleh lebih kecil dari minimal pilih.',
                    ]);
                }
                if (! is_array($options) || count($options) < 1) {
                    throw ValidationException::withMessages([
                        "groups.{$gIdx}.options" => 'Setiap grup pilihan wajib memiliki minimal 1 opsi produk.',
                    ]);
                }
                foreach ($options as $opt) {
                    $requestedUnitIds[] = (int) ($opt['product_variant_unit_id'] ?? 0);
                }
            }
        }

        $uniqueUnitIds = array_values(array_unique(array_filter($requestedUnitIds, fn (int $id) => $id > 0)));
        if (empty($uniqueUnitIds)) {
            throw ValidationException::withMessages([
                $bundleType === BundleType::Fixed ? 'items' : 'groups' => 'Produk komponen paket tidak valid.',
            ]);
        }

        $units = ProductVariantUnit::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereIn('id', $uniqueUnitIds)
            ->with(['variant:id,product_id,name,sku,is_active', 'variant.product:id,name,type,is_active'])
            ->get()
            ->keyBy('id');

        $componentProductIds = [];
        foreach ($uniqueUnitIds as $uid) {
            /** @var ProductVariantUnit|null $vu */
            $vu = $units->get($uid);
            if (! $vu || ! $vu->variant || ! $vu->variant->is_active || ! $vu->variant->product || ! $vu->variant->product->is_active) {
                throw ValidationException::withMessages([
                    $bundleType === BundleType::Fixed ? 'items' : 'groups' => 'Satu atau lebih produk komponen tidak ditemukan atau tidak aktif.',
                ]);
            }
            $compProductId = (int) $vu->variant->product_id;
            if ($selfProductId !== null && $compProductId === $selfProductId) {
                throw ValidationException::withMessages([
                    $bundleType === BundleType::Fixed ? 'items' : 'groups' => 'Paket tidak boleh berisi dirinya sendiri.',
                ]);
            }
            $componentProductIds[] = $compProductId;
        }

        // Anti-Rekursif: cegah paket berisi paket lain
        $nestedBundleExists = DB::table('product_bundles')
            ->where('merchant_id', $merchantId)
            ->whereIn('product_id', array_values(array_unique($componentProductIds)))
            ->whereNull('deleted_at')
            ->exists();

        if ($nestedBundleExists) {
            throw ValidationException::withMessages([
                $bundleType === BundleType::Fixed ? 'items' : 'groups' => 'Produk bertipe Paket/Combo tidak dapat dijadikan isi di dalam paket lain (anti-rekursif).',
            ]);
        }

        return $units->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, ProductVariantUnit>  $componentUnitMap
     */
    private function replaceStructure(
        int $merchantId,
        ProductBundle $bundle,
        BundleType $bundleType,
        array $data,
        array $componentUnitMap,
    ): void {
        ProductBundleItem::query()
            ->where('merchant_id', $merchantId)
            ->where('product_bundle_id', (int) $bundle->id)
            ->delete();

        ProductBundleGroup::query()
            ->where('merchant_id', $merchantId)
            ->where('product_bundle_id', (int) $bundle->id)
            ->delete();

        $now = now();

        if ($bundleType === BundleType::Fixed) {
            $rows = [];
            foreach (array_values($data['items'] ?? []) as $idx => $item) {
                $unitId = (int) $item['product_variant_unit_id'];
                /** @var ProductVariantUnit $vu */
                $vu = $componentUnitMap[$unitId];
                $rows[] = [
                    'merchant_id' => $merchantId,
                    'product_bundle_id' => (int) $bundle->id,
                    'product_bundle_group_id' => null,
                    'product_variant_id' => (int) $vu->product_variant_id,
                    'product_variant_unit_id' => (int) $vu->id,
                    'quantity' => round((float) $item['quantity'], 4),
                    'upcharge_amount' => 0,
                    'is_default' => true,
                    'sort_order' => isset($item['sort_order']) ? (int) $item['sort_order'] : $idx,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if (! empty($rows)) {
                ProductBundleItem::query()->insert($rows);
            }

            return;
        }

        $itemRows = [];
        foreach (array_values($data['groups'] ?? []) as $gIdx => $groupData) {
            $group = new ProductBundleGroup([
                'product_bundle_id' => (int) $bundle->id,
                'name' => trim((string) $groupData['name']),
                'min_select' => (int) $groupData['min_select'],
                'max_select' => (int) $groupData['max_select'],
                'sort_order' => isset($groupData['sort_order']) ? (int) $groupData['sort_order'] : $gIdx,
            ]);
            $group->merchant_id = $merchantId;
            $group->save();

            foreach (array_values($groupData['options'] ?? []) as $oIdx => $opt) {
                $unitId = (int) $opt['product_variant_unit_id'];
                /** @var ProductVariantUnit $vu */
                $vu = $componentUnitMap[$unitId];
                $itemRows[] = [
                    'merchant_id' => $merchantId,
                    'product_bundle_id' => (int) $bundle->id,
                    'product_bundle_group_id' => (int) $group->id,
                    'product_variant_id' => (int) $vu->product_variant_id,
                    'product_variant_unit_id' => (int) $vu->id,
                    'quantity' => round((float) $opt['quantity'], 4),
                    'upcharge_amount' => round(max(0.0, (float) ($opt['upcharge_amount'] ?? 0)), 2),
                    'is_default' => (bool) ($opt['is_default'] ?? false),
                    'sort_order' => isset($opt['sort_order']) ? (int) $opt['sort_order'] : $oIdx,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if (! empty($itemRows)) {
            ProductBundleItem::query()->insert($itemRows);
        }
    }

    /**
     * @param  array<int, int|string>  $branchIds
     */
    private function syncVariantBranches(int $merchantId, int $variantId, array $branchIds): void
    {
        $desiredIds = array_values(array_unique(array_filter(array_map('intval', $branchIds), fn (int $id) => $id > 0)));

        $existingBranchIds = DB::table('branch_product_overrides')
            ->where('merchant_id', $merchantId)
            ->where('product_variant_id', $variantId)
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $removedBranchIds = array_values(array_diff($existingBranchIds, $desiredIds));
        if (! empty($removedBranchIds)) {
            DB::table('branch_product_overrides')
                ->where('merchant_id', $merchantId)
                ->where('product_variant_id', $variantId)
                ->whereIn('branch_id', $removedBranchIds)
                ->delete();

            foreach ($removedBranchIds as $bId) {
                $this->assortmentService->removeOverride($bId, $variantId);
            }
        }

        if (! empty($desiredIds)) {
            $overrides = array_map(
                static fn (int $bId): array => ['branch_id' => $bId, 'override_type' => 'include'],
                $desiredIds,
            );
            $this->assortmentService->applyProductBranchOverrides([$variantId], $overrides);
        }
    }

    private function resolveBundleBaseUnitId(int $merchantId, ?int $requestedUnitId): int
    {
        if ($requestedUnitId !== null && $requestedUnitId > 0) {
            return $requestedUnitId;
        }

        $unit = DB::table('units')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('merchant_id')->orWhere('merchant_id', $merchantId))
            ->orderByRaw("CASE WHEN LOWER(name) IN ('paket', 'pack', 'set') THEN 0 WHEN LOWER(name) = 'pcs' THEN 1 ELSE 2 END")
            ->orderBy('id')
            ->first(['id']);

        if (! $unit) {
            throw ValidationException::withMessages([
                'base_unit_id' => 'Belum ada satuan produk aktif. Buat satuan terlebih dahulu di menu Satuan.',
            ]);
        }

        return (int) $unit->id;
    }

    /**
     * @param  Collection<int, ProductBundle>  $bundles
     */
    private function attachBranchIds(int $merchantId, $bundles): void
    {
        if ($bundles->isEmpty() || ! Schema::hasTable('branch_active_products')) {
            return;
        }

        $variantToBundleIds = [];
        foreach ($bundles as $bundle) {
            $variant = $bundle->product?->variants?->firstWhere('is_default', true) ?? $bundle->product?->variants?->first();
            if ($variant) {
                $variantToBundleIds[(int) $variant->id][] = (int) $bundle->id;
            }
        }

        if (empty($variantToBundleIds)) {
            return;
        }

        $activeRows = DB::table('branch_active_products')
            ->where('merchant_id', $merchantId)
            ->whereIn('product_variant_id', array_keys($variantToBundleIds))
            ->get(['product_variant_id', 'branch_id']);

        $branchesByVariant = [];
        foreach ($activeRows as $row) {
            $branchesByVariant[(int) $row->product_variant_id][] = (int) $row->branch_id;
        }

        foreach ($bundles as $bundle) {
            $variant = $bundle->product?->variants?->firstWhere('is_default', true) ?? $bundle->product?->variants?->first();
            $vId = $variant ? (int) $variant->id : 0;
            $bundle->setAttribute('resolved_branch_ids', array_values(array_unique($branchesByVariant[$vId] ?? [])));
        }
    }

    /**
     * @return array<int, string>
     */
    private function detailRelations(): array
    {
        return [
            'product',
            'product.categories:id,name',
            'product.variants' => fn ($q) => $q->orderByDesc('is_default')->orderBy('id'),
            'product.variants.units' => fn ($q) => $q->where('is_active', true)->orderByDesc('is_base')->orderBy('id'),
            'product.variants.units.unit:id,name,code',
            'fixedItems.variant:id,product_id,name,sku',
            'fixedItems.variant.product:id,name,track_stock',
            'fixedItems.variantUnit:id,product_variant_id,unit_id,conversion_value,default_price',
            'fixedItems.variantUnit.unit:id,name,code',
            'groups.items.variant:id,product_id,name,sku',
            'groups.items.variant.product:id,name,track_stock',
            'groups.items.variantUnit:id,product_variant_id,unit_id,conversion_value,default_price',
            'groups.items.variantUnit.unit:id,name,code',
        ];
    }

    private function requireMerchant(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return (int) $merchantId;
    }
}
