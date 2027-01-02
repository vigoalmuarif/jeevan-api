<?php

declare(strict_types=1);

namespace Modules\Product\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\Tax;
use Modules\Core\Support\DataTableConfig;
use Modules\Core\Support\ServerSideTable;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductImage;
use Modules\Product\Models\ProductVariant;
use Spatie\QueryBuilder\AllowedFilter;

class ProductService
{
    public function __construct(protected AssortmentService $assortmentService) {}

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();
        $query = $this->listQuery($merchantId);
        $config = new DataTableConfig(
            allowedFilters: [
                AllowedFilter::exact('type'),
                AllowedFilter::exact('is_active'),
                AllowedFilter::exact('can_be_sold'),
                AllowedFilter::exact('brand_id'),
                AllowedFilter::exact('track_stock'),
            ],
            allowedSorts: ['name', 'created_at', 'type'],
            searchableColumns: ['name', 'slug', 'description'],
            defaultSort: 'name',
        );

        return ServerSideTable::paginate($query, $config, $request);
    }

    public function find(int $id): Product
    {
        $merchantId = $this->requireMerchant();
        $product = $this->detailQuery($merchantId)->findOrFail($id);
        if ($this->hasTable('product_modifier_groups')) {
            $product->load(['modifierGroups.options']);
        }

        $lockReason = $this->resolveTypeChangeLockReason((int) $product->id, $merchantId);
        $product->setAttribute('can_change_type', $lockReason === null);
        $product->setAttribute('type_lock_reason', $lockReason);

        $variantIds = $product->variants->pluck('id')->map(fn ($vid) => (int) $vid)->all();
        $conversionLockReason = app(ProductVariantUnitService::class)->resolveConversionLockReason($merchantId, $variantIds);
        $product->setAttribute('can_edit_unit_conversion', $conversionLockReason === null);
        $product->setAttribute('unit_conversion_lock_reason', $conversionLockReason);

        return $product;
    }

    /**
     * Cek apakah jenis produk (`type`) masih aman diubah.
     * Mengembalikan null jika belum pernah dipakai (aman diubah), atau pesan alasan penguncian.
     */
    public function resolveTypeChangeLockReason(int $productId, int $merchantId): ?string
    {
        $variantIds = DB::table('product_variants')
            ->where('merchant_id', $merchantId)
            ->where('product_id', $productId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $unitIds = empty($variantIds)
            ? []
            : DB::table('product_variant_units')
                ->where('merchant_id', $merchantId)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

        // 1. Mutasi stok atau saldo fisik gudang != 0
        if (! empty($variantIds)) {
            if ($this->hasTable('stock_mutations')) {
                $hasMutations = DB::table('stock_mutations')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('product_variant_id', $variantIds)
                    ->exists();
                if ($hasMutations) {
                    return 'Jenis produk tidak dapat diubah karena sudah memiliki riwayat mutasi stok.';
                }
            }

            if ($this->hasTable('warehouse_stocks')) {
                $hasStock = DB::table('warehouse_stocks')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('product_variant_id', $variantIds)
                    ->where('quantity', '<>', 0)
                    ->exists();
                if ($hasStock) {
                    return 'Jenis produk tidak dapat diubah karena masih memiliki saldo stok di gudang.';
                }
            }
        }

        // 2. Resep / BOM (sebagai menu jadi maupun bahan baku di resep / modifier)
        if (! empty($variantIds) && $this->hasTable('product_recipes')) {
            $hasRecipe = DB::table('product_recipes')
                ->where('merchant_id', $merchantId)
                ->whereIn('product_variant_id', $variantIds)
                ->whereNull('deleted_at')
                ->exists();
            if ($hasRecipe) {
                return 'Jenis produk tidak dapat diubah karena sudah memiliki resep.';
            }
        }

        if (! empty($unitIds) && $this->hasTable('product_recipe_items')) {
            $usedAsIngredient = DB::table('product_recipe_items')
                ->where('merchant_id', $merchantId)
                ->whereIn('ingredient_variant_unit_id', $unitIds)
                ->exists();
            if ($usedAsIngredient) {
                return 'Jenis produk tidak dapat diubah karena sudah digunakan sebagai bahan baku pada resep.';
            }
        }

        if (! empty($unitIds) && $this->hasTable('modifier_option_recipes')) {
            $usedInModifierRecipe = DB::table('modifier_option_recipes')
                ->where('merchant_id', $merchantId)
                ->whereIn('ingredient_variant_unit_id', $unitIds)
                ->exists();
            if ($usedInModifierRecipe) {
                return 'Jenis produk tidak dapat diubah karena sudah digunakan pada resep modifier.';
            }
        }

        // 3. Paket / Bundle
        if ($this->hasTable('product_bundles')) {
            $isBundle = DB::table('product_bundles')
                ->where('merchant_id', $merchantId)
                ->where('product_id', $productId)
                ->whereNull('deleted_at')
                ->exists();
            if ($isBundle) {
                return 'Jenis produk tidak dapat diubah karena terdaftar sebagai paket/combo.';
            }
        }

        if (! empty($variantIds) && $this->hasTable('product_bundle_items')) {
            $inBundle = DB::table('product_bundle_items')
                ->where('merchant_id', $merchantId)
                ->whereIn('product_variant_id', $variantIds)
                ->exists();
            if ($inBundle) {
                return 'Jenis produk tidak dapat diubah karena sudah menjadi komponen paket/combo.';
            }
        }

        // 4. Transaksi Penjualan / POS
        if (! empty($variantIds) && $this->hasTable('sales_transaction_items')) {
            $hasSales = DB::table('sales_transaction_items')
                ->where('merchant_id', $merchantId)
                ->whereIn('product_variant_id', $variantIds)
                ->exists();
            if ($hasSales) {
                return 'Jenis produk tidak dapat diubah karena sudah tercatat pada transaksi penjualan.';
            }
        }

        if (! empty($variantIds) && $this->hasTable('sales_transaction_item_components')) {
            $hasBundleSales = DB::table('sales_transaction_item_components')
                ->where('merchant_id', $merchantId)
                ->whereIn('product_variant_id', $variantIds)
                ->exists();
            if ($hasBundleSales) {
                return 'Jenis produk tidak dapat diubah karena sudah tercatat pada transaksi paket penjualan.';
            }
        }

        // 5. Dokumen Pembelian (PO, GR, PR)
        if (! empty($variantIds)) {
            foreach (['purchase_order_items', 'goods_receipt_items', 'purchase_request_items'] as $purchaseTable) {
                if ($this->hasTable($purchaseTable)) {
                    $hasPurchase = DB::table($purchaseTable)
                        ->where('merchant_id', $merchantId)
                        ->whereIn('product_variant_id', $variantIds)
                        ->exists();
                    if ($hasPurchase) {
                        return 'Jenis produk tidak dapat diubah karena sudah tercatat pada dokumen pembelian.';
                    }
                }
            }

            // 6. Dokumen Inventori lain (Adjustment, Transfer, Opname, Stock Request)
            foreach (['stock_adjustment_items', 'stock_transfer_items', 'stock_opname_items', 'stock_request_items'] as $invTable) {
                if ($this->hasTable($invTable)) {
                    $hasInvDoc = DB::table($invTable)
                        ->where('merchant_id', $merchantId)
                        ->whereIn('product_variant_id', $variantIds)
                        ->exists();
                    if ($hasInvDoc) {
                        return 'Jenis produk tidak dapat diubah karena sudah tercatat pada dokumen inventori.';
                    }
                }
            }
        }

        return null;
    }

    public function create(array $data): Product
    {
        $merchantId = $this->requireMerchant();
        $storedImagePaths = [];

        try {
            return $this->runWithSlugRetry(function (?string $forcedSlug) use ($data, $merchantId, &$storedImagePaths): Product {
                return DB::transaction(function () use ($data, $merchantId, &$storedImagePaths, $forcedSlug): Product {
                    $product = new Product;
                    $product->fill($this->productAttributes($data, true));
                    $product->merchant_id = $merchantId;
                    $this->assertMasterReferences($data, $merchantId);
                    $product->slug = $forcedSlug ?? $this->uniqueSlug($data['name'], $merchantId);
                    $product->created_by = auth()->guard('merchant')->id();
                    $product->updated_by = auth()->guard('merchant')->id();
                    $product->save();

                    $this->syncCategories($product, $data['category_ids'] ?? []);
                    $this->syncSuppliers($product, $data['supplier_ids'] ?? [], $merchantId);
                    if (array_key_exists('modifier_group_ids', $data)) {
                        $this->syncModifierGroups($product, $data['modifier_group_ids'] ?? [], $merchantId);
                    }
                    $variantRows = $data['variants'] ?? [[
                        'sku' => $data['sku'],
                        'base_unit_id' => $data['base_unit_id'],
                        'barcode' => $data['barcode'] ?? null,
                        'cost' => $data['cost'] ?? 0,
                        'default_price' => $data['default_price'] ?? 0,
                        'additional_units' => [],
                    ]];

                    $defaultIndex = collect($variantRows)->search(fn (array $variant) => (bool) ($variant['is_default'] ?? false));
                    if ($defaultIndex === false) {
                        $defaultIndex = 0;
                    }
                    $sharedUnits = $this->sharedUnitsFromVariant($variantRows[$defaultIndex]);
                    $this->assertSharedUnitsMatch($variantRows, $sharedUnits);
                    $this->assertUnits(array_column($sharedUnits, 'unit_id'), $merchantId);
                    $this->storeProductUnitConversions($product, $sharedUnits, $merchantId);

                    $createdVariantIds = [];
                    foreach ($variantRows as $index => $variantData) {
                        $variant = ProductVariant::query()->create([
                            'merchant_id' => $merchantId,
                            'product_id' => $product->id,
                            'sku' => $variantData['sku'],
                            'name' => $variantData['name'] ?? null,
                            'is_default' => $index === $defaultIndex,
                            'is_active' => true,
                            'created_by' => auth()->guard('merchant')->id(),
                            'updated_by' => auth()->guard('merchant')->id(),
                        ]);
                        $createdVariantIds[] = $variant->id;

                        $units = $this->variantUnitsWithSharedConversions($variantData, $sharedUnits);
                        $this->createVariantUnits($variant, $units, $merchantId);
                        $this->storeVariantImages($variant, $variantData['images'] ?? [], $merchantId, $storedImagePaths);
                    }

                    $this->storeImages($product, $data['images'] ?? [], $merchantId, $storedImagePaths);

                    if ($product->can_be_sold && ! empty($data['branch_overrides'])) {
                        $this->assortmentService->applyProductBranchOverrides($createdVariantIds, $data['branch_overrides']);
                    }

                    return $this->find($product->id);
                });
            }, $data['name'], $merchantId);
        } catch (UniqueConstraintViolationException $exception) {
            Storage::disk('public')->delete($storedImagePaths);
            $this->rethrowTranslatedUniqueViolation($exception);
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($storedImagePaths);
            throw $exception;
        }
    }

    public function update(int $id, array $data): Product
    {
        $merchantId = $this->requireMerchant();
        $storedImagePaths = [];

        try {
            return $this->runWithSlugRetry(function (?string $forcedSlug) use ($id, $data, $merchantId, &$storedImagePaths): Product {
                return DB::transaction(function () use ($id, $data, $merchantId, &$storedImagePaths, $forcedSlug): Product {
                    $product = Product::query()->where('merchant_id', $merchantId)->lockForUpdate()->findOrFail($id);
                    $typeChanged = array_key_exists('type', $data) && $data['type'] !== $product->type;
                    if ($typeChanged) {
                        $lockReason = $this->resolveTypeChangeLockReason((int) $product->id, $merchantId);
                        if ($lockReason !== null) {
                            throw ValidationException::withMessages([
                                'type' => $lockReason,
                            ]);
                        }
                    }
                    $oldName = $product->name;
                    $this->assertMasterReferences($data, $merchantId);
                    $product->fill($this->productAttributes($data, false));
                    if ($typeChanged) {
                        $product->type = $data['type'];
                        if ($data['type'] === 'service') {
                            $product->track_stock = false;
                        }
                    }
                    if ($forcedSlug !== null) {
                        $product->slug = $forcedSlug;
                    } elseif (isset($data['name']) && $data['name'] !== $oldName) {
                        $product->slug = $this->uniqueSlug($data['name'], $merchantId, $product->id);
                    }
                    $product->updated_by = auth()->guard('merchant')->id();
                    $product->save();

                    if (array_key_exists('category_ids', $data)) {
                        $this->syncCategories($product, $data['category_ids']);
                    }
                    if ($typeChanged && $product->type === 'service') {
                        $this->syncSuppliers($product, [], $merchantId);
                    } elseif (array_key_exists('supplier_ids', $data)) {
                        $this->syncSuppliers($product, $data['supplier_ids'], $merchantId);
                    }
                    if ($typeChanged || array_key_exists('is_active', $data) || array_key_exists('can_be_sold', $data)) {
                        $this->assortmentService->refreshVariants($product->variants()->pluck('id')->all());
                    }

                    $this->syncImages($product, $data, $merchantId, $storedImagePaths);

                    return $this->find($product->id);
                });
            }, $data['name'] ?? 'product', $merchantId);
        } catch (UniqueConstraintViolationException $exception) {
            Storage::disk('public')->delete($storedImagePaths);
            $this->rethrowTranslatedUniqueViolation($exception);
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($storedImagePaths);
            throw $exception;
        }
    }

    public function delete(int $id): void
    {
        $merchantId = $this->requireMerchant();
        DB::transaction(function () use ($id, $merchantId) {
            $product = Product::query()->where('merchant_id', $merchantId)->lockForUpdate()->findOrFail($id);
            $product->is_active = false;
            $product->updated_by = auth()->guard('merchant')->id();
            $variantIds = DB::table('product_variants')
                ->where('merchant_id', $merchantId)
                ->where('product_id', $product->id)
                ->pluck('id')
                ->all();
            $product->save();
            $deletedAt = now();
            if ($variantIds !== []) {
                DB::table('product_variant_units')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('product_variant_id', $variantIds)
                    ->whereNull('deleted_at')
                    ->update(['deleted_at' => $deletedAt, 'updated_at' => $deletedAt]);
                DB::table('product_variants')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('id', $variantIds)
                    ->whereNull('deleted_at')
                    ->update(['deleted_at' => $deletedAt, 'updated_at' => $deletedAt]);
            }
            $product->delete();
            $this->assortmentService->refreshVariants($variantIds);
        });
    }

    public function addVariant(int $productId, array $data): Product
    {
        $merchantId = $this->requireMerchant();
        $storedImagePaths = [];

        try {
            DB::transaction(function () use ($productId, $data, $merchantId, &$storedImagePaths) {
                $product = Product::query()->where('merchant_id', $merchantId)->lockForUpdate()->findOrFail($productId);
                $submittedUnitIds = [
                    (int) $data['base_unit_id'],
                    ...array_map(static fn (array $unit): int => (int) $unit['unit_id'], $data['additional_units'] ?? []),
                ];
                $this->assertUnits($submittedUnitIds, $merchantId);
                $sharedUnits = $product->unitConversions()->get()->keyBy('unit_id');
                $this->assertVariantMatchesSharedUnits($data, $sharedUnits);

                $variant = ProductVariant::query()->create([
                    'merchant_id' => $merchantId,
                    'product_id' => $product->id,
                    'sku' => $data['sku'],
                    'name' => $data['name'] ?? null,
                    'is_default' => false,
                    'is_active' => true,
                    'created_by' => auth()->guard('merchant')->id(),
                    'updated_by' => auth()->guard('merchant')->id(),
                ]);
                $units = $this->variantUnitsWithSharedConversions($data, $sharedUnits->values()->all());
                $this->createVariantUnits($variant, $units, $merchantId);
                $this->storeVariantImages($variant, $data['images'] ?? [], $merchantId, $storedImagePaths);
            });
        } catch (UniqueConstraintViolationException $exception) {
            Storage::disk('public')->delete($storedImagePaths);
            $this->rethrowTranslatedUniqueViolation($exception);
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($storedImagePaths);
            throw $exception;
        }

        return $this->find($productId);
    }

    public function setVariantActive(int $productId, int $variantId, bool $active): Product
    {
        $merchantId = $this->requireMerchant();
        DB::transaction(function () use ($productId, $variantId, $active, $merchantId): void {
            $product = Product::query()->where('merchant_id', $merchantId)->lockForUpdate()->findOrFail($productId);
            $variant = ProductVariant::query()
                ->where('merchant_id', $merchantId)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->findOrFail($variantId);

            $replacement = null;
            if (! $active && $variant->is_default) {
                $replacement = ProductVariant::query()
                    ->where('merchant_id', $merchantId)
                    ->where('product_id', $product->id)
                    ->where('id', '<>', $variant->id)
                    ->where('is_active', true)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();
                if (! $replacement) {
                    throw ValidationException::withMessages(['variant' => 'Varian default terakhir tidak dapat dinonaktifkan.']);
                }
                $variant->is_default = false;
            }
            $variant->is_active = $active;
            $variant->updated_by = auth()->guard('merchant')->id();
            $variant->save();
            if ($replacement) {
                $replacement->is_default = true;
                $replacement->updated_by = auth()->guard('merchant')->id();
                $replacement->save();
            }
            $this->assortmentService->refreshVariants([$variant->id]);
        });

        return $this->find($productId);
    }

    public function updateVariant(int $productId, int $variantId, array $data): Product
    {
        $merchantId = $this->requireMerchant();
        $storedImagePaths = [];
        try {
            DB::transaction(function () use ($productId, $variantId, $merchantId, $data, &$storedImagePaths): void {
                $product = Product::query()->where('merchant_id', $merchantId)->lockForUpdate()->findOrFail($productId);
                $variant = ProductVariant::query()
                    ->where('merchant_id', $merchantId)
                    ->where('product_id', $product->id)
                    ->lockForUpdate()
                    ->findOrFail($variantId);
                $active = $data['is_active'] ?? $variant->is_active;

                $replacement = null;
                if (! $active && $variant->is_default) {
                    $replacement = ProductVariant::query()
                        ->where('merchant_id', $merchantId)
                        ->where('product_id', $product->id)
                        ->where('id', '<>', $variant->id)
                        ->where('is_active', true)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first();
                    if (! $replacement) {
                        throw ValidationException::withMessages(['is_active' => 'Varian default terakhir tidak dapat dinonaktifkan.']);
                    }
                    $variant->is_default = false;
                }
                $variant->fill(array_intersect_key($data, array_flip(['sku', 'name', 'is_active'])));
                $variant->updated_by = auth()->guard('merchant')->id();
                $variant->save();
                $this->syncVariantImages($variant, $data, $merchantId, $storedImagePaths);
                if ($replacement) {
                    $replacement->is_default = true;
                    $replacement->updated_by = auth()->guard('merchant')->id();
                    $replacement->save();
                }
                $this->assortmentService->refreshVariants([$variant->id]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            Storage::disk('public')->delete($storedImagePaths);
            $this->rethrowTranslatedUniqueViolation($exception);
        } catch (UniqueConstraintViolationException $exception) {
            Storage::disk('public')->delete($storedImagePaths);
            $this->rethrowTranslatedUniqueViolation($exception);
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($storedImagePaths);
            throw $exception;
        }

        return $this->find($productId);
    }

    private function listQuery(int $merchantId): Builder
    {
        $with = [
            'brand:id,name',
            'categories:id,name',
            'suppliers:id,code,name,contact_person,phone,email,address',
            'variants' => fn ($query) => $query->orderByDesc('is_default')->orderBy('id'),
            'variants.units.unit:id,name,code',
        ];

        if (Schema::hasTable('taxes') && Schema::hasColumn('products', 'tax_id')) {
            $with[] = 'tax:id,code,name,rate,type,scope,is_active';
        }

        return Product::query()->where('merchant_id', $merchantId)->with($with);
    }

    private function detailQuery(int $merchantId): Builder
    {
        $with = [
            'brand:id,name',
            'categories:id,name',
            'suppliers:id,code,name,contact_person,phone,email,address',
            'images',
            'unitConversions.unit:id,name,code',
            'variants' => fn ($query) => $query->orderByDesc('is_default')->orderBy('id'),
            'variants.images',
            'variants.units.unit:id,name,code',
            'variants.units.prices' => fn ($query) => $query->where('is_active', true)->orderBy('min_qty'),
        ];

        if (Schema::hasTable('taxes') && Schema::hasColumn('products', 'tax_id')) {
            $with[] = 'tax:id,code,name,rate,type,scope,is_active';
        }

        return Product::query()->where('merchant_id', $merchantId)->with($with);
    }

    private function productAttributes(array $data, bool $isCreate = true): array
    {
        $hasTaxIdColumn = Schema::hasColumn('products', 'tax_id');

        $keys = $isCreate
            ? ['type', 'name', 'description', 'brand_id', 'track_stock', 'can_be_sold', 'can_be_purchased', 'is_taxable', 'tax_rate', 'min_stock', 'weight', 'is_active']
            : ['name', 'description', 'brand_id', 'track_stock', 'can_be_sold', 'can_be_purchased', 'is_taxable', 'tax_rate', 'min_stock', 'weight', 'is_active'];

        if ($hasTaxIdColumn) {
            $keys[] = 'tax_id';
        }
        if (Schema::hasColumn('products', 'send_to_kitchen')) {
            $keys[] = 'send_to_kitchen';
        }

        $attributes = array_intersect_key($data, array_flip($keys));
        if ($isCreate && ($data['type'] ?? null) === 'service' && ! array_key_exists('track_stock', $data)) {
            $attributes['track_stock'] = false;
        }

        if (array_key_exists('is_taxable', $attributes) && ! $attributes['is_taxable']) {
            $attributes['tax_rate'] = null;
            if ($hasTaxIdColumn) {
                $attributes['tax_id'] = null;
            }

            return $attributes;
        }

        if ($hasTaxIdColumn && array_key_exists('tax_id', $attributes)) {
            if ($attributes['tax_id'] !== null && $attributes['tax_id'] !== '' && Schema::hasTable('taxes')) {
                $merchantId = MerchantContext::id();
                $tax = Tax::query()
                    ->where('merchant_id', $merchantId)
                    ->where('is_active', true)
                    ->find((int) $attributes['tax_id']);

                if (! $tax) {
                    throw ValidationException::withMessages([
                        'tax_id' => 'Master pajak tidak ditemukan atau tidak aktif.',
                    ]);
                }

                $attributes['tax_id'] = (int) $tax->id;
                $attributes['tax_rate'] = (float) $tax->rate;
                if (! array_key_exists('is_taxable', $attributes)) {
                    $attributes['is_taxable'] = (float) $tax->rate > 0;
                }
            } else {
                $attributes['tax_id'] = null;
            }
        }

        return $attributes;
    }

    private function syncImages(Product $product, array $data, int $merchantId, array &$storedPaths): void
    {
        $files = $data['images'] ?? [];
        $removeIds = collect($data['remove_image_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values();
        $existing = ProductImage::query()->where('merchant_id', $merchantId)->where('product_id', $product->id);
        $existingCount = (clone $existing)->count();

        if ($removeIds->isNotEmpty()) {
            $removable = (clone $existing)->whereIn('id', $removeIds)->get();
            if ($removable->count() !== $removeIds->count()) {
                throw ValidationException::withMessages(['remove_image_ids' => 'Satu atau lebih gambar tidak tersedia untuk produk ini.']);
            }
        } else {
            $removable = collect();
        }

        if ($existingCount - $removable->count() + count($files) > 5) {
            throw ValidationException::withMessages(['images' => 'Satu produk maksimal memiliki lima gambar. Hapus gambar lama sebelum menambah yang baru.']);
        }

        if ($removable->isNotEmpty()) {
            $pathsToDelete = $removable->pluck('path')->all();
            ProductImage::query()->where('merchant_id', $merchantId)->where('product_id', $product->id)
                ->whereIn('id', $removeIds)->delete();
            DB::afterCommit(fn () => Storage::disk('public')->delete($pathsToDelete));
        }

        $this->storeImages($product, $files, $merchantId, $storedPaths, $existingCount - $removable->count());
    }

    private function storeImages(Product $product, array $files, int $merchantId, array &$storedPaths, int $sortOrderOffset = 0): void
    {
        foreach (array_values($files) as $index => $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $path = $file->storePublicly("merchants/{$merchantId}/products/{$product->id}", 'public');
            if (! $path) {
                throw new \RuntimeException('Gambar produk gagal disimpan.');
            }
            $storedPaths[] = $path;

            $product->images()->create([
                'merchant_id' => $merchantId,
                'path' => $path,
                'original_name' => Str::limit($file->getClientOriginalName(), 255, ''),
                'sort_order' => $sortOrderOffset + $index,
            ]);
        }
    }

    private function syncVariantImages(ProductVariant $variant, array $data, int $merchantId, array &$storedPaths): void
    {
        $files = $data['images'] ?? [];
        $removeIds = collect($data['remove_image_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values();
        $query = $variant->images()->where('merchant_id', $merchantId);
        $existingCount = (clone $query)->count();
        $removable = $removeIds->isEmpty() ? collect() : (clone $query)->whereIn('id', $removeIds)->get();
        if ($removable->count() !== $removeIds->count()) {
            throw ValidationException::withMessages(['remove_image_ids' => 'Gambar tidak tersedia untuk varian ini.']);
        }
        if ($existingCount - $removable->count() + count($files) > 5) {
            throw ValidationException::withMessages(['images' => 'Satu varian maksimal memiliki lima gambar.']);
        }
        if ($removable->isNotEmpty()) {
            $paths = $removable->pluck('path')->all();
            $variant->images()->where('merchant_id', $merchantId)->whereIn('id', $removeIds)->delete();
            DB::afterCommit(fn () => Storage::disk('public')->delete($paths));
        }
        $this->storeVariantImages($variant, $files, $merchantId, $storedPaths, $existingCount - $removable->count());
    }

    private function storeVariantImages(ProductVariant $variant, array $files, int $merchantId, array &$storedPaths, int $sortOrderOffset = 0): void
    {
        foreach (array_values($files) as $index => $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }
            $path = $file->storePublicly("merchants/{$merchantId}/products/{$variant->product_id}/variants/{$variant->id}", 'public');
            if (! $path) {
                throw new \RuntimeException('Gambar varian gagal disimpan.');
            }
            $storedPaths[] = $path;
            $variant->images()->create([
                'merchant_id' => $merchantId,
                'path' => $path,
                'original_name' => Str::limit($file->getClientOriginalName(), 255, ''),
                'sort_order' => $sortOrderOffset + $index,
            ]);
        }
    }

    private function syncCategories(Product $product, array $categoryIds): void
    {
        $pivot = [];
        foreach (array_values(array_unique($categoryIds)) as $index => $id) {
            $pivot[$id] = ['is_primary' => $index === 0];
        }
        $product->categories()->sync($pivot);
    }

    private function syncSuppliers(Product $product, array $supplierIds, int $merchantId): void
    {
        $pivot = [];
        foreach (array_unique(array_map('intval', $supplierIds)) as $supplierId) {
            $pivot[$supplierId] = ['merchant_id' => $merchantId];
        }
        $product->suppliers()->sync($pivot);
    }

    private function syncModifierGroups(Product $product, array $modifierGroupIds, int $merchantId): void
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map('intval', $modifierGroupIds), static fn (int $id): bool => $id > 0)));
        if ($uniqueIds === []) {
            return;
        }
        if (! $this->hasTable('modifier_groups') || ! $this->hasTable('product_modifier_groups')) {
            return;
        }

        $validCount = DB::table('modifier_groups')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereIn('id', $uniqueIds)
            ->count();

        if ($validCount !== count($uniqueIds)) {
            throw ValidationException::withMessages([
                'modifier_group_ids' => 'Satu atau lebih grup modifier tidak aktif atau bukan milik merchant ini.',
            ]);
        }

        $syncData = [];
        foreach ($uniqueIds as $index => $groupId) {
            $syncData[$groupId] = [
                'merchant_id' => $merchantId,
                'sort_order' => $index,
            ];
        }

        $product->modifierGroups()->sync($syncData);
    }

    private function assertMasterReferences(array $data, int $merchantId): void
    {
        if (! empty($data['brand_id'])) {
            $brandExists = DB::table('brands')->where('id', $data['brand_id'])->where('is_active', true)->whereNull('deleted_at')
                ->where(fn ($query) => $query->whereNull('merchant_id')->orWhere('merchant_id', $merchantId))->exists();
            if (! $brandExists) {
                throw ValidationException::withMessages(['brand_id' => 'Merek tidak aktif atau bukan milik merchant ini.']);
            }
        }

        $uniqueCategoryIds = array_values(array_unique(array_filter(array_map('intval', $data['category_ids'] ?? []), static fn (int $id): bool => $id > 0)));
        if ($uniqueCategoryIds !== []) {
            $validCategoryCount = DB::table('categories')
                ->whereIn('id', $uniqueCategoryIds)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->where(fn ($query) => $query->whereNull('merchant_id')->orWhere('merchant_id', $merchantId))
                ->count();
            if ($validCategoryCount !== count($uniqueCategoryIds)) {
                throw ValidationException::withMessages(['category_ids' => 'Kategori tidak aktif atau bukan milik merchant ini.']);
            }
        }
    }

    private function createVariantUnits(ProductVariant $variant, array $units, int $merchantId): void
    {
        if ($units === []) {
            return;
        }

        $now = now();
        $rows = array_map(static fn (array $unitData): array => [
            'merchant_id' => $merchantId,
            'product_variant_id' => $variant->id,
            'unit_id' => $unitData['unit_id'],
            'conversion_value' => $unitData['conversion_value'] ?? 1,
            'is_base' => (bool) $unitData['is_base'],
            'barcode' => $unitData['barcode'] ?? null,
            'cost' => $unitData['cost'] ?? 0,
            'default_price' => $unitData['default_price'] ?? 0,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], $units);

        DB::table('product_variant_units')->insert($rows);
    }

    private function sharedUnitsFromVariant(array $variant): array
    {
        return [
            [
                'unit_id' => (int) $variant['base_unit_id'],
                'conversion_value' => 1,
                'is_base' => true,
            ],
            ...array_map(
                static fn (array $unit): array => [
                    'unit_id' => (int) $unit['unit_id'],
                    'conversion_value' => $unit['conversion_value'],
                    'is_base' => false,
                ],
                $variant['additional_units'] ?? [],
            ),
        ];
    }

    private function assertSharedUnitsMatch(array $variants, array $sharedUnits): void
    {
        $sharedIds = collect($sharedUnits)->pluck('unit_id')->sort()->values();
        foreach ($variants as $index => $variant) {
            $variantIds = collect($this->sharedUnitsFromVariant($variant))->pluck('unit_id')->sort()->values();
            if ($variantIds->all() !== $sharedIds->all()) {
                throw ValidationException::withMessages([
                    "variants.{$index}.base_unit_id" => 'Semua varian harus menggunakan satuan yang sama. Atur satuan konversi pada varian default produk.',
                ]);
            }
        }
    }

    private function assertVariantMatchesSharedUnits(array $variant, $sharedUnits): void
    {
        $submittedIds = collect($this->sharedUnitsFromVariant($variant))->pluck('unit_id')->sort()->values();
        $sharedIds = $sharedUnits->keys()->map(fn ($id) => (int) $id)->sort()->values();
        if ($submittedIds->all() !== $sharedIds->all()) {
            throw ValidationException::withMessages([
                'additional_units' => 'Varian baru harus menggunakan satuan konversi yang sudah ditetapkan pada produk.',
            ]);
        }
    }

    private function storeProductUnitConversions(Product $product, array $sharedUnits, int $merchantId): void
    {
        if ($sharedUnits === []) {
            return;
        }

        $now = now();
        $rows = array_map(static fn (array $unit): array => [
            'merchant_id' => $merchantId,
            'product_id' => $product->id,
            'unit_id' => $unit['unit_id'],
            'conversion_value' => $unit['conversion_value'],
            'is_base' => (bool) $unit['is_base'],
            'created_at' => $now,
            'updated_at' => $now,
        ], $sharedUnits);

        DB::table('product_unit_conversions')->insert($rows);
    }

    private function variantUnitsWithSharedConversions(array $variant, array $sharedUnits): array
    {
        $variantUnits = collect([
            [
                'unit_id' => (int) $variant['base_unit_id'],
                'barcode' => $variant['barcode'] ?? null,
                'cost' => $variant['cost'] ?? 0,
                'default_price' => $variant['default_price'] ?? 0,
            ],
            ...array_map(
                static fn (array $unit): array => $unit,
                $variant['additional_units'] ?? [],
            ),
        ])->keyBy('unit_id');

        return array_map(static function (array $sharedUnit) use ($variantUnits): array {
            $metadata = $variantUnits->get($sharedUnit['unit_id'], []);

            return [
                ...$sharedUnit,
                'barcode' => $metadata['barcode'] ?? null,
                'cost' => $metadata['cost'] ?? 0,
                'default_price' => $metadata['default_price'] ?? 0,
            ];
        }, $sharedUnits);
    }

    private function assertUnits(array $unitIds, int $merchantId): void
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map('intval', $unitIds), static fn (int $id): bool => $id > 0)));
        if ($uniqueIds === []) {
            return;
        }

        $validCount = DB::table('units')
            ->whereIn('id', $uniqueIds)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(fn ($query) => $query->whereNull('merchant_id')->orWhere('merchant_id', $merchantId))
            ->count();

        if ($validCount !== count($uniqueIds)) {
            throw ValidationException::withMessages(['base_unit_id' => 'Satuan tidak aktif atau bukan milik merchant ini.']);
        }
    }

    private function hasTable(string $table): bool
    {
        return ! app()->runningUnitTests() || Schema::hasTable($table);
    }

    private function uniqueSlug(string $name, int $merchantId, ?int $ignoreId = null): string
    {
        $slug = Str::slug($name) ?: 'product';
        $candidate = $slug;
        $suffix = 2;
        while (Product::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('slug', $candidate)
            ->when($ignoreId, fn ($query) => $query->where('id', '<>', $ignoreId))->exists()) {
            $candidate = $slug.'-'.$suffix++;
        }

        return $candidate;
    }

    private function runWithSlugRetry(callable $callback, string $name, int $merchantId): Product
    {
        try {
            return $callback(null);
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isSlugUniqueViolation($exception)) {
                throw $exception;
            }

            $base = Str::slug($name) ?: 'product';
            $fallbackSlug = Str::limit($base, 240, '').'-'.Str::lower(Str::random(6));

            return $callback($fallbackSlug);
        }
    }

    private function isSlugUniqueViolation(UniqueConstraintViolationException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'products_merchant_id_slug_unique')
            || (str_contains($message, 'products') && str_contains($message, 'slug'));
    }

    private function rethrowTranslatedUniqueViolation(UniqueConstraintViolationException $exception): never
    {
        $message = strtolower($exception->getMessage());

        if (str_contains($message, 'sku')) {
            throw ValidationException::withMessages([
                'sku' => 'SKU sudah digunakan oleh produk atau varian lain.',
            ]);
        }

        if (str_contains($message, 'barcode')) {
            throw ValidationException::withMessages([
                'barcode' => 'Barcode sudah digunakan oleh satuan produk lain.',
            ]);
        }

        throw $exception;
    }

    private function requireMerchant(): int
    {
        abort_unless(MerchantContext::check(), 403, 'Merchant context is required.');

        return (int) MerchantContext::id();
    }
}
