<?php

declare(strict_types=1);

namespace Modules\Product\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Services\LimitResolver;
use Modules\Merchant\Services\ModuleEntitlementService;
use Modules\Product\Enums\ProductImportMode;
use Modules\Product\Excel\ProductImportSchema;
use Modules\Product\Excel\ProductWorkbookReader;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;

class ProductImportValidatorService
{
    private const ALLOWED_TYPES = ['product', 'raw_material', 'semi_finished', 'service'];

    private const ALLOWED_PRICING_MODES = ['fixed', 'margin', 'follow_center'];

    public function __construct(
        private readonly ProductWorkbookReader $reader,
        private readonly ProductImportLookupService $lookupService,
        private readonly ProductService $productService,
        private readonly ProductVariantUnitService $variantUnitService,
        private readonly LimitResolver $limitResolver,
        private readonly ModuleEntitlementService $entitlementService,
    ) {}

    /**
     * Menganalisis & memvalidasi workbook Excel secara menyeluruh tanpa mengubah database.
     *
     * @param  array<string, mixed>  $options
     * @return array{
     *     errors: list<array{sheet_name: string, row_number: int, column_name: ?string, identifier: ?string, message: string}>,
     *     summary: array<string, mixed>,
     *     groups: list<array<string, mixed>>,
     *     standalone_updates: array{additional_units: list<array<string, mixed>>, special_prices: list<array<string, mixed>>},
     *     opening_stocks: list<array<string, mixed>>,
     *     pending_categories: list<string>,
     *     pending_brands: list<string>
     * }
     */
    public function analyze(
        string $absoluteFilePath,
        int $merchantId,
        ProductImportMode $mode,
        array $options = [],
        ?int $actorUserId = null,
    ): array {
        $autoCreateCategories = (bool) ($options['auto_create_categories'] ?? false);
        $autoCreateBrands = (bool) ($options['auto_create_brands'] ?? false);
        $autoPostOpeningStock = (bool) ($options['auto_post_opening_stock'] ?? false);

        $workbook = $this->reader->read($absoluteFilePath);
        $lookups = $this->lookupService->loadForMerchant($merchantId);

        $errors = [];
        $addError = static function (string $sheet, int $row, ?string $column, ?string $identifier, string $message) use (&$errors): void {
            $errors[] = [
                'sheet_name' => $sheet,
                'row_number' => $row,
                'column_name' => $column,
                'identifier' => $identifier,
                'message' => $message,
            ];
        };

        $productSheetName = $workbook['products']['sheet_name'];
        $productHeaders = $workbook['products']['headers'];
        $productRows = $workbook['products']['rows'];
        $unitRows = $workbook['additional_units']['rows'];
        $priceRows = $workbook['special_prices']['rows'];
        $openingStockRows = $workbook['opening_stocks']['rows'];
        $totalRows = $workbook['total_data_rows'];

        // 1. Validasi batas baris dan struktur header wajib
        $hasSecondaryRows = $unitRows !== [] || $priceRows !== [] || $openingStockRows !== [];
        if ($productRows === [] && ! ($mode === ProductImportMode::UpsertBySku && $hasSecondaryRows)) {
            $addError($productSheetName, 1, null, null, 'Sheet Produk & Varian tidak memiliki baris data untuk diimpor.');
        }

        if ($totalRows === 0) {
            $addError($productSheetName, 1, null, null, 'File Excel tidak memiliki baris data pada sheet mana pun.');
        }

        if ($totalRows > ProductImportSchema::MAX_TOTAL_ROWS) {
            $addError(
                $productSheetName,
                0,
                null,
                null,
                sprintf('Total baris data (%d) melebihi batas maksimum %d baris per file.', $totalRows, ProductImportSchema::MAX_TOTAL_ROWS)
            );
        }

        if ($productRows !== []) {
            foreach (ProductImportSchema::REQUIRED_PRODUCT_HEADERS as $requiredHeader) {
                if (! in_array($requiredHeader, $productHeaders, true)) {
                    $addError($productSheetName, 1, $requiredHeader, null, "Kolom wajib '{$requiredHeader}' tidak ditemukan pada baris header.");
                }
            }
        }

        if ($unitRows !== []) {
            foreach (ProductImportSchema::REQUIRED_ADDITIONAL_UNIT_HEADERS as $requiredHeader) {
                if (! in_array($requiredHeader, $workbook['additional_units']['headers'], true)) {
                    $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, 1, $requiredHeader, null, "Kolom wajib '{$requiredHeader}' tidak ditemukan pada baris header.");
                }
            }
        }

        if ($priceRows !== []) {
            foreach (ProductImportSchema::REQUIRED_SPECIAL_PRICE_HEADERS as $requiredHeader) {
                if (! in_array($requiredHeader, $workbook['special_prices']['headers'], true)) {
                    $addError(ProductImportSchema::SHEET_SPECIAL_PRICES, 1, $requiredHeader, null, "Kolom wajib '{$requiredHeader}' tidak ditemukan pada baris header.");
                }
            }
        }

        if ($openingStockRows !== []) {
            foreach (ProductImportSchema::REQUIRED_OPENING_STOCK_HEADERS as $requiredHeader) {
                if (! in_array($requiredHeader, $workbook['opening_stocks']['headers'], true)) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, 1, $requiredHeader, null, "Kolom wajib '{$requiredHeader}' tidak ditemukan pada baris header.");
                }
            }
        }

        if ($errors !== []) {
            return $this->buildResult($errors, [], [], [], [], $merchantId, $productRows, $unitRows, $priceRows, $openingStockRows);
        }

        // 2. Muat data existing merchant untuk cek SKU, Barcode, satuan & konversi (zero N+1)
        $existingVariantsBySku = $this->loadExistingVariantsBySku($merchantId);
        $existingBarcodes = $this->loadExistingBarcodes($merchantId);
        $existingProductConversions = $this->loadExistingProductConversions($merchantId);
        $existingUnitsByVariant = $mode === ProductImportMode::UpsertBySku
            ? $this->loadExistingVariantUnitsByVariant($merchantId)
            : [];

        $seenSkus = [];
        $seenBarcodes = []; // barcodeLower => ['sheet', 'row', 'sku']
        $pendingCategories = []; // lower => original label
        $pendingBrands = []; // lower => original label
        $parsedGroups = []; // groupKey => group structure
        $skuToGroupKey = []; // skuLower => ['group_key', 'variant_index', 'row_number']
        $standaloneAdditionalUnits = []; // list of standalone unit updates for existing DB SKUs
        $standaloneSpecialPrices = []; // list of standalone price updates for existing DB SKUs
        $standaloneAddedUnitsBySku = []; // skuLower => [unitId => ['conversion_value', 'cost']]

        $allActiveBranchIds = array_map(static fn (array $b): int => (int) $b['id'], $lookups['branches']['list']);

        // 3. Parse & validasi Sheet 1: Produk & Varian
        foreach ($productRows as $entry) {
            $rowNum = $entry['row_number'];
            $raw = $entry['data'];

            $groupKeyRaw = ProductImportSchema::cleanString($raw['product_group_key'] ?? null);
            $name = ProductImportSchema::cleanString($raw['name'] ?? null);
            $sku = ProductImportSchema::cleanString($raw['sku'] ?? null);
            $identifier = $sku ?? $name ?? "Baris {$rowNum}";

            if ($name === null) {
                $addError($productSheetName, $rowNum, 'name', $identifier, 'Nama produk wajib diisi.');
            } elseif (mb_strlen($name) > 255) {
                $addError($productSheetName, $rowNum, 'name', $identifier, 'Nama produk maksimal 255 karakter.');
            }

            if ($sku === null) {
                $addError($productSheetName, $rowNum, 'sku', $identifier, 'SKU wajib diisi.');
            } elseif (mb_strlen($sku) > 255) {
                $addError($productSheetName, $rowNum, 'sku', $identifier, 'SKU maksimal 255 karakter.');
            }

            $skuLower = $sku !== null ? ProductImportSchema::normalizeLookupKey($sku) : null;
            if ($skuLower !== null) {
                if (isset($seenSkus[$skuLower])) {
                    $addError($productSheetName, $rowNum, 'sku', $sku, "SKU '{$sku}' duplikat dengan baris {$seenSkus[$skuLower]} di dalam file Excel.");
                } else {
                    $seenSkus[$skuLower] = $rowNum;
                }
            }

            $existingVariant = $skuLower !== null ? ($existingVariantsBySku[$skuLower] ?? null) : null;
            if ($existingVariant !== null && $mode === ProductImportMode::CreateOnly) {
                $addError(
                    $productSheetName,
                    $rowNum,
                    'sku',
                    $sku,
                    "SKU '{$sku}' sudah terdaftar di katalog. Gunakan mode 'Tambah Baru & Perbarui via SKU' untuk memperbarui produk existing."
                );
            }

            $typeRaw = ProductImportSchema::cleanString($raw['type'] ?? null);
            $type = $typeRaw !== null ? mb_strtolower($typeRaw) : ($existingVariant['product_type'] ?? 'product');
            if (! in_array($type, self::ALLOWED_TYPES, true)) {
                $addError($productSheetName, $rowNum, 'type', $identifier, "Jenis produk '{$typeRaw}' tidak valid. Gunakan: product, raw_material, semi_finished, atau service.");
                $type = 'product';
            }

            $variantName = ProductImportSchema::cleanString($raw['variant_name'] ?? null);
            if ($variantName !== null && mb_strlen($variantName) > 255) {
                $addError($productSheetName, $rowNum, 'variant_name', $identifier, 'Nama varian maksimal 255 karakter.');
            }

            $isDefaultBool = ProductImportSchema::parseBoolean($raw['is_default_variant'] ?? null);
            if ($isDefaultBool === 'invalid') {
                $addError($productSheetName, $rowNum, 'is_default_variant', $identifier, 'Kolom is_default_variant harus bernilai YA atau TIDAK.');
                $isDefaultBool = null;
            }

            // Satuan dasar (strict)
            $baseUnitRaw = ProductImportSchema::cleanString($raw['base_unit_code'] ?? null);
            $baseUnit = null;
            if ($baseUnitRaw === null) {
                $addError($productSheetName, $rowNum, 'base_unit_code', $identifier, 'Kode satuan dasar (base_unit_code) wajib diisi.');
            } else {
                $uKey = ProductImportSchema::normalizeLookupKey($baseUnitRaw);
                $baseUnit = $lookups['units']['by_code'][$uKey] ?? $lookups['units']['by_name'][$uKey] ?? null;
                if ($baseUnit === null) {
                    $addError($productSheetName, $rowNum, 'base_unit_code', $identifier, "Satuan '{$baseUnitRaw}' tidak ditemukan di master Satuan aktif.");
                }
            }

            // Barcode satuan dasar
            $barcode = ProductImportSchema::cleanString($raw['barcode'] ?? null);
            if ($barcode !== null && mb_strlen($barcode) > 255) {
                $addError($productSheetName, $rowNum, 'barcode', $identifier, 'Barcode maksimal 255 karakter.');
            }

            // Cost & default_price (DEC-06: DECIMAL(15,2))
            $cost = ProductImportSchema::parseNumeric($raw['cost'] ?? null, 2);
            if ($cost === 'invalid' || ($cost !== null && (float) $cost < 0)) {
                $addError($productSheetName, $rowNum, 'cost', $identifier, 'Harga modal (cost) harus berupa angka >= 0.');
                $cost = '0.00';
            }
            $cost ??= '0.00';

            $defaultPrice = ProductImportSchema::parseNumeric($raw['default_price'] ?? null, 2);
            if ($defaultPrice === 'invalid' || ($defaultPrice !== null && (float) $defaultPrice < 0)) {
                $addError($productSheetName, $rowNum, 'default_price', $identifier, 'Harga jual (default_price) harus berupa angka >= 0.');
                $defaultPrice = '0.00';
            }
            $defaultPrice ??= '0.00';

            // Pajak
            $isTaxableParsed = ProductImportSchema::parseBoolean($raw['is_taxable'] ?? null);
            if ($isTaxableParsed === 'invalid') {
                $addError($productSheetName, $rowNum, 'is_taxable', $identifier, 'Kolom is_taxable harus bernilai YA atau TIDAK.');
                $isTaxableParsed = false;
            }

            $taxCodeRaw = ProductImportSchema::cleanString($raw['tax_code'] ?? null);
            $taxId = null;
            $resolvedTaxRate = null;
            if ($taxCodeRaw !== null) {
                $tKey = ProductImportSchema::normalizeLookupKey($taxCodeRaw);
                $taxMatch = $lookups['taxes']['by_code'][$tKey] ?? $lookups['taxes']['by_name'][$tKey] ?? null;
                if ($taxMatch === null) {
                    $addError($productSheetName, $rowNum, 'tax_code', $identifier, "Master pajak '{$taxCodeRaw}' tidak ditemukan atau tidak aktif.");
                } else {
                    $taxId = (int) $taxMatch['id'];
                    $resolvedTaxRate = number_format(round((float) $taxMatch['rate'], 2, PHP_ROUND_HALF_UP), 2, '.', '');
                }
            }

            $taxRateParsed = ProductImportSchema::parseNumeric($raw['tax_rate'] ?? null, 2);
            if ($taxRateParsed === 'invalid' || ($taxRateParsed !== null && ((float) $taxRateParsed < 0 || (float) $taxRateParsed > 100))) {
                $addError($productSheetName, $rowNum, 'tax_rate', $identifier, 'Tarif pajak (tax_rate) harus berada di antara 0 sampai 100.');
                $taxRateParsed = null;
            }

            $isTaxable = $isTaxableParsed ?? ($taxId !== null || ($taxRateParsed !== null && (float) $taxRateParsed > 0));
            $taxRate = $resolvedTaxRate ?? $taxRateParsed;
            if ($isTaxable && $taxId === null && $taxRate === null) {
                $addError($productSheetName, $rowNum, 'tax_rate', $identifier, 'Tarif pajak (tax_rate) atau tax_code wajib diisi untuk produk kena pajak.');
            }
            if (! $isTaxable) {
                $taxId = null;
                $taxRate = null;
            }

            // Boolean operasional
            $trackStockParsed = ProductImportSchema::parseBoolean($raw['track_stock'] ?? null);
            if ($trackStockParsed === 'invalid') {
                $addError($productSheetName, $rowNum, 'track_stock', $identifier, 'Kolom track_stock harus bernilai YA atau TIDAK.');
                $trackStockParsed = null;
            }
            $trackStock = $trackStockParsed ?? ($type !== 'service');
            if ($type === 'service' && $trackStock) {
                $addError($productSheetName, $rowNum, 'track_stock', $identifier, 'Produk jasa (service) tidak dapat mengelola stok (track_stock harus TIDAK).');
            }

            $canBeSoldParsed = ProductImportSchema::parseBoolean($raw['can_be_sold'] ?? null);
            if ($canBeSoldParsed === 'invalid') {
                $addError($productSheetName, $rowNum, 'can_be_sold', $identifier, 'Kolom can_be_sold harus bernilai YA atau TIDAK.');
                $canBeSoldParsed = null;
            }
            $canBeSold = $canBeSoldParsed ?? ($type !== 'raw_material');

            $canBePurchasedParsed = ProductImportSchema::parseBoolean($raw['can_be_purchased'] ?? null);
            if ($canBePurchasedParsed === 'invalid') {
                $addError($productSheetName, $rowNum, 'can_be_purchased', $identifier, 'Kolom can_be_purchased harus bernilai YA atau TIDAK.');
                $canBePurchasedParsed = null;
            }
            $canBePurchased = $canBePurchasedParsed ?? ($type !== 'service');

            $sendToKitchenParsed = ProductImportSchema::parseBoolean($raw['send_to_kitchen'] ?? null);
            if ($sendToKitchenParsed === 'invalid') {
                $addError($productSheetName, $rowNum, 'send_to_kitchen', $identifier, 'Kolom send_to_kitchen harus bernilai YA atau TIDAK.');
                $sendToKitchenParsed = null;
            }
            $sendToKitchen = $sendToKitchenParsed ?? true;

            $isActiveParsed = ProductImportSchema::parseBoolean($raw['is_active'] ?? null);
            if ($isActiveParsed === 'invalid') {
                $addError($productSheetName, $rowNum, 'is_active', $identifier, 'Kolom is_active harus bernilai YA atau TIDAK.');
                $isActiveParsed = true;
            }
            $isActive = $isActiveParsed ?? true;

            $minStock = ProductImportSchema::parseNumeric($raw['min_stock'] ?? null, 4);
            if ($minStock === 'invalid' || ($minStock !== null && (float) $minStock < 0)) {
                $addError($productSheetName, $rowNum, 'min_stock', $identifier, 'Stok minimum (min_stock) harus berupa angka >= 0.');
                $minStock = null;
            }

            $weight = ProductImportSchema::parseNumeric($raw['weight'] ?? null, 3);
            if ($weight === 'invalid' || ($weight !== null && (float) $weight < 0)) {
                $addError($productSheetName, $rowNum, 'weight', $identifier, 'Berat (weight) harus berupa angka >= 0.');
                $weight = null;
            }

            // Kategori (existing atau opt-in auto-create)
            $categoryTokens = ProductImportSchema::parseCsvList($raw['category_codes'] ?? null);
            $categoryIds = [];
            $pendingCategoryKeys = [];
            foreach ($categoryTokens as $catToken) {
                $cKey = ProductImportSchema::normalizeLookupKey($catToken);
                $catMatch = $lookups['categories']['by_code'][$cKey] ?? $lookups['categories']['by_name'][$cKey] ?? null;
                if ($catMatch !== null) {
                    $categoryIds[] = (int) $catMatch['id'];
                } elseif ($autoCreateCategories) {
                    $pendingCategories[$cKey] ??= $catToken;
                    $pendingCategoryKeys[] = $cKey;
                } else {
                    $addError($productSheetName, $rowNum, 'category_codes', $identifier, "Kategori '{$catToken}' tidak ditemukan. Aktifkan opsi auto-create kategori atau buat kategorinya terlebih dahulu.");
                }
            }

            // Merek (existing atau opt-in auto-create)
            $brandRaw = ProductImportSchema::cleanString($raw['brand_name'] ?? null);
            $brandId = null;
            $pendingBrandKey = null;
            if ($brandRaw !== null) {
                $bKey = ProductImportSchema::normalizeLookupKey($brandRaw);
                $brandMatch = $lookups['brands']['by_name'][$bKey] ?? null;
                if ($brandMatch !== null) {
                    $brandId = (int) $brandMatch['id'];
                } elseif ($autoCreateBrands) {
                    $pendingBrands[$bKey] ??= $brandRaw;
                    $pendingBrandKey = $bKey;
                } else {
                    $addError($productSheetName, $rowNum, 'brand_name', $identifier, "Merek '{$brandRaw}' tidak ditemukan. Aktifkan opsi auto-create merek atau buat mereknya terlebih dahulu.");
                }
            }

            // Supplier (strict, dilarang untuk service)
            $supplierTokens = ProductImportSchema::parseCsvList($raw['supplier_codes'] ?? null);
            $supplierIds = [];
            if ($supplierTokens !== [] && $type === 'service') {
                $addError($productSheetName, $rowNum, 'supplier_codes', $identifier, 'Pemasok (supplier_codes) hanya dapat dihubungkan dengan produk fisik.');
            } else {
                foreach ($supplierTokens as $supToken) {
                    $sKey = ProductImportSchema::normalizeLookupKey($supToken);
                    $supMatch = $lookups['suppliers']['by_code'][$sKey] ?? $lookups['suppliers']['by_name'][$sKey] ?? null;
                    if ($supMatch === null) {
                        $addError($productSheetName, $rowNum, 'supplier_codes', $identifier, "Pemasok '{$supToken}' tidak ditemukan atau tidak aktif.");
                    } else {
                        $supplierIds[] = (int) $supMatch['id'];
                    }
                }
            }

            // Alokasi cabang (ALL | NONE | daftar kode cabang)
            $branchAllocationRaw = ProductImportSchema::cleanString($raw['branch_allocation'] ?? null);
            $branchAllocationSpecified = $branchAllocationRaw !== null;
            $allocatedBranchIds = [];
            if ($branchAllocationRaw !== null) {
                $upperAlloc = mb_strtoupper($branchAllocationRaw);
                if ($upperAlloc === 'ALL') {
                    $allocatedBranchIds = $allActiveBranchIds;
                } elseif ($upperAlloc !== 'NONE') {
                    foreach (ProductImportSchema::parseCsvList($branchAllocationRaw) as $branchToken) {
                        $brKey = ProductImportSchema::normalizeLookupKey($branchToken);
                        $brMatch = $lookups['branches']['by_code'][$brKey] ?? $lookups['branches']['by_name'][$brKey] ?? null;
                        if ($brMatch === null) {
                            $addError($productSheetName, $rowNum, 'branch_allocation', $identifier, "Cabang '{$branchToken}' tidak ditemukan atau tidak aktif.");
                        } else {
                            $allocatedBranchIds[] = (int) $brMatch['id'];
                        }
                    }
                }
            }
            $allocatedBranchIds = array_values(array_unique($allocatedBranchIds));

            // Grup Assortment (strict)
            $assortmentGroupIds = [];
            foreach (ProductImportSchema::parseCsvList($raw['assortment_group_codes'] ?? null) as $agToken) {
                $agKey = ProductImportSchema::normalizeLookupKey($agToken);
                $agMatch = $lookups['assortment_groups']['by_code'][$agKey] ?? $lookups['assortment_groups']['by_name'][$agKey] ?? null;
                if ($agMatch === null) {
                    $addError($productSheetName, $rowNum, 'assortment_group_codes', $identifier, "Grup Assortment '{$agToken}' tidak ditemukan atau tidak aktif.");
                } else {
                    $assortmentGroupIds[] = (int) $agMatch['id'];
                }
            }
            $assortmentGroupIds = array_values(array_unique($assortmentGroupIds));

            // Grup Modifier / Topping F&B (strict)
            $modifierGroupIds = [];
            foreach (ProductImportSchema::parseCsvList($raw['modifier_groups'] ?? null) as $mgToken) {
                $mgKey = ProductImportSchema::normalizeLookupKey($mgToken);
                $mgMatch = $lookups['modifier_groups']['by_name'][$mgKey] ?? null;
                if ($mgMatch === null) {
                    $addError($productSheetName, $rowNum, 'modifier_groups', $identifier, "Grup Modifier '{$mgToken}' tidak ditemukan atau tidak aktif.");
                } else {
                    $modifierGroupIds[] = (int) $mgMatch['id'];
                }
            }
            $modifierGroupIds = array_values(array_unique($modifierGroupIds));

            // Cek barcode base unit (internal & DB) — tetap dijalankan meski base_unit tidak valid
            if ($barcode !== null) {
                $this->validateBarcode(
                    barcode: $barcode,
                    sheetName: $productSheetName,
                    rowNumber: $rowNum,
                    identifier: $identifier,
                    mode: $mode,
                    existingVariantId: $existingVariant['variant_id'] ?? null,
                    unitId: $baseUnit !== null ? (int) $baseUnit['id'] : 0,
                    seenBarcodes: $seenBarcodes,
                    existingBarcodes: $existingBarcodes,
                    addError: $addError,
                );
            }

            $groupKey = $groupKeyRaw !== null
                ? 'grp:'.ProductImportSchema::normalizeLookupKey($groupKeyRaw)
                : 'row:'.$rowNum;

            if (! isset($parsedGroups[$groupKey])) {
                $parsedGroups[$groupKey] = [
                    'group_key' => $groupKeyRaw ?? $sku ?? "ROW-{$rowNum}",
                    'first_row' => $rowNum,
                    'existing_product_id' => $existingVariant['product_id'] ?? null,
                    'existing_product_type' => $existingVariant['product_type'] ?? null,
                    'name' => $name ?? '',
                    'type' => $type,
                    'description' => ProductImportSchema::cleanString($raw['description'] ?? null),
                    'brand_id' => $brandId,
                    'pending_brand_key' => $pendingBrandKey,
                    'category_ids' => array_values(array_unique($categoryIds)),
                    'pending_category_keys' => array_values(array_unique($pendingCategoryKeys)),
                    'supplier_ids' => array_values(array_unique($supplierIds)),
                    'modifier_group_ids' => $modifierGroupIds,
                    'base_unit_id' => $baseUnit !== null ? (int) $baseUnit['id'] : null,
                    'base_unit_code' => $baseUnit['code'] ?? $baseUnitRaw,
                    'is_taxable' => $isTaxable,
                    'tax_id' => $taxId,
                    'tax_rate' => $taxRate,
                    'track_stock' => $trackStock,
                    'can_be_sold' => $canBeSold,
                    'can_be_purchased' => $canBePurchased,
                    'send_to_kitchen' => $sendToKitchen,
                    'min_stock' => $minStock,
                    'weight' => $weight,
                    'is_active' => $isActive,
                    'branch_allocation_specified' => $branchAllocationSpecified,
                    'branch_ids' => $allocatedBranchIds,
                    'assortment_group_ids' => $assortmentGroupIds,
                    'shared_additional_units' => [], // unit_id => ['unit_id', 'conversion_value', 'source_row']
                    'variants' => [],
                ];
            } else {
                // Cek konsistensi header produk dalam satu product_group_key
                $group = &$parsedGroups[$groupKey];
                if ($name !== null && ProductImportSchema::normalizeLookupKey($group['name']) !== ProductImportSchema::normalizeLookupKey($name)) {
                    $addError($productSheetName, $rowNum, 'name', $identifier, "Nama produk pada product_group_key '{$groupKeyRaw}' harus sama dengan baris {$group['first_row']} ('{$group['name']}').");
                }
                if ($group['type'] !== $type) {
                    $addError($productSheetName, $rowNum, 'type', $identifier, "Jenis produk pada product_group_key '{$groupKeyRaw}' harus sama dengan baris {$group['first_row']}.");
                }
                if ($baseUnit !== null && $group['base_unit_id'] !== null && $group['base_unit_id'] !== (int) $baseUnit['id']) {
                    $addError($productSheetName, $rowNum, 'base_unit_code', $identifier, "Semua varian dalam product_group_key '{$groupKeyRaw}' harus menggunakan satuan dasar yang sama.");
                }
                if ($existingVariant !== null) {
                    if ($group['existing_product_id'] === null) {
                        $group['existing_product_id'] = $existingVariant['product_id'];
                        $group['existing_product_type'] = $existingVariant['product_type'];
                    } elseif ($group['existing_product_id'] !== $existingVariant['product_id']) {
                        $addError($productSheetName, $rowNum, 'product_group_key', $identifier, "SKU '{$sku}' milik produk existing yang berbeda dari SKU lain dalam product_group_key '{$groupKeyRaw}'.");
                    }
                }
                $group['branch_allocation_specified'] = $group['branch_allocation_specified'] || $branchAllocationSpecified;
                $group['branch_ids'] = array_values(array_unique([...$group['branch_ids'], ...$allocatedBranchIds]));
                $group['assortment_group_ids'] = array_values(array_unique([...$group['assortment_group_ids'], ...$assortmentGroupIds]));
                $group['modifier_group_ids'] = array_values(array_unique([...$group['modifier_group_ids'], ...$modifierGroupIds]));
                unset($group);
            }

            $variantIndex = count($parsedGroups[$groupKey]['variants']);
            $parsedGroups[$groupKey]['variants'][] = [
                'row_number' => $rowNum,
                'existing_variant_id' => $existingVariant['variant_id'] ?? null,
                'sku' => $sku ?? '',
                'sku_lower' => $skuLower ?? '',
                'name' => $variantName,
                'is_default' => $isDefaultBool,
                'barcode' => $barcode,
                'cost' => $cost,
                'default_price' => $defaultPrice,
                'branch_allocation_specified' => $branchAllocationSpecified,
                'branch_ids' => $allocatedBranchIds,
                'assortment_group_ids' => $assortmentGroupIds,
                'additional_units' => [], // unit_id => ['unit_id', 'conversion_value', 'barcode', 'cost', 'default_price']
                'special_prices' => [],
            ];

            if ($skuLower !== null) {
                $skuToGroupKey[$skuLower] = [
                    'group_key' => $groupKey,
                    'variant_index' => $variantIndex,
                    'row_number' => $rowNum,
                ];
            }
        }

        // 4. Validasi aturan per grup (varian default, nama varian, lock type/conversion untuk upsert)
        foreach ($parsedGroups as $groupKey => &$group) {
            $variantCount = count($group['variants']);
            $explicitDefaults = 0;
            foreach ($group['variants'] as $idx => &$variant) {
                if ($variantCount > 1 && ($variant['name'] === null || $variant['name'] === '')) {
                    $addError($productSheetName, $variant['row_number'], 'variant_name', $variant['sku'], 'Nama varian wajib diisi untuk produk yang memiliki lebih dari 1 varian.');
                }
                if ($variant['is_default'] === true) {
                    $explicitDefaults++;
                }
            }
            unset($variant);

            if ($explicitDefaults > 1) {
                $addError($productSheetName, $group['first_row'], 'is_default_variant', $group['group_key'], 'Hanya satu varian yang boleh ditandai sebagai is_default_variant = YA dalam satu produk.');
            } elseif ($explicitDefaults === 0 && $variantCount > 0) {
                $group['variants'][0]['is_default'] = true;
            }
            foreach ($group['variants'] as &$variant) {
                $variant['is_default'] = (bool) ($variant['is_default'] ?? false);
            }
            unset($variant);

            // Upsert lock check: perubahan tipe produk & satuan dasar pada produk existing
            if ($group['existing_product_id'] !== null) {
                $existingProductId = (int) $group['existing_product_id'];
                if ($group['existing_product_type'] !== null && $group['type'] !== $group['existing_product_type']) {
                    $lockReason = $this->productService->resolveTypeChangeLockReason($existingProductId, $merchantId);
                    if ($lockReason !== null) {
                        $addError($productSheetName, $group['first_row'], 'type', $group['group_key'], $lockReason);
                    }
                }

                $existingConvs = $existingProductConversions[$existingProductId] ?? [];
                $existingBaseUnitId = null;
                foreach ($existingConvs as $conv) {
                    if ($conv['is_base']) {
                        $existingBaseUnitId = (int) $conv['unit_id'];
                        break;
                    }
                }

                if ($existingBaseUnitId !== null && $group['base_unit_id'] !== null && $existingBaseUnitId !== (int) $group['base_unit_id']) {
                    $existingVariantIds = $this->existingVariantIdsForProduct($merchantId, $existingProductId);
                    $convLockReason = $this->variantUnitService->resolveConversionLockReason($merchantId, $existingVariantIds);
                    if ($convLockReason !== null) {
                        $addError($productSheetName, $group['first_row'], 'base_unit_code', $group['group_key'], $convLockReason);
                    }
                }
            }
        }
        unset($group);

        // 5. Parse & validasi Sheet 2: Satuan Tambahan
        $seenSkuAdditionalUnits = [];
        foreach ($unitRows as $entry) {
            $rowNum = $entry['row_number'];
            $raw = $entry['data'];

            $sku = ProductImportSchema::cleanString($raw['sku'] ?? null);
            $unitRaw = ProductImportSchema::cleanString($raw['unit_code'] ?? null);
            $identifier = $sku ?? "Baris {$rowNum}";

            if ($sku === null) {
                $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'sku', $identifier, 'SKU wajib diisi pada sheet Satuan Tambahan.');

                continue;
            }

            $skuLower = ProductImportSchema::normalizeLookupKey($sku);
            $inSheet1 = isset($skuToGroupKey[$skuLower]);
            $existingVar = (! $inSheet1 && $mode === ProductImportMode::UpsertBySku)
                ? ($existingVariantsBySku[$skuLower] ?? null)
                : null;

            if (! $inSheet1 && $existingVar === null) {
                $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'sku', $sku, "SKU '{$sku}' tidak ditemukan pada sheet Produk & Varian.");

                continue;
            }

            if ($unitRaw === null) {
                $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'unit_code', $sku, 'Kode satuan (unit_code) wajib diisi.');

                continue;
            }

            $uKey = ProductImportSchema::normalizeLookupKey($unitRaw);
            $unitMatch = $lookups['units']['by_code'][$uKey] ?? $lookups['units']['by_name'][$uKey] ?? null;
            if ($unitMatch === null) {
                $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'unit_code', $sku, "Satuan '{$unitRaw}' tidak ditemukan di master Satuan aktif.");

                continue;
            }
            $unitId = (int) $unitMatch['id'];

            if (! $inSheet1 && $existingVar !== null) {
                $existingVariantId = (int) $existingVar['variant_id'];
                $existingProductId = (int) $existingVar['product_id'];
                $existingVarUnits = $existingUnitsByVariant[$existingVariantId] ?? [];
                $existingBaseUnit = collect($existingVarUnits)->firstWhere('is_base', true);
                $existingBaseUnitId = $existingBaseUnit !== null ? (int) $existingBaseUnit['unit_id'] : null;

                if ($existingBaseUnitId === $unitId) {
                    $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'unit_code', $sku, "Satuan tambahan '{$unitRaw}' tidak boleh sama dengan satuan dasar produk.");

                    continue;
                }

                $dupUnitKey = "{$skuLower}:{$unitId}";
                if (isset($seenSkuAdditionalUnits[$dupUnitKey])) {
                    $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'unit_code', $sku, "Satuan tambahan '{$unitRaw}' untuk SKU '{$sku}' duplikat dengan baris {$seenSkuAdditionalUnits[$dupUnitKey]}.");

                    continue;
                }
                $seenSkuAdditionalUnits[$dupUnitKey] = $rowNum;

                $convParsed = ProductImportSchema::parseNumeric($raw['conversion_value'] ?? null, 4);
                if ($convParsed === null || $convParsed === 'invalid' || (float) $convParsed <= 0) {
                    $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'conversion_value', $sku, 'Nilai konversi (conversion_value) wajib berupa angka lebih besar dari 0.');

                    continue;
                }

                $existingConvs = $existingProductConversions[$existingProductId] ?? [];
                if (isset($existingConvs[$unitId]) && abs((float) $existingConvs[$unitId]['conversion_value'] - (float) $convParsed) > 0.00005) {
                    $existingVariantIds = $this->existingVariantIdsForProduct($merchantId, $existingProductId);
                    $convLockReason = $this->variantUnitService->resolveConversionLockReason($merchantId, $existingVariantIds);
                    if ($convLockReason !== null) {
                        $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'conversion_value', $sku, $convLockReason);
                    }
                }

                $baseCostFallback = (float) ($existingBaseUnit['cost'] ?? 0);
                $costParsed = ProductImportSchema::parseNumeric($raw['cost'] ?? null, 2);
                if ($costParsed === 'invalid' || ($costParsed !== null && (float) $costParsed < 0)) {
                    $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'cost', $sku, 'Harga modal (cost) harus berupa angka >= 0.');
                    $costParsed = null;
                }
                $unitCost = $costParsed ?? number_format(round($baseCostFallback * (float) $convParsed, 2, PHP_ROUND_HALF_UP), 2, '.', '');

                $priceParsed = ProductImportSchema::parseNumeric($raw['default_price'] ?? null, 2);
                if ($priceParsed === 'invalid' || ($priceParsed !== null && (float) $priceParsed < 0)) {
                    $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'default_price', $sku, 'Harga jual (default_price) harus berupa angka >= 0.');
                    $priceParsed = '0.00';
                }
                $unitPrice = $priceParsed ?? '0.00';

                $barcode = ProductImportSchema::cleanString($raw['barcode'] ?? null);
                if ($barcode !== null) {
                    if (mb_strlen($barcode) > 255) {
                        $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'barcode', $sku, 'Barcode maksimal 255 karakter.');
                    } else {
                        $this->validateBarcode(
                            barcode: $barcode,
                            sheetName: ProductImportSchema::SHEET_ADDITIONAL_UNITS,
                            rowNumber: $rowNum,
                            identifier: $sku,
                            mode: $mode,
                            existingVariantId: $existingVariantId,
                            unitId: $unitId,
                            seenBarcodes: $seenBarcodes,
                            existingBarcodes: $existingBarcodes,
                            addError: $addError,
                        );
                    }
                }

                $standaloneAdditionalUnits[] = [
                    'product_id' => $existingProductId,
                    'product_variant_id' => $existingVariantId,
                    'unit_id' => $unitId,
                    'conversion_value' => $convParsed,
                    'barcode' => $barcode,
                    'cost' => $unitCost,
                    'default_price' => $unitPrice,
                ];
                $standaloneAddedUnitsBySku[$skuLower][$unitId] = [
                    'conversion_value' => $convParsed,
                    'cost' => $unitCost,
                ];

                continue;
            }

            $ref = $skuToGroupKey[$skuLower];
            $group = &$parsedGroups[$ref['group_key']];
            $variant = &$group['variants'][$ref['variant_index']];

            if ($group['base_unit_id'] === $unitId) {
                $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'unit_code', $sku, "Satuan tambahan '{$unitRaw}' tidak boleh sama dengan satuan dasar produk.");
                unset($variant, $group);

                continue;
            }

            $dupUnitKey = "{$skuLower}:{$unitId}";
            if (isset($seenSkuAdditionalUnits[$dupUnitKey])) {
                $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'unit_code', $sku, "Satuan tambahan '{$unitRaw}' untuk SKU '{$sku}' duplikat dengan baris {$seenSkuAdditionalUnits[$dupUnitKey]}.");
                unset($variant, $group);

                continue;
            }
            $seenSkuAdditionalUnits[$dupUnitKey] = $rowNum;

            $convParsed = ProductImportSchema::parseNumeric($raw['conversion_value'] ?? null, 4);
            if ($convParsed === null || $convParsed === 'invalid' || (float) $convParsed <= 0) {
                $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'conversion_value', $sku, 'Nilai konversi (conversion_value) wajib berupa angka lebih besar dari 0.');
                unset($variant, $group);

                continue;
            }

            // Konsistensi nilai konversi lintas varian dalam satu produk
            if (isset($group['shared_additional_units'][$unitId])) {
                $existingConvValue = (float) $group['shared_additional_units'][$unitId]['conversion_value'];
                if (abs($existingConvValue - (float) $convParsed) > 0.00005) {
                    $addError(
                        ProductImportSchema::SHEET_ADDITIONAL_UNITS,
                        $rowNum,
                        'conversion_value',
                        $sku,
                        "Nilai konversi satuan '{$unitRaw}' ({$convParsed}) berbeda dengan varian lain pada produk yang sama ({$group['shared_additional_units'][$unitId]['conversion_value']})."
                    );
                }
            } else {
                // Jika produk existing sudah punya konversi berbeda dan terkunci transaksi, tolak
                if ($group['existing_product_id'] !== null) {
                    $existingConvs = $existingProductConversions[(int) $group['existing_product_id']] ?? [];
                    if (isset($existingConvs[$unitId]) && abs((float) $existingConvs[$unitId]['conversion_value'] - (float) $convParsed) > 0.00005) {
                        $existingVariantIds = $this->existingVariantIdsForProduct($merchantId, (int) $group['existing_product_id']);
                        $convLockReason = $this->variantUnitService->resolveConversionLockReason($merchantId, $existingVariantIds);
                        if ($convLockReason !== null) {
                            $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'conversion_value', $sku, $convLockReason);
                        }
                    }
                }

                $group['shared_additional_units'][$unitId] = [
                    'unit_id' => $unitId,
                    'conversion_value' => $convParsed,
                    'source_row' => $rowNum,
                ];
            }

            $costParsed = ProductImportSchema::parseNumeric($raw['cost'] ?? null, 2);
            if ($costParsed === 'invalid' || ($costParsed !== null && (float) $costParsed < 0)) {
                $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'cost', $sku, 'Harga modal (cost) harus berupa angka >= 0.');
                $costParsed = null;
            }
            $unitCost = $costParsed ?? number_format(round((float) $variant['cost'] * (float) $convParsed, 2, PHP_ROUND_HALF_UP), 2, '.', '');

            $priceParsed = ProductImportSchema::parseNumeric($raw['default_price'] ?? null, 2);
            if ($priceParsed === 'invalid' || ($priceParsed !== null && (float) $priceParsed < 0)) {
                $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'default_price', $sku, 'Harga jual (default_price) harus berupa angka >= 0.');
                $priceParsed = '0.00';
            }
            $unitPrice = $priceParsed ?? '0.00';

            $barcode = ProductImportSchema::cleanString($raw['barcode'] ?? null);
            if ($barcode !== null) {
                if (mb_strlen($barcode) > 255) {
                    $addError(ProductImportSchema::SHEET_ADDITIONAL_UNITS, $rowNum, 'barcode', $sku, 'Barcode maksimal 255 karakter.');
                } else {
                    $this->validateBarcode(
                        barcode: $barcode,
                        sheetName: ProductImportSchema::SHEET_ADDITIONAL_UNITS,
                        rowNumber: $rowNum,
                        identifier: $sku,
                        mode: $mode,
                        existingVariantId: $variant['existing_variant_id'],
                        unitId: $unitId,
                        seenBarcodes: $seenBarcodes,
                        existingBarcodes: $existingBarcodes,
                        addError: $addError,
                    );
                }
            }

            $variant['additional_units'][$unitId] = [
                'unit_id' => $unitId,
                'conversion_value' => $convParsed,
                'barcode' => $barcode,
                'cost' => $unitCost,
                'default_price' => $unitPrice,
            ];

            unset($variant, $group);
        }

        // Propagasi shared_additional_units ke semua varian saudara agar 100% selaras dengan ProductService
        foreach ($parsedGroups as &$group) {
            if ($group['shared_additional_units'] === []) {
                continue;
            }
            foreach ($group['variants'] as &$variant) {
                foreach ($group['shared_additional_units'] as $unitId => $sharedUnit) {
                    if (! isset($variant['additional_units'][$unitId])) {
                        $variant['additional_units'][$unitId] = [
                            'unit_id' => $unitId,
                            'conversion_value' => $sharedUnit['conversion_value'],
                            'barcode' => null,
                            'cost' => number_format(round((float) $variant['cost'] * (float) $sharedUnit['conversion_value'], 2, PHP_ROUND_HALF_UP), 2, '.', ''),
                            'default_price' => '0.00',
                        ];
                    }
                }
            }
            unset($variant);
        }
        unset($group);

        // 6. Parse & validasi Sheet 3: Harga Khusus
        $seenPriceRules = [];
        foreach ($priceRows as $entry) {
            $rowNum = $entry['row_number'];
            $raw = $entry['data'];

            $sku = ProductImportSchema::cleanString($raw['sku'] ?? null);
            $unitRaw = ProductImportSchema::cleanString($raw['unit_code'] ?? null);
            $identifier = $sku ?? "Baris {$rowNum}";

            if ($sku === null) {
                $addError(ProductImportSchema::SHEET_SPECIAL_PRICES, $rowNum, 'sku', $identifier, 'SKU wajib diisi pada sheet Harga Khusus.');

                continue;
            }

            $skuLower = ProductImportSchema::normalizeLookupKey($sku);
            $inSheet1 = isset($skuToGroupKey[$skuLower]);
            $existingVar = (! $inSheet1 && $mode === ProductImportMode::UpsertBySku)
                ? ($existingVariantsBySku[$skuLower] ?? null)
                : null;

            if (! $inSheet1 && $existingVar === null) {
                $addError(ProductImportSchema::SHEET_SPECIAL_PRICES, $rowNum, 'sku', $sku, "SKU '{$sku}' tidak ditemukan pada sheet Produk & Varian.");

                continue;
            }

            if ($unitRaw === null) {
                $addError(ProductImportSchema::SHEET_SPECIAL_PRICES, $rowNum, 'unit_code', $sku, 'Kode satuan (unit_code) wajib diisi.');

                continue;
            }

            $uKey = ProductImportSchema::normalizeLookupKey($unitRaw);
            $unitMatch = $lookups['units']['by_code'][$uKey] ?? $lookups['units']['by_name'][$uKey] ?? null;
            if ($unitMatch === null) {
                $addError(ProductImportSchema::SHEET_SPECIAL_PRICES, $rowNum, 'unit_code', $sku, "Satuan '{$unitRaw}' tidak ditemukan di master Satuan aktif.");

                continue;
            }
            $unitId = (int) $unitMatch['id'];

            $isValidUnitForSku = false;
            if ($inSheet1) {
                $ref = $skuToGroupKey[$skuLower];
                $group = &$parsedGroups[$ref['group_key']];
                $variant = &$group['variants'][$ref['variant_index']];
                $isValidUnitForSku = ($group['base_unit_id'] === $unitId) || isset($variant['additional_units'][$unitId]);
            } elseif ($existingVar !== null) {
                $existingVariantId = (int) $existingVar['variant_id'];
                $existingVarUnits = $existingUnitsByVariant[$existingVariantId] ?? [];
                $isValidUnitForSku = isset($existingVarUnits[$unitId]) || isset($standaloneAddedUnitsBySku[$skuLower][$unitId]);
            }

            if (! $isValidUnitForSku) {
                $addError(ProductImportSchema::SHEET_SPECIAL_PRICES, $rowNum, 'unit_code', $sku, "Satuan '{$unitRaw}' bukan satuan dasar maupun satuan tambahan yang terdaftar untuk SKU '{$sku}'.");
                if ($inSheet1) {
                    unset($variant, $group);
                }

                continue;
            }

            $priceListId = null;
            $priceListRaw = ProductImportSchema::cleanString($raw['price_list_code'] ?? null);
            if ($priceListRaw !== null) {
                $plKey = ProductImportSchema::normalizeLookupKey($priceListRaw);
                $plMatch = $lookups['price_lists']['by_code'][$plKey] ?? $lookups['price_lists']['by_name'][$plKey] ?? null;
                if ($plMatch === null) {
                    $addError(ProductImportSchema::SHEET_SPECIAL_PRICES, $rowNum, 'price_list_code', $sku, "Daftar harga '{$priceListRaw}' tidak ditemukan atau tidak aktif.");
                } else {
                    $priceListId = (int) $plMatch['id'];
                }
            }

            $branchId = null;
            $branchRaw = ProductImportSchema::cleanString($raw['branch_code'] ?? null);
            if ($branchRaw !== null) {
                $brKey = ProductImportSchema::normalizeLookupKey($branchRaw);
                $brMatch = $lookups['branches']['by_code'][$brKey] ?? $lookups['branches']['by_name'][$brKey] ?? null;
                if ($brMatch === null) {
                    $addError(ProductImportSchema::SHEET_SPECIAL_PRICES, $rowNum, 'branch_code', $sku, "Cabang '{$branchRaw}' tidak ditemukan atau tidak aktif.");
                } else {
                    $branchId = (int) $brMatch['id'];
                }
            }

            $minQty = ProductImportSchema::parseNumeric($raw['min_qty'] ?? null, 4);
            if ($minQty === 'invalid' || ($minQty !== null && (float) $minQty < 1)) {
                $addError(ProductImportSchema::SHEET_SPECIAL_PRICES, $rowNum, 'min_qty', $sku, 'Jumlah minimum (min_qty) harus berupa angka >= 1.');
                $minQty = '1.0000';
            }
            $minQty ??= '1.0000';

            $pricingModeRaw = ProductImportSchema::cleanString($raw['pricing_mode'] ?? null);
            $pricingMode = $pricingModeRaw !== null ? mb_strtolower($pricingModeRaw) : 'fixed';
            if (! in_array($pricingMode, self::ALLOWED_PRICING_MODES, true)) {
                $addError(ProductImportSchema::SHEET_SPECIAL_PRICES, $rowNum, 'pricing_mode', $sku, "Mode harga '{$pricingModeRaw}' tidak valid. Gunakan: fixed, margin, atau follow_center.");
                $pricingMode = 'fixed';
            }

            $priceValue = ProductImportSchema::parseNumeric($raw['price'] ?? null, 2);
            if ($priceValue === null || $priceValue === 'invalid' || (float) $priceValue < 0) {
                $addError(ProductImportSchema::SHEET_SPECIAL_PRICES, $rowNum, 'price', $sku, 'Harga (price) wajib berupa angka >= 0.');
                $priceValue = '0.00';
            }
            if ($pricingMode === 'margin' && (float) $priceValue > 10000) {
                $addError(ProductImportSchema::SHEET_SPECIAL_PRICES, $rowNum, 'price', $sku, 'Nilai markup persen untuk mode margin maksimal 10000.');
            }

            $ruleKey = sprintf('%s:%d:%s:%s:%s', $skuLower, $unitId, $priceListId ?? 'null', $branchId ?? 'null', $minQty);
            if (isset($seenPriceRules[$ruleKey])) {
                $addError(
                    ProductImportSchema::SHEET_SPECIAL_PRICES,
                    $rowNum,
                    'min_qty',
                    $sku,
                    "Aturan harga khusus duplikat dengan baris {$seenPriceRules[$ruleKey]} untuk kombinasi SKU, satuan, daftar harga, cabang, dan min_qty yang sama."
                );
            } else {
                $seenPriceRules[$ruleKey] = $rowNum;
            }

            $priceEntry = [
                'unit_id' => $unitId,
                'price_list_id' => $priceListId,
                'branch_id' => $branchId,
                'min_qty' => $minQty,
                'pricing_mode' => $pricingMode,
                'price' => $priceValue,
                'reason' => ProductImportSchema::cleanString($raw['reason'] ?? null),
            ];

            if ($inSheet1) {
                $variant['special_prices'][] = $priceEntry;
                unset($variant, $group);
            } elseif ($existingVar !== null) {
                $standaloneSpecialPrices[] = [
                    ...$priceEntry,
                    'product_variant_id' => (int) $existingVar['variant_id'],
                ];
            }
        }

        // 7. Parse & validasi Sheet 4: Stok Awal (Opsional — terikat entitlement inventory & izin saldo awal)
        $parsedOpeningStocks = [];
        if ($openingStockRows !== []) {
            $canProcessOpeningStock = $this->assertOpeningStockAccess(
                merchantId: $merchantId,
                actorUserId: $actorUserId,
                autoPost: $autoPostOpeningStock,
                addError: $addError,
            );

            $accessibleWarehouseIds = $canProcessOpeningStock
                ? $this->resolveAccessibleWarehouseIds($merchantId, $actorUserId)
                : null;

            $seenOpeningStockKeys = [];
            foreach ($openingStockRows as $entry) {
                $rowNum = $entry['row_number'];
                $raw = $entry['data'];

                $sku = ProductImportSchema::cleanString($raw['sku'] ?? null);
                $unitRaw = ProductImportSchema::cleanString($raw['unit_code'] ?? null);
                $warehouseRaw = ProductImportSchema::cleanString($raw['warehouse_code'] ?? null);
                $identifier = $sku ?? "Baris {$rowNum}";

                if ($sku === null) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'sku', $identifier, 'SKU wajib diisi pada sheet Stok Awal.');

                    continue;
                }

                $skuLower = ProductImportSchema::normalizeLookupKey($sku);
                $inSheet1 = isset($skuToGroupKey[$skuLower]);
                $existingVar = (! $inSheet1 && $mode === ProductImportMode::UpsertBySku)
                    ? ($existingVariantsBySku[$skuLower] ?? null)
                    : null;

                if (! $inSheet1 && $existingVar === null) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'sku', $sku, "SKU '{$sku}' tidak ditemukan pada sheet Produk & Varian.");

                    continue;
                }

                if ($inSheet1) {
                    $ref = $skuToGroupKey[$skuLower];
                    $group = $parsedGroups[$ref['group_key']];
                    $variant = $group['variants'][$ref['variant_index']];
                    $productType = (string) $group['type'];
                    $trackStockFlag = (bool) $group['track_stock'];
                } else {
                    $productType = (string) $existingVar['product_type'];
                    $trackStockFlag = (bool) $existingVar['track_stock'];
                }

                if ($productType === 'service' || ! $trackStockFlag) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'sku', $sku, "Produk '{$sku}' bertipe jasa atau tidak melacak stok sehingga tidak dapat diisi saldo awal.");

                    continue;
                }

                if ($unitRaw === null) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'unit_code', $sku, 'Kode satuan (unit_code) wajib diisi.');

                    continue;
                }

                $uKey = ProductImportSchema::normalizeLookupKey($unitRaw);
                $unitMatch = $lookups['units']['by_code'][$uKey] ?? $lookups['units']['by_name'][$uKey] ?? null;
                if ($unitMatch === null) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'unit_code', $sku, "Satuan '{$unitRaw}' tidak ditemukan di master Satuan aktif.");

                    continue;
                }
                $unitId = (int) $unitMatch['id'];

                $fallbackCost = '0.00';
                $conversionRate = '1.0000';
                if ($inSheet1) {
                    $isBaseUnit = $group['base_unit_id'] === $unitId;
                    $addUnit = $variant['additional_units'][$unitId] ?? null;
                    if (! $isBaseUnit && $addUnit === null) {
                        $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'unit_code', $sku, "Satuan '{$unitRaw}' bukan satuan dasar maupun satuan tambahan yang terdaftar untuk SKU '{$sku}'.");

                        continue;
                    }
                    $fallbackCost = $isBaseUnit ? (string) $variant['cost'] : (string) $addUnit['cost'];
                    $conversionRate = $isBaseUnit ? '1.0000' : (string) $addUnit['conversion_value'];
                } else {
                    $existingVarId = (int) $existingVar['variant_id'];
                    $existingVarUnits = $existingUnitsByVariant[$existingVarId] ?? [];
                    $matchedExistingUnit = $existingVarUnits[$unitId] ?? null;
                    $matchedAddedUnit = $standaloneAddedUnitsBySku[$skuLower][$unitId] ?? null;

                    if ($matchedExistingUnit === null && $matchedAddedUnit === null) {
                        $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'unit_code', $sku, "Satuan '{$unitRaw}' bukan satuan dasar maupun satuan tambahan yang terdaftar untuk SKU '{$sku}'.");

                        continue;
                    }

                    if ($matchedAddedUnit !== null) {
                        $fallbackCost = (string) $matchedAddedUnit['cost'];
                        $conversionRate = (string) $matchedAddedUnit['conversion_value'];
                    } else {
                        $fallbackCost = (string) ($matchedExistingUnit['cost'] ?? '0.00');
                        $conversionRate = (string) ($matchedExistingUnit['conversion_value'] ?? '1.0000');
                    }
                }

                if ($warehouseRaw === null) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'warehouse_code', $sku, 'Kode lokasi stok/gudang (warehouse_code) wajib diisi.');

                    continue;
                }

                $whKey = ProductImportSchema::normalizeLookupKey($warehouseRaw);
                $whMatch = $lookups['warehouses']['by_code'][$whKey] ?? $lookups['warehouses']['by_name'][$whKey] ?? null;
                if ($whMatch === null) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'warehouse_code', $sku, "Lokasi stok/gudang '{$warehouseRaw}' tidak ditemukan atau tidak aktif.");

                    continue;
                }
                $warehouseId = (int) $whMatch['id'];

                if ($accessibleWarehouseIds !== null && ! in_array($warehouseId, $accessibleWarehouseIds, true)) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'warehouse_code', $sku, "Anda tidak memiliki akses cabang ke lokasi stok/gudang '{$warehouseRaw}'.");

                    continue;
                }

                $dupKey = "{$skuLower}:{$warehouseId}";
                if (isset($seenOpeningStockKeys[$dupKey])) {
                    $addError(
                        ProductImportSchema::SHEET_OPENING_STOCK,
                        $rowNum,
                        'sku',
                        $sku,
                        "SKU '{$sku}' pada lokasi '{$warehouseRaw}' duplikat dengan baris {$seenOpeningStockKeys[$dupKey]}. Gabungkan ke dalam 1 baris per SKU per lokasi."
                    );

                    continue;
                }
                $seenOpeningStockKeys[$dupKey] = $rowNum;

                $qtyParsed = ProductImportSchema::parseNumeric($raw['quantity'] ?? null, 4);
                if ($qtyParsed === null || $qtyParsed === 'invalid' || (float) $qtyParsed <= 0) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'quantity', $sku, 'Jumlah saldo awal (quantity) wajib berupa angka lebih besar dari 0.');

                    continue;
                }

                $costParsed = ProductImportSchema::parseNumeric($raw['unit_cost'] ?? null, 4);
                if ($costParsed === 'invalid' || ($costParsed !== null && (float) $costParsed < 0)) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'unit_cost', $sku, 'Harga modal satuan (unit_cost) harus berupa angka >= 0.');
                    $costParsed = null;
                }

                $unitCost = $costParsed ?? number_format(round((float) $fallbackCost, 4, PHP_ROUND_HALF_UP), 4, '.', '');

                $batchNumber = ProductImportSchema::cleanString($raw['batch_number'] ?? null);
                if ($batchNumber !== null && mb_strlen($batchNumber) > 80) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'batch_number', $sku, 'Nomor batch (batch_number) maksimal 80 karakter.');
                }

                $expiryDate = ProductImportSchema::parseDate($raw['expiry_date'] ?? null);
                if ($expiryDate === 'invalid') {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'expiry_date', $sku, 'Format tanggal kedaluwarsa (expiry_date) tidak valid. Gunakan format YYYY-MM-DD.');
                    $expiryDate = null;
                }

                $notes = ProductImportSchema::cleanString($raw['notes'] ?? null);
                if ($notes !== null && mb_strlen($notes) > 255) {
                    $addError(ProductImportSchema::SHEET_OPENING_STOCK, $rowNum, 'notes', $sku, 'Catatan saldo awal (notes) maksimal 255 karakter.');
                }

                $parsedOpeningStocks[] = [
                    'row_number' => $rowNum,
                    'sku' => $sku,
                    'sku_lower' => $skuLower,
                    'existing_variant_id' => $existingVar !== null ? (int) $existingVar['variant_id'] : null,
                    'unit_id' => $unitId,
                    'warehouse_id' => $warehouseId,
                    'warehouse_code' => $whMatch['code'],
                    'warehouse_name' => $whMatch['name'],
                    'unit_quantity' => (float) $qtyParsed,
                    'conversion_rate' => (float) $conversionRate,
                    'unit_cost' => (float) $unitCost,
                    'batch_number' => $batchNumber,
                    'expiry_date' => $expiryDate,
                    'notes' => $notes,
                ];
            }
        }

        // 8. Cek kuota paket max_products
        $newProductsCount = 0;
        foreach ($parsedGroups as $group) {
            if ($group['existing_product_id'] === null) {
                $newProductsCount++;
            }
        }

        $quotaInfo = $this->checkQuota($merchantId, $newProductsCount);
        if (! $quotaInfo['is_unlimited'] && $quotaInfo['projected_used'] > $quotaInfo['effective_limit']) {
            $remaining = max(0, $quotaInfo['effective_limit'] - $quotaInfo['used']);
            $addError(
                'Kuota Paket',
                0,
                'max_products',
                null,
                "Jumlah produk baru ({$newProductsCount}) melebihi sisa kuota paket Anda ({$remaining} dari batas {$quotaInfo['effective_limit']} produk; terpakai saat ini {$quotaInfo['used']})."
            );
        }

        return $this->buildResult(
            errors: $errors,
            groups: array_values($parsedGroups),
            openingStocks: $parsedOpeningStocks,
            pendingCategories: $pendingCategories,
            pendingBrands: $pendingBrands,
            merchantId: $merchantId,
            productRows: $productRows,
            unitRows: $unitRows,
            priceRows: $priceRows,
            openingStockRows: $openingStockRows,
            quotaInfo: $quotaInfo,
            standaloneUpdates: [
                'additional_units' => $standaloneAdditionalUnits,
                'special_prices' => $standaloneSpecialPrices,
            ],
        );
    }

    /**
     * @param  array<string, array{sheet: string, row: int, sku: string}>  $seenBarcodes
     * @param  array<string, array{product_variant_id: int, unit_id: int}>  $existingBarcodes
     * @param  callable(string, int, ?string, ?string, string): void  $addError
     */
    private function validateBarcode(
        string $barcode,
        string $sheetName,
        int $rowNumber,
        string $identifier,
        ProductImportMode $mode,
        ?int $existingVariantId,
        int $unitId,
        array &$seenBarcodes,
        array $existingBarcodes,
        callable $addError,
    ): void {
        $barcodeLower = ProductImportSchema::normalizeLookupKey($barcode);

        if (isset($seenBarcodes[$barcodeLower])) {
            $prev = $seenBarcodes[$barcodeLower];
            $addError(
                $sheetName,
                $rowNumber,
                'barcode',
                $identifier,
                "Barcode '{$barcode}' duplikat di dalam file dengan sheet '{$prev['sheet']}' baris {$prev['row']}."
            );

            return;
        }

        $seenBarcodes[$barcodeLower] = [
            'sheet' => $sheetName,
            'row' => $rowNumber,
            'sku' => $identifier,
        ];

        if (isset($existingBarcodes[$barcodeLower])) {
            $owner = $existingBarcodes[$barcodeLower];
            $isSameRecord = $mode === ProductImportMode::UpsertBySku
                && $existingVariantId !== null
                && $owner['product_variant_id'] === $existingVariantId
                && $owner['unit_id'] === $unitId;

            if (! $isSameRecord) {
                $addError(
                    $sheetName,
                    $rowNumber,
                    'barcode',
                    $identifier,
                    "Barcode '{$barcode}' sudah digunakan oleh satuan produk lain di katalog merchant ini."
                );
            }
        }
    }

    /**
     * @return array<string, array{variant_id: int, product_id: int, product_type: string, track_stock: bool}>
     */
    private function loadExistingVariantsBySku(int $merchantId): array
    {
        $rows = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->get(['pv.id as variant_id', 'pv.sku', 'p.id as product_id', 'p.type as product_type', 'p.track_stock']);

        $map = [];
        foreach ($rows as $row) {
            $map[ProductImportSchema::normalizeLookupKey((string) $row->sku)] = [
                'variant_id' => (int) $row->variant_id,
                'product_id' => (int) $row->product_id,
                'product_type' => (string) $row->product_type,
                'track_stock' => (bool) $row->track_stock,
            ];
        }

        return $map;
    }

    /**
     * @return array<int, array<int, array{unit_id: int, is_base: bool, conversion_value: string, cost: string}>>
     */
    private function loadExistingVariantUnitsByVariant(int $merchantId): array
    {
        $rows = DB::table('product_variant_units')
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->get(['product_variant_id', 'unit_id', 'is_base', 'conversion_value', 'cost']);

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->product_variant_id][(int) $row->unit_id] = [
                'unit_id' => (int) $row->unit_id,
                'is_base' => (bool) $row->is_base,
                'conversion_value' => (string) $row->conversion_value,
                'cost' => (string) $row->cost,
            ];
        }

        return $map;
    }

    /**
     * @return array<string, array{product_variant_id: int, unit_id: int}>
     */
    private function loadExistingBarcodes(int $merchantId): array
    {
        $rows = DB::table('product_variant_units')
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->whereNotNull('barcode')
            ->where('barcode', '<>', '')
            ->get(['product_variant_id', 'unit_id', 'barcode']);

        $map = [];
        foreach ($rows as $row) {
            $map[ProductImportSchema::normalizeLookupKey((string) $row->barcode)] = [
                'product_variant_id' => (int) $row->product_variant_id,
                'unit_id' => (int) $row->unit_id,
            ];
        }

        return $map;
    }

    /**
     * @return array<int, array<int, array{unit_id: int, conversion_value: float, is_base: bool}>>
     */
    private function loadExistingProductConversions(int $merchantId): array
    {
        if (! Schema::hasTable('product_unit_conversions')) {
            return [];
        }

        $rows = DB::table('product_unit_conversions')
            ->where('merchant_id', $merchantId)
            ->get(['product_id', 'unit_id', 'conversion_value', 'is_base']);

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->product_id][(int) $row->unit_id] = [
                'unit_id' => (int) $row->unit_id,
                'conversion_value' => (float) $row->conversion_value,
                'is_base' => (bool) $row->is_base,
            ];
        }

        return $map;
    }

    /**
     * @return list<int>
     */
    private function existingVariantIdsForProduct(int $merchantId, int $productId): array
    {
        return DB::table('product_variants')
            ->where('merchant_id', $merchantId)
            ->where('product_id', $productId)
            ->whereNull('deleted_at')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @return array{used: int, effective_limit: int, is_unlimited: bool, projected_used: int}
     */
    private function checkQuota(int $merchantId, int $newProductsCount): array
    {
        $used = DB::table('products')
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->count();

        $merchant = Merchant::query()->find($merchantId);
        $effectiveLimit = $merchant !== null
            ? $this->limitResolver->getEffectiveLimit($merchant, 'max_products')
            : -1;

        return [
            'used' => $used,
            'effective_limit' => $effectiveLimit,
            'is_unlimited' => $effectiveLimit === -1,
            'projected_used' => $used + $newProductsCount,
        ];
    }

    /**
     * @param  callable(string, int, ?string, ?string, string): void  $addError
     */
    private function assertOpeningStockAccess(
        int $merchantId,
        ?int $actorUserId,
        bool $autoPost,
        callable $addError,
    ): bool {
        $hasModuleTables = Schema::hasTable('modules') && Schema::hasTable('merchant_modules');
        if ($hasModuleTables && ! $this->entitlementService->isEntitled($merchantId, 'inventory')) {
            $addError(
                ProductImportSchema::SHEET_OPENING_STOCK,
                0,
                null,
                null,
                'Modul Inventori tidak aktif untuk merchant ini. Kosongkan sheet Stok Awal atau aktifkan modul Inventori terlebih dahulu.'
            );

            return false;
        }

        if ($actorUserId === null) {
            return true;
        }

        $user = User::query()->where('merchant_id', $merchantId)->find($actorUserId);
        if ($user === null) {
            $addError(
                ProductImportSchema::SHEET_OPENING_STOCK,
                0,
                null,
                null,
                'Akun pengguna tidak ditemukan untuk memvalidasi izin Saldo Awal.'
            );

            return false;
        }

        if (app()->bound(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($merchantId);
        }

        $isOwner = $user->hasRole('owner');
        $canCreateOpening = $isOwner || ($user->can('inventory.adjustment.create') && $user->can('inventory.report'));
        if (! $canCreateOpening) {
            $addError(
                ProductImportSchema::SHEET_OPENING_STOCK,
                0,
                null,
                null,
                'Anda memerlukan izin Penyesuaian Stok (inventory.adjustment.create) dan Laporan Stok (inventory.report) untuk mengimpor sheet Stok Awal.'
            );

            return false;
        }

        if ($autoPost && ! $isOwner && ! $user->can('inventory.adjustment.approve')) {
            $addError(
                ProductImportSchema::SHEET_OPENING_STOCK,
                0,
                null,
                null,
                'Anda memerlukan izin Persetujuan Penyesuaian Stok (inventory.adjustment.approve) untuk mengaktifkan opsi langsung posting Saldo Awal.'
            );

            return false;
        }

        return true;
    }

    /**
     * Kembalikan null jika user memiliki akses ke seluruh gudang merchant,
     * atau daftar warehouse_id yang terhubung ke cabang yang boleh diakses user.
     *
     * @return list<int>|null
     */
    private function resolveAccessibleWarehouseIds(int $merchantId, ?int $actorUserId): ?array
    {
        if ($actorUserId === null || ! Schema::hasTable('user_branches') || ! Schema::hasTable('branch_warehouses')) {
            return null;
        }

        $user = User::query()->where('merchant_id', $merchantId)->find($actorUserId);
        if ($user === null || $user->hasRole('owner')) {
            return null;
        }

        $branchIds = DB::table('user_branches')
            ->where('user_id', $actorUserId)
            ->pluck('branch_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($branchIds === []) {
            return null;
        }

        return DB::table('branch_warehouses as bw')
            ->join('branches as b', 'b.id', '=', 'bw.branch_id')
            ->where('bw.merchant_id', $merchantId)
            ->where('bw.is_active', true)
            ->where('b.merchant_id', $merchantId)
            ->whereNull('b.deleted_at')
            ->whereIn('b.id', $branchIds)
            ->pluck('bw.warehouse_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<array{sheet_name: string, row_number: int, column_name: ?string, identifier: ?string, message: string}>  $errors
     * @param  list<array<string, mixed>>  $groups
     * @param  list<array<string, mixed>>  $openingStocks
     * @param  array<string, string>  $pendingCategories
     * @param  array<string, string>  $pendingBrands
     * @param  list<array<string, mixed>>  $productRows
     * @param  list<array<string, mixed>>  $unitRows
     * @param  list<array<string, mixed>>  $priceRows
     * @param  list<array<string, mixed>>  $openingStockRows
     * @param  array{used: int, effective_limit: int, is_unlimited: bool, projected_used: int}|null  $quotaInfo
     * @param  array{additional_units: list<array<string, mixed>>, special_prices: list<array<string, mixed>>}  $standaloneUpdates
     * @return array<string, mixed>
     */
    private function buildResult(
        array $errors,
        array $groups,
        array $openingStocks,
        array $pendingCategories,
        array $pendingBrands,
        int $merchantId,
        array $productRows,
        array $unitRows,
        array $priceRows,
        array $openingStockRows,
        ?array $quotaInfo = null,
        array $standaloneUpdates = ['additional_units' => [], 'special_prices' => []],
    ): array {
        $newProducts = 0;
        $updatedProducts = 0;
        $newVariants = 0;
        $updatedVariants = 0;
        $additionalUnitsCount = count($standaloneUpdates['additional_units']);
        $specialPricesCount = count($standaloneUpdates['special_prices']);
        $targetedBranchIds = [];

        foreach ($groups as $group) {
            if ($group['existing_product_id'] === null) {
                $newProducts++;
            } else {
                $updatedProducts++;
            }

            foreach ($group['branch_ids'] as $bId) {
                $targetedBranchIds[$bId] = true;
            }

            foreach ($group['variants'] as $variant) {
                if ($variant['existing_variant_id'] === null) {
                    $newVariants++;
                } else {
                    $updatedVariants++;
                }
                $additionalUnitsCount += count($variant['additional_units']);
                $specialPricesCount += count($variant['special_prices']);
            }
        }

        $openingStockWarehouses = [];
        foreach ($openingStocks as $osItem) {
            $openingStockWarehouses[(int) $osItem['warehouse_id']] = true;
        }

        $quota = $quotaInfo ?? $this->checkQuota($merchantId, $newProducts);

        return [
            'errors' => $errors,
            'groups' => $groups,
            'standalone_updates' => $standaloneUpdates,
            'opening_stocks' => $openingStocks,
            'pending_categories' => array_values($pendingCategories),
            'pending_brands' => array_values($pendingBrands),
            'summary' => [
                'total_rows' => count($productRows) + count($unitRows) + count($priceRows) + count($openingStockRows),
                'product_rows' => count($productRows),
                'additional_unit_rows' => count($unitRows),
                'special_price_rows' => count($priceRows),
                'opening_stock_rows' => count($openingStockRows),
                'new_products' => $newProducts,
                'updated_products' => $updatedProducts,
                'new_variants' => $newVariants,
                'updated_variants' => $updatedVariants,
                'additional_units' => $additionalUnitsCount,
                'special_prices' => $specialPricesCount,
                'opening_stock_items' => count($openingStocks),
                'opening_stock_warehouses' => count($openingStockWarehouses),
                'branches_targeted' => count($targetedBranchIds),
                'auto_created_categories' => count($pendingCategories),
                'auto_created_brands' => count($pendingBrands),
                'errors_count' => count($errors),
                'quota' => $quota,
            ],
        ];
    }
}
