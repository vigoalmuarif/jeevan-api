<?php

declare(strict_types=1);

namespace Modules\Product\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Core\Helpers\MerchantContext;
use Modules\Product\Excel\ProductCatalogExport;
use Modules\Product\Excel\ProductImportSchema;
use Modules\Product\Models\Product;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProductCatalogExportService
{
    public function __construct(
        private readonly ProductImportLookupService $lookupService,
    ) {}

    public function exportCatalog(Request $request): BinaryFileResponse
    {
        $merchantId = $this->requireMerchant();
        $references = $this->lookupService->templateReferences($merchantId);

        $branchCodeById = [];
        $activeBranchIds = [];
        foreach ($references['branches'] as $branch) {
            $bId = (int) $branch['id'];
            $activeBranchIds[$bId] = $bId;
            $branchCodeById[$bId] = (string) ($branch['code'] !== '' ? $branch['code'] : $branch['name']);
        }
        $totalActiveBranches = count($activeBranchIds);

        $assortmentCodeById = [];
        foreach ($references['assortment_groups'] as $ag) {
            $assortmentCodeById[(int) $ag['id']] = (string) $ag['code'];
        }

        $priceListCodeById = [];
        foreach ($references['price_lists'] as $pl) {
            $priceListCodeById[(int) $pl['id']] = (string) ($pl['code'] !== '' ? $pl['code'] : $pl['name']);
        }

        $with = [
            'brand:id,name',
            'categories' => fn ($q) => $q->orderByDesc('product_categories.is_primary')->orderBy('categories.id'),
            'suppliers:id,code,name',
            'variants' => fn ($q) => $q->whereNull('deleted_at')->orderByDesc('is_default')->orderBy('id'),
            'variants.units' => fn ($q) => $q->whereNull('deleted_at')->orderByDesc('is_base')->orderBy('id'),
            'variants.units.unit:id,code,name',
            'variants.units.prices' => fn ($q) => $q->where('merchant_id', $merchantId)->where('is_active', true)->whereNull('deleted_at')->orderBy('price_list_id')->orderBy('branch_id')->orderBy('min_qty'),
        ];

        $hasTaxRelation = Schema::hasTable('taxes') && Schema::hasColumn('products', 'tax_id');
        if ($hasTaxRelation) {
            $with[] = 'tax:id,code,name,rate';
        }

        $hasModifierRelation = Schema::hasTable('modifier_groups') && Schema::hasTable('product_modifier_groups');
        if ($hasModifierRelation) {
            $with[] = 'modifierGroups:id,name';
        }

        $query = Product::query()
            ->where('merchant_id', $merchantId)
            ->with($with);

        // Filter opsional dari UI Daftar Produk / halaman Import
        $typeFilter = trim((string) ($request->input('filter.type') ?? $request->input('type') ?? ''));
        if ($typeFilter !== '') {
            $query->where('type', $typeFilter);
        }

        $isActiveFilter = $request->input('filter.is_active') ?? $request->input('is_active');
        if ($isActiveFilter !== null && $isActiveFilter !== '') {
            $query->where('is_active', filter_var($isActiveFilter, FILTER_VALIDATE_BOOLEAN));
        }

        $canBeSoldFilter = $request->input('filter.can_be_sold') ?? $request->input('can_be_sold');
        if ($canBeSoldFilter !== null && $canBeSoldFilter !== '') {
            $query->where('can_be_sold', filter_var($canBeSoldFilter, FILTER_VALIDATE_BOOLEAN));
        }

        $brandIdFilter = $request->input('filter.brand_id') ?? $request->input('brand_id');
        if (is_numeric($brandIdFilter) && (int) $brandIdFilter > 0) {
            $query->where('brand_id', (int) $brandIdFilter);
        }

        $categoryIdFilter = $request->input('filter.category_id') ?? $request->input('category_id');
        if (is_numeric($categoryIdFilter) && (int) $categoryIdFilter > 0) {
            $catId = (int) $categoryIdFilter;
            $query->whereHas('categories', fn ($q) => $q->where('categories.id', $catId));
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereHas('variants', fn ($vq) => $vq->whereRaw('LOWER(sku) LIKE ?', [$like]));
            });
        }

        $products = $query
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        // Batch-load branch overrides & assortment groups untuk semua variantId hasil query (0 N+1)
        $variantIds = $products
            ->flatMap(fn (Product $p) => $p->variants->pluck('id'))
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $includedBranchesByVariant = [];
        $assortmentsByVariant = [];

        if ($variantIds !== []) {
            if (Schema::hasTable('branch_product_overrides')) {
                foreach (array_chunk($variantIds, 500) as $idChunk) {
                    $rows = DB::table('branch_product_overrides')
                        ->where('merchant_id', $merchantId)
                        ->where('override_type', 'include')
                        ->where('is_active', true)
                        ->whereIn('product_variant_id', $idChunk)
                        ->get(['product_variant_id', 'branch_id']);

                    foreach ($rows as $row) {
                        $bId = (int) $row->branch_id;
                        if (isset($activeBranchIds[$bId])) {
                            $includedBranchesByVariant[(int) $row->product_variant_id][$bId] = $branchCodeById[$bId];
                        }
                    }
                }
            }

            if (Schema::hasTable('assortment_group_products')) {
                foreach (array_chunk($variantIds, 500) as $idChunk) {
                    $rows = DB::table('assortment_group_products')
                        ->where('merchant_id', $merchantId)
                        ->whereIn('product_variant_id', $idChunk)
                        ->get(['product_variant_id', 'assortment_group_id']);

                    foreach ($rows as $row) {
                        $agId = (int) $row->assortment_group_id;
                        if (isset($assortmentCodeById[$agId])) {
                            $assortmentsByVariant[(int) $row->product_variant_id][$agId] = $assortmentCodeById[$agId];
                        }
                    }
                }
            }
        }

        $productRows = [];
        $additionalUnitRows = [];
        $specialPriceRows = [];

        foreach ($products as $product) {
            $variants = $product->variants;
            if ($variants->isEmpty()) {
                continue;
            }

            $isMultiVariant = $variants->count() > 1;
            $groupKey = $isMultiVariant ? "GRP-{$product->id}" : '';

            $categoryCodes = $product->categories
                ->map(static fn ($cat): string => (string) ($cat->code ?: $cat->name))
                ->filter()
                ->implode(', ');

            $supplierCodes = $product->suppliers
                ->map(static fn ($sup): string => (string) ($sup->code ?: $sup->name))
                ->filter()
                ->implode(', ');

            $brandName = $product->brand?->name ?? '';
            $taxCode = $hasTaxRelation ? (string) ($product->tax?->code ?? '') : '';
            $taxRate = $product->is_taxable && $product->tax_rate !== null ? (float) $product->tax_rate : '';
            $modifierGroupNames = $hasModifierRelation
                ? $product->modifierGroups->pluck('name')->filter()->implode(', ')
                : '';

            foreach ($variants as $variant) {
                $baseUnit = $variant->units->firstWhere('is_base', true) ?? $variant->units->first();
                if ($baseUnit === null) {
                    continue;
                }

                $baseUnitCode = (string) ($baseUnit->unit?->code ?? '');
                $variantId = (int) $variant->id;

                $variantBranchMap = $includedBranchesByVariant[$variantId] ?? [];
                if ($variantBranchMap === []) {
                    $branchAllocation = 'NONE';
                } elseif ($totalActiveBranches > 0 && count($variantBranchMap) >= $totalActiveBranches) {
                    $branchAllocation = 'ALL';
                } else {
                    $branchAllocation = implode(', ', array_values($variantBranchMap));
                }

                $assortmentCodes = implode(', ', array_values($assortmentsByVariant[$variantId] ?? []));

                $productRows[] = [
                    ProductImportSchema::sanitizeExportCell($groupKey),
                    ProductImportSchema::sanitizeExportCell((string) $product->name),
                    (string) $product->type,
                    ProductImportSchema::sanitizeExportCell((string) $variant->sku),
                    ProductImportSchema::sanitizeExportCell((string) ($variant->name ?? '')),
                    $variant->is_default ? 'YA' : 'TIDAK',
                    ProductImportSchema::sanitizeExportCell($categoryCodes),
                    ProductImportSchema::sanitizeExportCell($brandName),
                    ProductImportSchema::sanitizeExportCell($baseUnitCode),
                    ProductImportSchema::sanitizeExportCell((string) ($baseUnit->barcode ?? '')),
                    round((float) $baseUnit->cost, 2),
                    round((float) $baseUnit->default_price, 2),
                    $product->is_taxable ? 'YA' : 'TIDAK',
                    ProductImportSchema::sanitizeExportCell($taxCode),
                    $taxRate,
                    $product->track_stock ? 'YA' : 'TIDAK',
                    $product->can_be_sold ? 'YA' : 'TIDAK',
                    $product->can_be_purchased ? 'YA' : 'TIDAK',
                    $product->min_stock !== null ? (float) $product->min_stock : '',
                    $product->weight !== null ? (float) $product->weight : '',
                    ProductImportSchema::sanitizeExportCell($supplierCodes),
                    ProductImportSchema::sanitizeExportCell($branchAllocation),
                    ProductImportSchema::sanitizeExportCell($assortmentCodes),
                    ($product->is_active && $variant->is_active) ? 'YA' : 'TIDAK',
                    ProductImportSchema::sanitizeExportCell((string) ($product->description ?? '')),
                    ProductImportSchema::sanitizeExportCell($modifierGroupNames),
                    ($product->send_to_kitchen ?? true) ? 'YA' : 'TIDAK',
                ];

                // Sheet 2 & Sheet 3 untuk semua satuan varian ini
                foreach ($variant->units as $variantUnit) {
                    $unitCode = (string) ($variantUnit->unit?->code ?? '');
                    if (! $variantUnit->is_base) {
                        $additionalUnitRows[] = [
                            ProductImportSchema::sanitizeExportCell((string) $variant->sku),
                            ProductImportSchema::sanitizeExportCell($unitCode),
                            (float) $variantUnit->conversion_value,
                            ProductImportSchema::sanitizeExportCell((string) ($variantUnit->barcode ?? '')),
                            round((float) $variantUnit->cost, 2),
                            round((float) $variantUnit->default_price, 2),
                        ];
                    }

                    foreach ($variantUnit->prices as $price) {
                        $plCode = $price->price_list_id !== null
                            ? ($priceListCodeById[(int) $price->price_list_id] ?? '')
                            : '';
                        $brCode = $price->branch_id !== null
                            ? ($branchCodeById[(int) $price->branch_id] ?? '')
                            : '';

                        $specialPriceRows[] = [
                            ProductImportSchema::sanitizeExportCell((string) $variant->sku),
                            ProductImportSchema::sanitizeExportCell($unitCode),
                            ProductImportSchema::sanitizeExportCell($plCode),
                            ProductImportSchema::sanitizeExportCell($brCode),
                            (float) $price->min_qty,
                            (string) ($price->pricing_mode ?: 'fixed'),
                            round((float) $price->price, 2),
                            ProductImportSchema::sanitizeExportCell((string) ($price->reason ?? '')),
                        ];
                    }
                }
            }
        }

        $filename = 'katalog-produk-'.now()->format('Ymd-His').'.xlsx';

        return Excel::download(
            new ProductCatalogExport(
                productRows: $productRows,
                additionalUnitRows: $additionalUnitRows,
                specialPriceRows: $specialPriceRows,
                references: $references,
            ),
            $filename,
        );
    }

    private function requireMerchant(): int
    {
        abort_unless(MerchantContext::check(), 403, 'Merchant context is required.');

        return (int) MerchantContext::id();
    }
}
