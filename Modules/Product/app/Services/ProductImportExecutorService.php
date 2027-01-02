<?php

declare(strict_types=1);

namespace Modules\Product\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Inventory\Services\StockAdjustmentService;
use Modules\Merchant\Models\Merchant;
use Modules\Product\Enums\ProductImportStatus;
use Modules\Product\Excel\ProductImportErrorReportExport;
use Modules\Product\Excel\ProductImportSchema;
use Modules\Product\Models\Brand;
use Modules\Product\Models\Category;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductImportJob;
use Modules\Product\Models\ProductPrice;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Models\ProductVariantUnit;
use Throwable;

class ProductImportExecutorService
{
    private const CHUNK_SIZE = 100;

    public function __construct(
        private readonly ProductImportValidatorService $validatorService,
        private readonly AssortmentService $assortmentService,
    ) {}

    public function validateJob(ProductImportJob $job): ProductImportJob
    {
        $job->forceFill([
            'status' => ProductImportStatus::Validating,
            'failure_message' => null,
        ])->save();

        try {
            $absolutePath = Storage::disk('local')->path($job->file_path);
            $analysis = $this->validatorService->analyze(
                absoluteFilePath: $absolutePath,
                merchantId: (int) $job->merchant_id,
                mode: $job->mode,
                options: $job->options ?? [],
                actorUserId: $job->user_id !== null ? (int) $job->user_id : null,
            );

            $this->replaceJobErrors($job, $analysis['errors']);

            $errorReportPath = null;
            if ($analysis['errors'] !== []) {
                $errorReportPath = $this->generateErrorReport($job, $analysis['errors']);
            } elseif ($job->error_report_path !== null) {
                Storage::disk('local')->delete($job->error_report_path);
            }

            $job->forceFill([
                'status' => $analysis['errors'] === []
                    ? ProductImportStatus::Validated
                    : ProductImportStatus::ValidationFailed,
                'summary' => $analysis['summary'],
                'total_rows' => (int) ($analysis['summary']['total_rows'] ?? 0),
                'failed_rows_count' => count($analysis['errors']),
                'error_report_path' => $errorReportPath,
                'validated_at' => now(),
            ])->save();

            return $job->refresh();
        } catch (Throwable $exception) {
            $job->forceFill([
                'status' => ProductImportStatus::Failed,
                'failure_message' => Str::limit($exception->getMessage(), 1000),
                'finished_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    public function executeJob(ProductImportJob $job): ProductImportJob
    {
        $job->forceFill([
            'status' => ProductImportStatus::Processing,
            'started_at' => now(),
            'finished_at' => null,
            'failure_message' => null,
            'processed_rows' => 0,
        ])->save();

        try {
            $absolutePath = Storage::disk('local')->path($job->file_path);
            $analysis = $this->validatorService->analyze(
                absoluteFilePath: $absolutePath,
                merchantId: (int) $job->merchant_id,
                mode: $job->mode,
                options: $job->options ?? [],
                actorUserId: $job->user_id !== null ? (int) $job->user_id : null,
            );

            if ($analysis['errors'] !== []) {
                $this->replaceJobErrors($job, $analysis['errors']);
                $errorReportPath = $this->generateErrorReport($job, $analysis['errors']);

                $job->forceFill([
                    'status' => ProductImportStatus::ValidationFailed,
                    'summary' => $analysis['summary'],
                    'total_rows' => (int) ($analysis['summary']['total_rows'] ?? 0),
                    'failed_rows_count' => count($analysis['errors']),
                    'error_report_path' => $errorReportPath,
                    'finished_at' => now(),
                ])->save();

                return $job->refresh();
            }

            $merchantId = (int) $job->merchant_id;
            $userId = $job->user_id !== null ? (int) $job->user_id : null;
            $totalRows = (int) ($analysis['summary']['total_rows'] ?? 0);

            $job->forceFill(['total_rows' => $totalRows])->save();

            // 1. Auto-create kategori & merek baru (bila opsi diaktifkan)
            $createdCategoryMap = $this->createPendingCategories($merchantId, $analysis['pending_categories']);
            $createdBrandMap = $this->createPendingBrands($merchantId, $analysis['pending_brands']);

            $overrideEntries = [];
            $assortmentEntries = [];
            $replaceOverrideVariantIds = [];
            $skuToVariantId = [];
            $processedRows = 0;
            $hasTaxIdColumn = Schema::hasColumn('products', 'tax_id');

            // 2. Proses per chunk 100 product groups agar hemat memori & transaksi tetap ramping
            foreach (array_chunk($analysis['groups'], self::CHUNK_SIZE) as $groupChunk) {
                $chunkRowCount = 0;

                DB::transaction(function () use (
                    $groupChunk,
                    $merchantId,
                    $userId,
                    $createdCategoryMap,
                    $createdBrandMap,
                    $hasTaxIdColumn,
                    &$overrideEntries,
                    &$assortmentEntries,
                    &$replaceOverrideVariantIds,
                    &$skuToVariantId,
                    &$chunkRowCount
                ): void {
                    foreach ($groupChunk as $group) {
                        $chunkRowCount += $this->persistProductGroup(
                            group: $group,
                            merchantId: $merchantId,
                            userId: $userId,
                            createdCategoryMap: $createdCategoryMap,
                            createdBrandMap: $createdBrandMap,
                            hasTaxIdColumn: $hasTaxIdColumn,
                            overrideEntries: $overrideEntries,
                            assortmentEntries: $assortmentEntries,
                            replaceOverrideVariantIds: $replaceOverrideVariantIds,
                            skuToVariantId: $skuToVariantId,
                        );
                    }
                });

                $processedRows += $chunkRowCount;
                $job->forceFill([
                    'processed_rows' => min($totalRows, $processedRows),
                ])->save();
            }

            // 2b. Proses update parsial Sheet 2 (Satuan Tambahan) & Sheet 3 (Harga Khusus) untuk SKU existing tanpa Sheet 1
            $standaloneUpdates = $analysis['standalone_updates'] ?? ['additional_units' => [], 'special_prices' => []];
            if ($standaloneUpdates['additional_units'] !== [] || $standaloneUpdates['special_prices'] !== []) {
                $standaloneProcessed = $this->persistStandaloneUpdates(
                    merchantId: $merchantId,
                    userId: $userId,
                    additionalUnits: $standaloneUpdates['additional_units'],
                    specialPrices: $standaloneUpdates['special_prices'],
                );
                $processedRows += $standaloneProcessed;
                $job->forceFill([
                    'processed_rows' => min($totalRows, $processedRows),
                ])->save();
            }

            // 3. Finalisasi: 1x batch rebuild branch_active_products per cabang terdampak (termasuk cabang yang dicabut saat upsert)
            $rebuiltBranches = 0;
            if ($overrideEntries !== [] || $assortmentEntries !== [] || $replaceOverrideVariantIds !== []) {
                $rebuiltBranches = $this->assortmentService->applyBulkBranchAllocations(
                    overrideEntries: $overrideEntries,
                    assortmentEntries: $assortmentEntries,
                    replaceOverrideVariantIds: $replaceOverrideVariantIds,
                );
            }

            // 4. Fase 2A: Terbitkan dokumen Penyesuaian Stok (Saldo Awal) per lokasi/gudang bila sheet Stok Awal diisi
            $openingStockDocuments = [];
            if ($analysis['opening_stocks'] !== []) {
                $openingStockDocuments = $this->createOpeningStockDocuments(
                    job: $job,
                    merchantId: $merchantId,
                    userId: $userId,
                    openingStocks: $analysis['opening_stocks'],
                    skuToVariantId: $skuToVariantId,
                    autoPost: (bool) ($job->options['auto_post_opening_stock'] ?? false),
                );
            }

            $finalSummary = [
                ...$analysis['summary'],
                'rebuilt_branches' => $rebuiltBranches,
                'opening_stock_documents' => $openingStockDocuments,
            ];

            $job->forceFill([
                'status' => ProductImportStatus::Completed,
                'summary' => $finalSummary,
                'processed_rows' => $totalRows,
                'failed_rows_count' => 0,
                'finished_at' => now(),
            ])->save();

            return $job->refresh();
        } catch (Throwable $exception) {
            $job->forceFill([
                'status' => ProductImportStatus::Failed,
                'failure_message' => Str::limit($exception->getMessage(), 1000),
                'finished_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  array<string, int>  $createdCategoryMap
     * @param  array<string, int>  $createdBrandMap
     * @param  array<int, array{branch_id: int, product_variant_id: int, override_type: string}>  $overrideEntries
     * @param  array<int, array{assortment_group_id: int, product_variant_id: int}>  $assortmentEntries
     * @param  list<int>  $replaceOverrideVariantIds
     * @param  array<string, int>  $skuToVariantId
     */
    private function persistProductGroup(
        array $group,
        int $merchantId,
        ?int $userId,
        array $createdCategoryMap,
        array $createdBrandMap,
        bool $hasTaxIdColumn,
        array &$overrideEntries,
        array &$assortmentEntries,
        array &$replaceOverrideVariantIds,
        array &$skuToVariantId,
    ): int {
        $brandId = $group['brand_id'];
        if ($brandId === null && ! empty($group['pending_brand_key'])) {
            $brandId = $createdBrandMap[$group['pending_brand_key']] ?? null;
        }

        $categoryIds = $group['category_ids'];
        foreach ($group['pending_category_keys'] as $pendingCatKey) {
            if (isset($createdCategoryMap[$pendingCatKey])) {
                $categoryIds[] = $createdCategoryMap[$pendingCatKey];
            }
        }
        $categoryIds = array_values(array_unique($categoryIds));

        $isNewProduct = $group['existing_product_id'] === null;
        if ($isNewProduct) {
            $product = new Product;
            $product->merchant_id = $merchantId;
            $product->slug = $this->uniqueProductSlug($group['name'], $merchantId);
            $product->created_by = $userId;
        } else {
            $product = Product::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail((int) $group['existing_product_id']);
        }

        $product->type = $group['type'];
        $product->name = $group['name'];
        if ($group['description'] !== null || $isNewProduct) {
            $product->description = $group['description'];
        }
        if ($brandId !== null || $isNewProduct) {
            $product->brand_id = $brandId;
        }
        $product->track_stock = (bool) $group['track_stock'];
        $product->can_be_sold = (bool) $group['can_be_sold'];
        $product->can_be_purchased = (bool) $group['can_be_purchased'];
        if (Schema::hasColumn('products', 'send_to_kitchen')) {
            $product->send_to_kitchen = (bool) ($group['send_to_kitchen'] ?? true);
        }
        $product->is_taxable = (bool) $group['is_taxable'];
        $product->tax_rate = $group['tax_rate'];
        if ($hasTaxIdColumn) {
            $product->tax_id = $group['tax_id'];
        }
        if ($group['min_stock'] !== null || $isNewProduct) {
            $product->min_stock = $group['min_stock'];
        }
        if ($group['weight'] !== null || $isNewProduct) {
            $product->weight = $group['weight'];
        }
        $product->is_active = (bool) $group['is_active'];
        $product->updated_by = $userId;
        $product->save();

        if ($categoryIds !== []) {
            $catPivot = [];
            foreach ($categoryIds as $idx => $catId) {
                $catPivot[$catId] = ['is_primary' => $idx === 0];
            }
            $product->categories()->sync($catPivot);
        }

        if ($group['supplier_ids'] !== []) {
            $supPivot = [];
            foreach ($group['supplier_ids'] as $supId) {
                $supPivot[$supId] = ['merchant_id' => $merchantId];
            }
            $product->suppliers()->sync($supPivot);
        }

        if (! empty($group['modifier_group_ids']) && Schema::hasTable('product_modifier_groups')) {
            $modPivot = [];
            foreach (array_values($group['modifier_group_ids']) as $idx => $mgId) {
                $modPivot[$mgId] = [
                    'merchant_id' => $merchantId,
                    'sort_order' => $idx,
                ];
            }
            $product->modifierGroups()->sync($modPivot);
        }

        // Sinkronkan product_unit_conversions (base unit + shared additional units)
        $baseUnitId = (int) $group['base_unit_id'];
        $sharedUnits = [
            $baseUnitId => ['unit_id' => $baseUnitId, 'conversion_value' => '1.0000', 'is_base' => true],
        ];
        foreach ($group['shared_additional_units'] as $unitId => $sharedUnit) {
            $sharedUnits[(int) $unitId] = [
                'unit_id' => (int) $unitId,
                'conversion_value' => $sharedUnit['conversion_value'],
                'is_base' => false,
            ];
        }
        $this->syncProductUnitConversions($product->id, $merchantId, array_values($sharedUnits));

        $rowsProcessed = 0;

        foreach ($group['variants'] as $variantData) {
            $rowsProcessed++; // 1 baris Sheet 1

            if ($variantData['existing_variant_id'] !== null) {
                $variant = ProductVariant::query()
                    ->where('merchant_id', $merchantId)
                    ->where('product_id', $product->id)
                    ->lockForUpdate()
                    ->findOrFail((int) $variantData['existing_variant_id']);

                if ($variantData['name'] !== null) {
                    $variant->name = $variantData['name'];
                }
                $variant->is_active = (bool) $group['is_active'];
                $variant->updated_by = $userId;
                $variant->save();
            } else {
                $variant = new ProductVariant;
                $variant->merchant_id = $merchantId;
                $variant->product_id = $product->id;
                $variant->sku = $variantData['sku'];
                $variant->name = $variantData['name'];
                $variant->is_default = $isNewProduct ? (bool) $variantData['is_default'] : false;
                $variant->is_active = (bool) $group['is_active'];
                $variant->created_by = $userId;
                $variant->updated_by = $userId;
                $variant->save();
            }

            $skuToVariantId[$variantData['sku_lower']] = (int) $variant->id;

            // Upsert base unit
            $unitIdToVariantUnitId = [];
            $baseVu = $this->upsertVariantUnit(
                merchantId: $merchantId,
                variantId: (int) $variant->id,
                unitId: $baseUnitId,
                conversionValue: '1.0000',
                isBase: true,
                barcode: $variantData['barcode'],
                cost: $variantData['cost'],
                defaultPrice: $variantData['default_price'],
            );
            $unitIdToVariantUnitId[$baseUnitId] = (int) $baseVu->id;

            // Upsert satuan tambahan
            foreach ($variantData['additional_units'] as $addUnit) {
                $rowsProcessed++;
                $addVu = $this->upsertVariantUnit(
                    merchantId: $merchantId,
                    variantId: (int) $variant->id,
                    unitId: (int) $addUnit['unit_id'],
                    conversionValue: (string) $addUnit['conversion_value'],
                    isBase: false,
                    barcode: $addUnit['barcode'],
                    cost: (string) $addUnit['cost'],
                    defaultPrice: (string) $addUnit['default_price'],
                );
                $unitIdToVariantUnitId[(int) $addUnit['unit_id']] = (int) $addVu->id;
            }

            // Upsert harga khusus (Sheet 3)
            foreach ($variantData['special_prices'] as $priceData) {
                $rowsProcessed++;
                $variantUnitId = $unitIdToVariantUnitId[(int) $priceData['unit_id']] ?? null;
                if ($variantUnitId === null) {
                    continue;
                }

                $this->upsertSpecialPrice(
                    merchantId: $merchantId,
                    variantUnitId: $variantUnitId,
                    priceData: $priceData,
                    userId: $userId,
                );
            }

            // Kumpulkan alokasi cabang & grup assortment (akan di-rebuild 1x di akhir job)
            $branchSpecified = (bool) ($variantData['branch_allocation_specified'] ?? $group['branch_allocation_specified'] ?? false);
            if ($branchSpecified && $variantData['existing_variant_id'] !== null) {
                $replaceOverrideVariantIds[] = (int) $variant->id;
            }

            if ($product->can_be_sold) {
                $branchIds = ($variantData['branch_allocation_specified'] ?? false)
                    ? $variantData['branch_ids']
                    : $group['branch_ids'];
                foreach ($branchIds as $branchId) {
                    $overrideEntries[] = [
                        'branch_id' => (int) $branchId,
                        'product_variant_id' => (int) $variant->id,
                        'override_type' => 'include',
                    ];
                }

                $agIds = $variantData['assortment_group_ids'] !== [] ? $variantData['assortment_group_ids'] : $group['assortment_group_ids'];
                foreach ($agIds as $agId) {
                    $assortmentEntries[] = [
                        'assortment_group_id' => (int) $agId,
                        'product_variant_id' => (int) $variant->id,
                    ];
                }
            }
        }

        return $rowsProcessed;
    }

    /**
     * @param  list<array{unit_id: int, conversion_value: string, is_base: bool}>  $sharedUnits
     */
    private function syncProductUnitConversions(int $productId, int $merchantId, array $sharedUnits): void
    {
        if (! Schema::hasTable('product_unit_conversions') || $sharedUnits === []) {
            return;
        }

        $now = now();
        $rows = array_map(static fn (array $unit): array => [
            'merchant_id' => $merchantId,
            'product_id' => $productId,
            'unit_id' => $unit['unit_id'],
            'conversion_value' => $unit['conversion_value'],
            'is_base' => $unit['is_base'],
            'created_at' => $now,
            'updated_at' => $now,
        ], $sharedUnits);

        DB::table('product_unit_conversions')->upsert(
            $rows,
            ['product_id', 'unit_id'],
            ['conversion_value', 'is_base', 'updated_at'],
        );
    }

    private function upsertVariantUnit(
        int $merchantId,
        int $variantId,
        int $unitId,
        string $conversionValue,
        bool $isBase,
        ?string $barcode,
        string $cost,
        string $defaultPrice,
    ): ProductVariantUnit {
        $existing = ProductVariantUnit::withTrashed()
            ->where('merchant_id', $merchantId)
            ->where('product_variant_id', $variantId)
            ->where('unit_id', $unitId)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            if ($existing->trashed()) {
                $existing->restore();
            }
            $existing->conversion_value = $conversionValue;
            $existing->is_base = $isBase;
            if ($barcode !== null) {
                $existing->barcode = $barcode;
            }
            $existing->cost = $cost;
            $existing->default_price = $defaultPrice;
            $existing->is_active = true;
            $existing->save();

            return $existing;
        }

        $unit = new ProductVariantUnit;
        $unit->merchant_id = $merchantId;
        $unit->product_variant_id = $variantId;
        $unit->unit_id = $unitId;
        $unit->conversion_value = $conversionValue;
        $unit->is_base = $isBase;
        $unit->barcode = $barcode;
        $unit->cost = $cost;
        $unit->default_price = $defaultPrice;
        $unit->is_active = true;
        $unit->save();

        return $unit;
    }

    /**
     * @param  array<string, mixed>  $priceData
     */
    private function upsertSpecialPrice(int $merchantId, int $variantUnitId, array $priceData, ?int $userId): void
    {
        $query = ProductPrice::query()
            ->where('merchant_id', $merchantId)
            ->where('product_variant_unit_id', $variantUnitId)
            ->where('min_qty', $priceData['min_qty'])
            ->where('is_active', true);

        if ($priceData['price_list_id'] === null) {
            $query->whereNull('price_list_id');
        } else {
            $query->where('price_list_id', $priceData['price_list_id']);
        }

        if ($priceData['branch_id'] === null) {
            $query->whereNull('branch_id');
        } else {
            $query->where('branch_id', $priceData['branch_id']);
        }

        $existing = $query->lockForUpdate()->first();
        if ($existing !== null) {
            $existing->fill([
                'price' => $priceData['price'],
                'pricing_mode' => $priceData['pricing_mode'],
                'reason' => $priceData['reason'],
                'is_active' => true,
            ])->save();

            return;
        }

        $price = new ProductPrice;
        $price->merchant_id = $merchantId;
        $price->product_variant_unit_id = $variantUnitId;
        $price->price_list_id = $priceData['price_list_id'];
        $price->branch_id = $priceData['branch_id'];
        $price->min_qty = $priceData['min_qty'];
        $price->price = $priceData['price'];
        $price->pricing_mode = $priceData['pricing_mode'];
        $price->reason = $priceData['reason'];
        $price->created_by = $userId;
        $price->is_active = true;
        $price->save();
    }

    /**
     * @param  list<string>  $names
     * @return array<string, int>
     */
    private function createPendingCategories(int $merchantId, array $names): array
    {
        if ($names === []) {
            return [];
        }

        $map = [];
        DB::transaction(function () use ($merchantId, $names, &$map): void {
            foreach ($names as $label) {
                $key = ProductImportSchema::normalizeLookupKey($label);
                $existing = Category::withoutGlobalScopes()
                    ->where(fn ($q) => $q->whereNull('merchant_id')->orWhere('merchant_id', $merchantId))
                    ->whereNull('deleted_at')
                    ->where(fn ($q) => $q->whereRaw('LOWER(name) = ?', [$key])->orWhereRaw('LOWER(code) = ?', [$key]))
                    ->first();

                if ($existing !== null) {
                    $map[$key] = (int) $existing->id;

                    continue;
                }

                $baseSlug = Str::slug($label) ?: 'kategori';
                $slug = $baseSlug;
                $slugSuffix = 2;
                while (DB::table('categories')->where('merchant_id', $merchantId)->where('slug', $slug)->exists()) {
                    $slug = $baseSlug.'-'.$slugSuffix++;
                }

                $baseCode = Str::upper(Str::limit(Str::slug($label, '-'), 36, '')) ?: 'CAT';
                $code = $baseCode;
                $codeSuffix = 1;
                while (DB::table('categories')->where('code', $code)->exists()) {
                    $code = $baseCode.'-'.$codeSuffix++;
                }

                $category = new Category;
                $category->merchant_id = $merchantId;
                $category->name = $label;
                $category->code = $code;
                $category->slug = $slug;
                $category->is_active = true;
                $category->save();

                $map[$key] = (int) $category->id;
            }
        });

        return $map;
    }

    /**
     * @param  list<string>  $names
     * @return array<string, int>
     */
    private function createPendingBrands(int $merchantId, array $names): array
    {
        if ($names === []) {
            return [];
        }

        $map = [];
        DB::transaction(function () use ($merchantId, $names, &$map): void {
            foreach ($names as $label) {
                $key = ProductImportSchema::normalizeLookupKey($label);
                $existing = Brand::withoutGlobalScopes()
                    ->where(fn ($q) => $q->whereNull('merchant_id')->orWhere('merchant_id', $merchantId))
                    ->whereNull('deleted_at')
                    ->whereRaw('LOWER(name) = ?', [$key])
                    ->first();

                if ($existing !== null) {
                    $map[$key] = (int) $existing->id;

                    continue;
                }

                $brand = new Brand;
                $brand->merchant_id = $merchantId;
                $brand->name = $label;
                $brand->is_active = true;
                $brand->save();

                $map[$key] = (int) $brand->id;
            }
        });

        return $map;
    }

    /**
     * @param  list<array{sheet_name: string, row_number: int, column_name: ?string, identifier: ?string, message: string}>  $errors
     */
    private function replaceJobErrors(ProductImportJob $job, array $errors): void
    {
        DB::table('product_import_errors')
            ->where('merchant_id', $job->merchant_id)
            ->where('product_import_job_id', $job->id)
            ->delete();

        if ($errors === []) {
            return;
        }

        $now = now();
        $rows = array_map(static fn (array $err): array => [
            'merchant_id' => $job->merchant_id,
            'product_import_job_id' => $job->id,
            'sheet_name' => $err['sheet_name'],
            'row_number' => $err['row_number'],
            'column_name' => $err['column_name'],
            'identifier' => $err['identifier'] !== null ? Str::limit($err['identifier'], 255, '') : null,
            'message' => $err['message'],
            'created_at' => $now,
        ], $errors);

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('product_import_errors')->insert($chunk);
        }
    }

    /**
     * @param  list<array{sheet_name: string, row_number: int, column_name: ?string, identifier: ?string, message: string}>  $errors
     */
    private function generateErrorReport(ProductImportJob $job, array $errors): string
    {
        $path = "merchants/{$job->merchant_id}/product-imports/{$job->uuid}-errors.xlsx";
        Excel::store(new ProductImportErrorReportExport($errors), $path, 'local');

        return $path;
    }

    /**
     * @param  list<array<string, mixed>>  $openingStocks
     * @param  array<string, int>  $skuToVariantId
     * @return list<array{id: int, document_number: string, warehouse_id: int, warehouse_code: ?string, warehouse_name: string, status: string, items_count: int}>
     */
    private function createOpeningStockDocuments(
        ProductImportJob $job,
        int $merchantId,
        ?int $userId,
        array $openingStocks,
        array $skuToVariantId,
        bool $autoPost,
    ): array {
        $itemsByWarehouse = [];
        foreach ($openingStocks as $row) {
            $variantId = $skuToVariantId[$row['sku_lower']] ?? ($row['existing_variant_id'] ?? null);
            if ($variantId === null) {
                continue;
            }

            $warehouseId = (int) $row['warehouse_id'];
            $itemsByWarehouse[$warehouseId][] = [
                'product_variant_id' => $variantId,
                'unit_id' => (int) $row['unit_id'],
                'unit_quantity' => (float) $row['unit_quantity'],
                'conversion_rate' => (float) $row['conversion_rate'],
                'unit_cost' => (float) $row['unit_cost'],
                'batch_number' => $row['batch_number'],
                'expiry_date' => $row['expiry_date'],
                'notes' => $row['notes'],
            ];
        }

        if ($itemsByWarehouse === []) {
            return [];
        }

        $merchant = Merchant::query()->find($merchantId);
        $tz = ($merchant !== null && ! empty($merchant->timezone)) ? (string) $merchant->timezone : 'Asia/Jakarta';
        $adjustmentDate = Carbon::now($tz)->toDateString();
        $documentNotes = "Saldo awal otomatis dari Import Produk Excel ({$job->original_filename})";

        /** @var StockAdjustmentService $stockAdjustmentService */
        $stockAdjustmentService = app(StockAdjustmentService::class);
        $documents = [];

        ksort($itemsByWarehouse);
        foreach ($itemsByWarehouse as $warehouseId => $warehouseItems) {
            $documents[] = $stockAdjustmentService->createOpeningStockFromImport(
                merchantId: $merchantId,
                warehouseId: (int) $warehouseId,
                adjustmentDate: $adjustmentDate,
                items: $warehouseItems,
                actorUserId: $userId,
                notes: $documentNotes,
                autoPost: $autoPost,
            );
        }

        return $documents;
    }

    /**
     * Memproses update parsial Sheet 2 (Satuan Tambahan) & Sheet 3 (Harga Khusus)
     * untuk SKU existing saat mode upsert_by_sku (tanpa perlu mengisi Sheet 1).
     *
     * @param  list<array<string, mixed>>  $additionalUnits
     * @param  list<array<string, mixed>>  $specialPrices
     */
    private function persistStandaloneUpdates(
        int $merchantId,
        ?int $userId,
        array $additionalUnits,
        array $specialPrices,
    ): int {
        $processed = 0;

        foreach (array_chunk($additionalUnits, self::CHUNK_SIZE) as $unitChunk) {
            DB::transaction(function () use ($unitChunk, $merchantId, &$processed): void {
                foreach ($unitChunk as $entry) {
                    $productId = (int) $entry['product_id'];
                    $variantId = (int) $entry['product_variant_id'];
                    $unitId = (int) $entry['unit_id'];

                    // Sinkronkan product_unit_conversions agar konsisten di level produk
                    $this->syncProductUnitConversions($productId, $merchantId, [[
                        'unit_id' => $unitId,
                        'conversion_value' => (string) $entry['conversion_value'],
                        'is_base' => false,
                    ]]);

                    $this->upsertVariantUnit(
                        merchantId: $merchantId,
                        variantId: $variantId,
                        unitId: $unitId,
                        conversionValue: (string) $entry['conversion_value'],
                        isBase: false,
                        barcode: $entry['barcode'],
                        cost: (string) $entry['cost'],
                        defaultPrice: (string) $entry['default_price'],
                    );

                    // Pastikan varian saudara pada produk yang sama memiliki konversi satuan bersama
                    $siblingIds = DB::table('product_variants')
                        ->where('merchant_id', $merchantId)
                        ->where('product_id', $productId)
                        ->where('id', '<>', $variantId)
                        ->whereNull('deleted_at')
                        ->pluck('id')
                        ->map(static fn ($id): int => (int) $id)
                        ->all();

                    foreach ($siblingIds as $siblingId) {
                        $exists = DB::table('product_variant_units')
                            ->where('merchant_id', $merchantId)
                            ->where('product_variant_id', $siblingId)
                            ->where('unit_id', $unitId)
                            ->whereNull('deleted_at')
                            ->exists();

                        if (! $exists) {
                            $this->upsertVariantUnit(
                                merchantId: $merchantId,
                                variantId: $siblingId,
                                unitId: $unitId,
                                conversionValue: (string) $entry['conversion_value'],
                                isBase: false,
                                barcode: null,
                                cost: '0.00',
                                defaultPrice: '0.00',
                            );
                        }
                    }

                    $processed++;
                }
            });
        }

        foreach (array_chunk($specialPrices, self::CHUNK_SIZE) as $priceChunk) {
            DB::transaction(function () use ($priceChunk, $merchantId, $userId, &$processed): void {
                foreach ($priceChunk as $entry) {
                    $variantUnitId = DB::table('product_variant_units')
                        ->where('merchant_id', $merchantId)
                        ->where('product_variant_id', (int) $entry['product_variant_id'])
                        ->where('unit_id', (int) $entry['unit_id'])
                        ->whereNull('deleted_at')
                        ->value('id');

                    if ($variantUnitId === null) {
                        continue;
                    }

                    $this->upsertSpecialPrice(
                        merchantId: $merchantId,
                        variantUnitId: (int) $variantUnitId,
                        priceData: $entry,
                        userId: $userId,
                    );
                    $processed++;
                }
            });
        }

        return $processed;
    }

    private function uniqueProductSlug(string $name, int $merchantId): string
    {
        $base = Str::slug($name) ?: 'product';
        $candidate = Str::limit($base, 240, '');
        $suffix = 2;

        while (DB::table('products')->where('merchant_id', $merchantId)->where('slug', $candidate)->exists()) {
            $candidate = Str::limit($base, 235, '').'-'.$suffix++;
        }

        return $candidate;
    }
}
