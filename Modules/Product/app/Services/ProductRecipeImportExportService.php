<?php

declare(strict_types=1);

namespace Modules\Product\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Core\Helpers\MerchantContext;
use Modules\Partner\Excel\PartnerExcelHelper;
use Modules\Product\Excel\ProductImportSchema;
use Modules\Product\Excel\RecipeWorkbookExport;
use Modules\Product\Models\ProductRecipe;
use Modules\Product\Models\ProductRecipeItem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProductRecipeImportExportService
{
    public function downloadTemplate(): BinaryFileResponse
    {
        $merchantId = $this->requireMerchant();
        $references = $this->loadReferences($merchantId);

        $sampleMenuSku = $references['menus'][0]['sku'] ?? 'MENU-KOPI-01';
        $sampleIngSku = $references['ingredients'][0]['sku'] ?? 'BHN-KOPI-GR';
        $sampleIngUnit = $references['ingredients'][0]['unit_code'] ?? 'GR';

        $sampleRows = [[
            $sampleMenuSku,
            1,
            'YA',
            $sampleIngSku,
            $sampleIngUnit,
            18,
            0,
            'Contoh baris takaran bahan',
            'Contoh catatan SOP resep',
        ]];

        return Excel::download(
            new RecipeWorkbookExport($sampleRows, $references),
            'template-resep-bom-'.now()->format('Ymd-His').'.xlsx',
        );
    }

    public function exportExisting(): BinaryFileResponse
    {
        $merchantId = $this->requireMerchant();
        $references = $this->loadReferences($merchantId);

        $recipes = ProductRecipe::query()
            ->where('merchant_id', $merchantId)
            ->with([
                'variant:id,sku',
                'items' => fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
                'items.ingredientUnit:id,product_variant_id,unit_id',
                'items.ingredientUnit.variant:id,sku',
                'items.ingredientUnit.unit:id,code',
            ])
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($recipes as $recipe) {
            $menuSku = trim((string) ($recipe->variant?->sku ?? ''));
            if ($menuSku === '') {
                continue;
            }

            foreach ($recipe->items as $idx => $item) {
                $ingSku = trim((string) ($item->ingredientUnit?->variant?->sku ?? ''));
                $ingUnit = trim((string) ($item->ingredientUnit?->unit?->code ?? ''));
                if ($ingSku === '' || $ingUnit === '') {
                    continue;
                }

                $rows[] = [
                    $menuSku,
                    round((float) $recipe->yield_qty, 4),
                    $recipe->is_active ? 'YA' : 'TIDAK',
                    $ingSku,
                    $ingUnit,
                    round((float) $item->quantity, 4),
                    round((float) $item->waste_percent, 2),
                    (string) ($item->notes ?? ''),
                    $idx === 0 ? (string) ($recipe->notes ?? '') : '',
                ];
            }
        }

        return Excel::download(
            new RecipeWorkbookExport($rows, $references),
            'export-resep-bom-'.now()->format('Ymd-His').'.xlsx',
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function preview(UploadedFile $file, array $options): array
    {
        $merchantId = $this->requireMerchant();
        $mode = (string) ($options['mode'] ?? 'upsert');
        $analysis = $this->analyze($file->getRealPath(), $merchantId, $mode);

        return [
            'valid' => $analysis['errors'] === [],
            'summary' => $analysis['summary'],
            'errors' => array_slice($analysis['errors'], 0, 200),
            'errors_total' => count($analysis['errors']),
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function import(UploadedFile $file, array $options): array
    {
        $merchantId = $this->requireMerchant();
        $mode = (string) ($options['mode'] ?? 'upsert');
        $userId = auth()->guard('merchant')->id();
        $analysis = $this->analyze($file->getRealPath(), $merchantId, $mode);

        if ($analysis['errors'] !== []) {
            throw ValidationException::withMessages([
                'file' => 'Terdapat '.count($analysis['errors']).' kesalahan validasi pada file Excel.',
                'import_errors' => array_slice($analysis['errors'], 0, 100),
            ]);
        }

        $recipesPayload = $analysis['recipes'];
        $createdCount = 0;
        $updatedCount = 0;
        $itemsTotal = 0;

        DB::transaction(function () use ($merchantId, $recipesPayload, $userId, &$createdCount, &$updatedCount, &$itemsTotal): void {
            $now = now();
            $variantIds = array_keys($recipesPayload);

            $existingRecipes = ProductRecipe::withTrashed()
                ->where('merchant_id', $merchantId)
                ->whereIn('product_variant_id', $variantIds)
                ->get()
                ->keyBy('product_variant_id');

            foreach ($recipesPayload as $variantId => $payload) {
                /** @var ProductRecipe|null $recipe */
                $recipe = $existingRecipes->get($variantId);

                if ($recipe !== null) {
                    $wasTrashed = $recipe->trashed();
                    if ($wasTrashed) {
                        $recipe->restore();
                    }
                    $recipe->update([
                        'yield_qty' => $payload['yield_qty'],
                        'notes' => $payload['notes'],
                        'is_active' => $payload['is_active'],
                        'updated_by' => $userId,
                    ]);
                    if ($wasTrashed) {
                        $createdCount++;
                    } else {
                        $updatedCount++;
                    }
                } else {
                    $recipe = ProductRecipe::query()->create([
                        'merchant_id' => $merchantId,
                        'product_variant_id' => $variantId,
                        'yield_qty' => $payload['yield_qty'],
                        'notes' => $payload['notes'],
                        'is_active' => $payload['is_active'],
                        'created_by' => $userId,
                        'updated_by' => $userId,
                    ]);
                    $createdCount++;
                }

                ProductRecipeItem::query()
                    ->where('merchant_id', $merchantId)
                    ->where('product_recipe_id', $recipe->id)
                    ->delete();

                $insertRows = [];
                foreach ($payload['items'] as $idx => $item) {
                    $insertRows[] = [
                        'merchant_id' => $merchantId,
                        'product_recipe_id' => $recipe->id,
                        'ingredient_variant_unit_id' => $item['ingredient_variant_unit_id'],
                        'quantity' => $item['quantity'],
                        'waste_percent' => $item['waste_percent'],
                        'notes' => $item['notes'],
                        'sort_order' => $idx + 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($insertRows !== []) {
                    DB::table('product_recipe_items')->insert($insertRows);
                    $itemsTotal += count($insertRows);
                }
            }
        });

        return [
            'summary' => [
                ...$analysis['summary'],
                'created_recipes' => $createdCount,
                'updated_recipes' => $updatedCount,
                'saved_items' => $itemsTotal,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function analyze(string $absolutePath, int $merchantId, string $mode): array
    {
        $sheets = PartnerExcelHelper::readSheets($absolutePath, [
            'recipes' => [RecipeWorkbookExport::SHEET_RECIPES, 'resep', 'recipes', 'bom'],
        ], fallbackFirstSheetKey: 'recipes');

        $errors = [];
        $addError = static function (string $sheet, int $row, ?string $col, ?string $identifier, string $message) use (&$errors): void {
            $errors[] = [
                'sheet_name' => $sheet,
                'row_number' => $row,
                'column_name' => $col,
                'identifier' => $identifier,
                'message' => $message,
            ];
        };

        $sheetName = $sheets['recipes']['sheet_name'];
        $rows = $sheets['recipes']['rows'];

        if ($rows === []) {
            $addError($sheetName, 1, null, null, 'File Excel tidak memiliki baris data resep.');
        }

        if (count($rows) > PartnerExcelHelper::MAX_ROWS) {
            $addError($sheetName, 0, null, null, 'Total baris melebihi batas maksimum '.PartnerExcelHelper::MAX_ROWS.' baris per file.');
        }

        foreach (['menu_sku', 'ingredient_sku', 'ingredient_unit_code', 'quantity'] as $req) {
            if ($rows !== [] && ! in_array($req, $sheets['recipes']['headers'], true)) {
                $addError($sheetName, 1, $req, null, "Kolom wajib '{$req}' tidak ditemukan pada baris header.");
            }
        }

        // Batch lookup seluruh varian & satuan milik merchant (0 N+1, strict tenant isolation)
        $variants = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->where('pv.is_active', true)
            ->where('p.is_active', true)
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->get(['pv.id', 'pv.sku', 'p.type', 'p.can_be_sold']);

        $variantBySku = [];
        foreach ($variants as $v) {
            $key = ProductImportSchema::normalizeLookupKey((string) $v->sku);
            if ($key !== '') {
                $variantBySku[$key] = [
                    'id' => (int) $v->id,
                    'sku' => (string) $v->sku,
                    'type' => (string) $v->type,
                    'can_be_sold' => (bool) $v->can_be_sold,
                ];
            }
        }

        $variantUnits = DB::table('product_variant_units as pvu')
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->where('pvu.merchant_id', $merchantId)
            ->where('pvu.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('u.deleted_at')
            ->get(['pvu.id', 'pvu.product_variant_id', 'u.code as unit_code']);

        $variantUnitByKey = [];
        foreach ($variantUnits as $vu) {
            $key = ((int) $vu->product_variant_id).'|'.ProductImportSchema::normalizeLookupKey((string) $vu->unit_code);
            $variantUnitByKey[$key] = (int) $vu->id;
        }

        $existingActiveRecipeVariantIds = ProductRecipe::query()
            ->where('merchant_id', $merchantId)
            ->pluck('product_variant_id')
            ->map(static fn ($id): int => (int) $id)
            ->flip()
            ->all();

        $groupedRecipes = [];
        $seenPairPerMenu = [];
        $edges = [];
        $validItemsCount = 0;

        if ($errors === []) {
            foreach ($rows as $rowEntry) {
                $rowNum = $rowEntry['row_number'];
                $raw = $rowEntry['data'];

                $menuSku = ProductImportSchema::cleanString($raw['menu_sku'] ?? null);
                $ingSku = ProductImportSchema::cleanString($raw['ingredient_sku'] ?? null);
                $ingUnitCode = ProductImportSchema::cleanString($raw['ingredient_unit_code'] ?? null);
                $identifier = $menuSku ?: "Baris {$rowNum}";

                if ($menuSku === null) {
                    $addError($sheetName, $rowNum, 'menu_sku', $identifier, 'SKU menu wajib diisi.');

                    continue;
                }

                $menuVariant = $variantBySku[ProductImportSchema::normalizeLookupKey($menuSku)] ?? null;
                if ($menuVariant === null) {
                    $addError($sheetName, $rowNum, 'menu_sku', $menuSku, "SKU menu '{$menuSku}' tidak ditemukan atau tidak aktif pada merchant ini.");

                    continue;
                }

                if (! in_array($menuVariant['type'], ['product', 'semi_finished'], true)) {
                    $addError($sheetName, $rowNum, 'menu_sku', $menuSku, "Produk bertipe '{$menuVariant['type']}' tidak dapat memiliki resep BOM (hanya product / semi_finished).");

                    continue;
                }

                $menuVariantId = $menuVariant['id'];

                if ($mode === 'create_only' && isset($existingActiveRecipeVariantIds[$menuVariantId])) {
                    $addError($sheetName, $rowNum, 'menu_sku', $menuSku, "Menu '{$menuSku}' sudah memiliki resep aktif (mode create_only).");

                    continue;
                }

                if ($ingSku === null) {
                    $addError($sheetName, $rowNum, 'ingredient_sku', $menuSku, 'SKU bahan baku wajib diisi.');

                    continue;
                }

                $ingVariant = $variantBySku[ProductImportSchema::normalizeLookupKey($ingSku)] ?? null;
                if ($ingVariant === null) {
                    $addError($sheetName, $rowNum, 'ingredient_sku', $menuSku, "SKU bahan baku '{$ingSku}' tidak ditemukan atau tidak aktif pada merchant ini.");

                    continue;
                }

                if ($ingVariant['type'] === 'service') {
                    $addError($sheetName, $rowNum, 'ingredient_sku', $menuSku, "Produk jasa '{$ingSku}' tidak dapat digunakan sebagai bahan baku resep.");

                    continue;
                }

                if ($ingVariant['id'] === $menuVariantId) {
                    $addError($sheetName, $rowNum, 'ingredient_sku', $menuSku, "Menu '{$menuSku}' tidak dapat menjadi bahan baku bagi dirinya sendiri.");

                    continue;
                }

                if ($ingUnitCode === null) {
                    $addError($sheetName, $rowNum, 'ingredient_unit_code', $menuSku, 'Kode satuan bahan baku wajib diisi.');

                    continue;
                }

                $vuKey = $ingVariant['id'].'|'.ProductImportSchema::normalizeLookupKey($ingUnitCode);
                $ingredientVariantUnitId = $variantUnitByKey[$vuKey] ?? null;
                if ($ingredientVariantUnitId === null) {
                    $addError($sheetName, $rowNum, 'ingredient_unit_code', $menuSku, "Satuan '{$ingUnitCode}' belum terdaftar aktif pada bahan baku '{$ingSku}'.");

                    continue;
                }

                $dedupeKey = $menuVariantId.'|'.$ingredientVariantUnitId;
                if (isset($seenPairPerMenu[$dedupeKey])) {
                    $addError($sheetName, $rowNum, 'ingredient_sku', $menuSku, "Duplikasi bahan '{$ingSku}' ({$ingUnitCode}) pada menu '{$menuSku}' (sudah muncul di baris {$seenPairPerMenu[$dedupeKey]}).");

                    continue;
                }
                $seenPairPerMenu[$dedupeKey] = $rowNum;

                $qtyParsed = ProductImportSchema::parseNumeric($raw['quantity'] ?? null);
                if ($qtyParsed === null || $qtyParsed === 'invalid' || (float) $qtyParsed <= 0) {
                    $addError($sheetName, $rowNum, 'quantity', $menuSku, 'Takaran pemakaian (quantity) harus berupa angka > 0.');

                    continue;
                }

                $wasteParsed = ProductImportSchema::parseNumeric($raw['waste_percent'] ?? null);
                if ($wasteParsed === 'invalid' || ($wasteParsed !== null && ((float) $wasteParsed < 0 || (float) $wasteParsed >= 100))) {
                    $addError($sheetName, $rowNum, 'waste_percent', $menuSku, 'Persentase susut (waste_percent) harus di antara 0 sampai 99.99.');

                    continue;
                }

                $yieldParsed = ProductImportSchema::parseNumeric($raw['yield_qty'] ?? null);
                if ($yieldParsed === 'invalid' || ($yieldParsed !== null && (float) $yieldParsed <= 0)) {
                    $addError($sheetName, $rowNum, 'yield_qty', $menuSku, 'Hasil porsi (yield_qty) harus berupa angka > 0.');

                    continue;
                }

                $isActive = ProductImportSchema::parseBoolean($raw['is_active'] ?? null, true);
                if ($isActive === null) {
                    $addError($sheetName, $rowNum, 'is_active', $menuSku, 'Kolom is_active harus berisi YA/TIDAK (atau true/false).');

                    continue;
                }

                $itemNotes = ProductImportSchema::cleanString($raw['item_notes'] ?? null);
                if ($itemNotes !== null && mb_strlen($itemNotes) > 255) {
                    $addError($sheetName, $rowNum, 'item_notes', $menuSku, 'Catatan bahan maksimal 255 karakter.');

                    continue;
                }

                $recipeNotes = ProductImportSchema::cleanString($raw['recipe_notes'] ?? null);
                if ($recipeNotes !== null && mb_strlen($recipeNotes) > 1000) {
                    $addError($sheetName, $rowNum, 'recipe_notes', $menuSku, 'Catatan resep maksimal 1000 karakter.');

                    continue;
                }

                if (! isset($groupedRecipes[$menuVariantId])) {
                    $groupedRecipes[$menuVariantId] = [
                        'menu_sku' => $menuSku,
                        'first_row' => $rowNum,
                        'yield_qty' => round($yieldParsed !== null ? (float) $yieldParsed : 1.0, 4),
                        'is_active' => $isActive,
                        'notes' => $recipeNotes,
                        'items' => [],
                    ];
                } elseif ($groupedRecipes[$menuVariantId]['notes'] === null && $recipeNotes !== null) {
                    $groupedRecipes[$menuVariantId]['notes'] = $recipeNotes;
                }

                $groupedRecipes[$menuVariantId]['items'][] = [
                    'ingredient_variant_unit_id' => $ingredientVariantUnitId,
                    'ingredient_variant_id' => $ingVariant['id'],
                    'quantity' => round((float) $qtyParsed, 4),
                    'waste_percent' => round($wasteParsed !== null ? (float) $wasteParsed : 0.0, 2),
                    'notes' => $itemNotes,
                ];
                $edges[$menuVariantId][$ingVariant['id']] = true;
                $validItemsCount++;
            }

            // Deteksi siklus sub-resep (misal A -> B -> A)
            $this->detectCycles($edges, $groupedRecipes, $sheetName, $addError);
        }

        $newRecipes = 0;
        $updatedRecipes = 0;
        foreach (array_keys($groupedRecipes) as $vid) {
            if (isset($existingActiveRecipeVariantIds[$vid])) {
                $updatedRecipes++;
            } else {
                $newRecipes++;
            }
        }

        return [
            'errors' => $errors,
            'recipes' => $groupedRecipes,
            'summary' => [
                'total_rows' => count($rows),
                'total_recipes' => count($groupedRecipes),
                'new_records' => $newRecipes,
                'updated_records' => $updatedRecipes,
                'valid_items' => $validItemsCount,
                'errors_count' => count($errors),
            ],
        ];
    }

    /**
     * @param  array<int, array<int, bool>>  $edges
     * @param  array<int, array<string, mixed>>  $groupedRecipes
     * @param  callable(string, int, ?string, ?string, string): void  $addError
     */
    private function detectCycles(array $edges, array $groupedRecipes, string $sheetName, callable $addError): void
    {
        $state = []; // 0=unvisited, 1=visiting, 2=done
        $cyclicNodes = [];

        $dfs = function (int $node) use (&$dfs, &$state, &$cyclicNodes, $edges): bool {
            $state[$node] = 1;
            foreach (array_keys($edges[$node] ?? []) as $next) {
                $nextState = $state[$next] ?? 0;
                if ($nextState === 1) {
                    $cyclicNodes[$node] = true;
                    $cyclicNodes[$next] = true;

                    return true;
                }
                if ($nextState === 0 && isset($edges[$next]) && $dfs($next)) {
                    $cyclicNodes[$node] = true;

                    return true;
                }
            }
            $state[$node] = 2;

            return false;
        };

        foreach (array_keys($edges) as $node) {
            if (($state[$node] ?? 0) === 0) {
                $dfs($node);
            }
        }

        foreach (array_keys($cyclicNodes) as $vid) {
            if (isset($groupedRecipes[$vid])) {
                $addError(
                    $sheetName,
                    (int) $groupedRecipes[$vid]['first_row'],
                    'ingredient_sku',
                    (string) $groupedRecipes[$vid]['menu_sku'],
                    "Terdeteksi referensi resep melingkar (circular BOM) pada menu '{$groupedRecipes[$vid]['menu_sku']}'.",
                );
            }
        }
    }

    /**
     * @return array{
     *     menus: list<array{sku: string, name: string, variant: string, type: string}>,
     *     ingredients: list<array{sku: string, name: string, type: string, unit_code: string, conversion: float}>
     * }
     */
    private function loadReferences(int $merchantId): array
    {
        $menus = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->where('pv.is_active', true)
            ->where('p.is_active', true)
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('p.type', ['product', 'semi_finished'])
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->limit(200)
            ->get(['pv.sku', 'p.name', 'pv.name as variant_name', 'p.type'])
            ->map(static fn ($r): array => [
                'sku' => (string) $r->sku,
                'name' => (string) $r->name,
                'variant' => (string) ($r->variant_name ?? ''),
                'type' => (string) $r->type,
            ])
            ->values()
            ->all();

        $ingredients = DB::table('product_variant_units as pvu')
            ->join('product_variants as pv', 'pv.id', '=', 'pvu.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->where('pvu.merchant_id', $merchantId)
            ->where('pvu.is_active', true)
            ->where('pv.is_active', true)
            ->where('p.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->where('p.type', '<>', 'service')
            ->orderByRaw("CASE WHEN p.type IN ('raw_material', 'semi_finished') THEN 0 ELSE 1 END")
            ->orderBy('p.name')
            ->orderByDesc('pvu.is_base')
            ->limit(300)
            ->get(['pv.sku', 'p.name', 'p.type', 'u.code as unit_code', 'pvu.conversion_value'])
            ->map(static fn ($r): array => [
                'sku' => (string) $r->sku,
                'name' => (string) $r->name,
                'type' => (string) $r->type,
                'unit_code' => (string) $r->unit_code,
                'conversion' => (float) $r->conversion_value,
            ])
            ->values()
            ->all();

        return [
            'menus' => $menus,
            'ingredients' => $ingredients,
        ];
    }

    private function requireMerchant(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId !== null, 403, 'Merchant context is required.');

        return $merchantId;
    }
}
