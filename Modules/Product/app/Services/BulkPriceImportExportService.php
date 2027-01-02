<?php

declare(strict_types=1);

namespace Modules\Product\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Core\Helpers\MerchantContext;
use Modules\Partner\Excel\PartnerExcelHelper;
use Modules\Product\Excel\BulkPriceWorkbookExport;
use Modules\Product\Excel\ProductImportSchema;
use Modules\Product\Models\PriceList;
use Modules\Product\Models\ProductPrice;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BulkPriceImportExportService
{
    public function downloadTemplate(): BinaryFileResponse
    {
        $merchantId = $this->requireMerchant();
        $references = $this->loadReferences($merchantId);

        $sampleSku = $references['sample_skus'][0] ?? null;
        $samplePl = $references['price_lists'][0]['code'] ?? '';

        $sampleRows = [[
            $sampleSku['sku'] ?? 'SKU-CONTOH-01',
            $sampleSku['unit_code'] ?? 'PCS',
            $sampleSku['cost'] ?? 10000,
            $sampleSku['default_price'] ?? 15000,
            $samplePl,
            '',
            1,
            'fixed',
            $samplePl !== '' ? (($sampleSku['default_price'] ?? 15000) + 2000) : '',
        ]];

        return Excel::download(
            new BulkPriceWorkbookExport($sampleRows, $references),
            'template-update-harga-massal-'.now()->format('Ymd-His').'.xlsx',
        );
    }

    public function exportExisting(?int $priceListId = null): BinaryFileResponse
    {
        $merchantId = $this->requireMerchant();
        $references = $this->loadReferences($merchantId);

        $scopedPriceList = null;
        if ($priceListId !== null) {
            $scopedPriceList = PriceList::query()
                ->where('merchant_id', $merchantId)
                ->findOrFail($priceListId);
        }

        $variantUnits = DB::table('product_variant_units as pvu')
            ->join('product_variants as pv', 'pv.id', '=', 'pvu.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->where('pvu.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->where('pvu.is_active', true)
            ->where('pv.is_active', true)
            ->where('p.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->orderByDesc('pvu.is_base')
            ->get([
                'pvu.id',
                'pv.sku',
                'u.code as unit_code',
                'pvu.cost',
                'pvu.default_price',
            ]);

        $vuIds = $variantUnits->pluck('id')->all();

        $priceRulesQuery = DB::table('product_prices as pp')
            ->leftJoin('price_lists as pl', 'pl.id', '=', 'pp.price_list_id')
            ->leftJoin('branches as b', 'b.id', '=', 'pp.branch_id')
            ->where('pp.merchant_id', $merchantId)
            ->where('pp.is_active', true)
            ->whereNull('pp.deleted_at')
            ->whereIn('pp.product_variant_unit_id', $vuIds ?: [0]);

        if ($scopedPriceList !== null) {
            $priceRulesQuery->where('pp.price_list_id', $scopedPriceList->id);
        }

        $rulesByVu = $priceRulesQuery
            ->orderBy('pp.price_list_id')
            ->orderBy('pp.branch_id')
            ->orderBy('pp.min_qty')
            ->get([
                'pp.product_variant_unit_id',
                'pl.code as price_list_code',
                'b.code as branch_code',
                'pp.min_qty',
                'pp.pricing_mode',
                'pp.price',
            ])
            ->groupBy('product_variant_unit_id');

        $rows = [];
        foreach ($variantUnits as $vu) {
            $vuRules = $rulesByVu->get($vu->id, collect());
            if ($vuRules->isEmpty()) {
                $rows[] = [
                    (string) $vu->sku,
                    (string) $vu->unit_code,
                    round((float) $vu->cost, 2),
                    round((float) $vu->default_price, 2),
                    $scopedPriceList !== null ? (string) ($scopedPriceList->code ?? '') : '',
                    '',
                    1,
                    'fixed',
                    '',
                ];

                continue;
            }

            foreach ($vuRules as $idx => $rule) {
                $rows[] = [
                    (string) $vu->sku,
                    (string) $vu->unit_code,
                    $idx === 0 ? round((float) $vu->cost, 2) : '',
                    $idx === 0 ? round((float) $vu->default_price, 2) : '',
                    (string) ($rule->price_list_code ?? ''),
                    (string) ($rule->branch_code ?? ''),
                    round((float) $rule->min_qty, 4),
                    (string) ($rule->pricing_mode ?? 'fixed'),
                    round((float) $rule->price, 2),
                ];
            }
        }

        $suffix = $scopedPriceList !== null && ! empty($scopedPriceList->code)
            ? '-'.strtolower(preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $scopedPriceList->code))
            : '';

        return Excel::download(
            new BulkPriceWorkbookExport($rows, $references),
            'export-harga-massal'.$suffix.'-'.now()->format('Ymd-His').'.xlsx',
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function preview(UploadedFile $file, array $options): array
    {
        $merchantId = $this->requireMerchant();
        $analysis = $this->analyze($file->getRealPath(), $merchantId);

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
        $userId = auth()->guard('merchant')->id();
        $analysis = $this->analyze($file->getRealPath(), $merchantId);

        if ($analysis['errors'] !== []) {
            throw ValidationException::withMessages([
                'file' => 'Terdapat '.count($analysis['errors']).' kesalahan validasi pada file Excel.',
                'import_errors' => array_slice($analysis['errors'], 0, 100),
            ]);
        }

        $baseUpdates = $analysis['base_updates'];
        $ruleUpserts = $analysis['rule_upserts'];

        $updatedBaseCount = 0;
        $createdRulesCount = 0;
        $updatedRulesCount = 0;

        DB::transaction(function () use (
            $merchantId,
            $userId,
            $baseUpdates,
            $ruleUpserts,
            &$updatedBaseCount,
            &$createdRulesCount,
            &$updatedRulesCount,
        ): void {
            $now = now();

            foreach ($baseUpdates as $vuId => $patch) {
                $updateCols = ['updated_at' => $now];
                if ($patch['cost'] !== null) {
                    $updateCols['cost'] = $patch['cost'];
                }
                if ($patch['default_price'] !== null) {
                    $updateCols['default_price'] = $patch['default_price'];
                }

                DB::table('product_variant_units')
                    ->where('merchant_id', $merchantId)
                    ->where('id', $vuId)
                    ->update($updateCols);

                $updatedBaseCount++;
            }

            foreach ($ruleUpserts as $rule) {
                $existing = ProductPrice::withoutGlobalScopes()
                    ->where('merchant_id', $merchantId)
                    ->where('product_variant_unit_id', $rule['product_variant_unit_id'])
                    ->where('price_list_id', $rule['price_list_id'])
                    ->where('branch_id', $rule['branch_id'])
                    ->where('min_qty', $rule['min_qty'])
                    ->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->first();

                if ($existing !== null) {
                    $existing->forceFill([
                        'pricing_mode' => $rule['pricing_mode'],
                        'price' => $rule['price'],
                        'is_active' => true,
                    ])->save();
                    $updatedRulesCount++;
                } else {
                    ProductPrice::query()->create([
                        'merchant_id' => $merchantId,
                        'product_variant_unit_id' => $rule['product_variant_unit_id'],
                        'price_list_id' => $rule['price_list_id'],
                        'branch_id' => $rule['branch_id'],
                        'min_qty' => $rule['min_qty'],
                        'pricing_mode' => $rule['pricing_mode'],
                        'price' => $rule['price'],
                        'is_active' => true,
                        'created_by' => $userId,
                    ]);
                    $createdRulesCount++;
                }
            }
        });

        return [
            'summary' => [
                ...$analysis['summary'],
                'base_prices_updated' => $updatedBaseCount,
                'rules_created' => $createdRulesCount,
                'rules_updated' => $updatedRulesCount,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function analyze(string $absolutePath, int $merchantId): array
    {
        $sheets = PartnerExcelHelper::readSheets($absolutePath, [
            'prices' => [BulkPriceWorkbookExport::SHEET_PRICES, 'harga khusus', 'prices', 'price_list'],
        ], fallbackFirstSheetKey: 'prices');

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

        $sheetName = $sheets['prices']['sheet_name'];
        $rows = $sheets['prices']['rows'];

        if ($rows === []) {
            $addError($sheetName, 1, null, null, 'File Excel tidak memiliki baris data harga.');
        }

        if (count($rows) > PartnerExcelHelper::MAX_ROWS) {
            $addError($sheetName, 0, null, null, 'Total baris melebihi batas maksimum '.PartnerExcelHelper::MAX_ROWS.' baris per file.');
        }

        foreach (['sku', 'unit_code'] as $req) {
            if ($rows !== [] && ! in_array($req, $sheets['prices']['headers'], true)) {
                $addError($sheetName, 1, $req, null, "Kolom wajib '{$req}' tidak ditemukan pada baris header.");
            }
        }

        // Batch lookups (0 N+1, strict merchant isolation)
        $variantUnits = DB::table('product_variant_units as pvu')
            ->join('product_variants as pv', 'pv.id', '=', 'pvu.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->where('pvu.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->where('pvu.is_active', true)
            ->where('pv.is_active', true)
            ->where('p.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereNull('u.deleted_at')
            ->get(['pvu.id', 'pv.sku', 'u.code as unit_code']);

        $vuLookup = [];
        foreach ($variantUnits as $vu) {
            $key = ProductImportSchema::normalizeLookupKey((string) $vu->sku).'|'.ProductImportSchema::normalizeLookupKey((string) $vu->unit_code);
            $vuLookup[$key] = (int) $vu->id;
        }

        $priceLists = DB::table('price_lists')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->get(['id', 'code', 'name']);

        $priceListLookup = [];
        foreach ($priceLists as $pl) {
            $codeKey = ProductImportSchema::normalizeLookupKey((string) ($pl->code ?? ''));
            if ($codeKey !== '') {
                $priceListLookup[$codeKey] = (int) $pl->id;
            }
        }

        $branches = DB::table('branches')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get(['id', 'code']);

        $branchLookup = [];
        foreach ($branches as $br) {
            $codeKey = ProductImportSchema::normalizeLookupKey((string) ($br->code ?? ''));
            if ($codeKey !== '') {
                $branchLookup[$codeKey] = (int) $br->id;
            }
        }

        $existingRuleKeys = DB::table('product_prices')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get(['product_variant_unit_id', 'price_list_id', 'branch_id', 'min_qty'])
            ->mapWithKeys(static function ($r): array {
                $key = ((int) $r->product_variant_unit_id).'|'.($r->price_list_id ?? 'null').'|'.($r->branch_id ?? 'null').'|'.number_format((float) $r->min_qty, 4, '.', '');

                return [$key => true];
            })
            ->all();

        $baseUpdates = [];
        $ruleUpserts = [];
        $seenRuleKeys = [];
        $newRulesCount = 0;
        $updatedRulesCount = 0;

        if ($errors === []) {
            foreach ($rows as $rowEntry) {
                $rowNum = $rowEntry['row_number'];
                $raw = $rowEntry['data'];

                $sku = ProductImportSchema::cleanString($raw['sku'] ?? null);
                $unitCode = ProductImportSchema::cleanString($raw['unit_code'] ?? null);
                $identifier = $sku ? ($unitCode ? "{$sku} ({$unitCode})" : $sku) : "Baris {$rowNum}";

                if ($sku === null) {
                    $addError($sheetName, $rowNum, 'sku', $identifier, 'Kolom sku wajib diisi.');

                    continue;
                }
                if ($unitCode === null) {
                    $addError($sheetName, $rowNum, 'unit_code', $identifier, 'Kolom unit_code wajib diisi.');

                    continue;
                }

                $vuKey = ProductImportSchema::normalizeLookupKey($sku).'|'.ProductImportSchema::normalizeLookupKey($unitCode);
                $vuId = $vuLookup[$vuKey] ?? null;
                if ($vuId === null) {
                    $addError($sheetName, $rowNum, 'sku', $identifier, "Kombinasi SKU '{$sku}' dan satuan '{$unitCode}' tidak ditemukan aktif pada merchant ini.");

                    continue;
                }

                $costParsed = ProductImportSchema::parseNumeric($raw['cost'] ?? null);
                if ($costParsed === 'invalid' || ($costParsed !== null && (float) $costParsed < 0)) {
                    $addError($sheetName, $rowNum, 'cost', $identifier, 'Nilai HPP (cost) harus berupa angka >= 0.');

                    continue;
                }

                $defaultPriceParsed = ProductImportSchema::parseNumeric($raw['default_price'] ?? null);
                if ($defaultPriceParsed === 'invalid' || ($defaultPriceParsed !== null && (float) $defaultPriceParsed < 0)) {
                    $addError($sheetName, $rowNum, 'default_price', $identifier, 'Nilai harga standar (default_price) harus berupa angka >= 0.');

                    continue;
                }

                $rulePriceParsed = ProductImportSchema::parseNumeric($raw['price'] ?? null);
                if ($rulePriceParsed === 'invalid' || ($rulePriceParsed !== null && (float) $rulePriceParsed < 0)) {
                    $addError($sheetName, $rowNum, 'price', $identifier, 'Nilai harga khusus (price) harus berupa angka >= 0.');

                    continue;
                }

                $plCode = ProductImportSchema::cleanString($raw['price_list_code'] ?? null);
                $branchCode = ProductImportSchema::cleanString($raw['branch_code'] ?? null);

                // Jika baris tidak punya perubahan sama sekali (mis. dari file export yang belum diisi), error hanya bila tidak ada satupun cost/default_price/price
                if ($costParsed === null && $defaultPriceParsed === null && $rulePriceParsed === null) {
                    $addError($sheetName, $rowNum, 'price', $identifier, 'Minimal salah satu kolom cost, default_price, atau price wajib diisi.');

                    continue;
                }

                if ($costParsed !== null || $defaultPriceParsed !== null) {
                    if (! isset($baseUpdates[$vuId])) {
                        $baseUpdates[$vuId] = ['cost' => null, 'default_price' => null];
                    }
                    if ($costParsed !== null) {
                        $baseUpdates[$vuId]['cost'] = round((float) $costParsed, 2);
                    }
                    if ($defaultPriceParsed !== null) {
                        $baseUpdates[$vuId]['default_price'] = round((float) $defaultPriceParsed, 2);
                    }
                }

                if ($rulePriceParsed !== null) {
                    $priceListId = null;
                    if ($plCode !== null) {
                        $priceListId = $priceListLookup[ProductImportSchema::normalizeLookupKey($plCode)] ?? null;
                        if ($priceListId === null) {
                            $addError($sheetName, $rowNum, 'price_list_code', $identifier, "Kode daftar harga '{$plCode}' tidak ditemukan atau tidak aktif.");

                            continue;
                        }
                    }

                    $branchId = null;
                    if ($branchCode !== null) {
                        $branchId = $branchLookup[ProductImportSchema::normalizeLookupKey($branchCode)] ?? null;
                        if ($branchId === null) {
                            $addError($sheetName, $rowNum, 'branch_code', $identifier, "Kode cabang '{$branchCode}' tidak ditemukan atau tidak aktif.");

                            continue;
                        }
                    }

                    $minQtyParsed = ProductImportSchema::parseNumeric($raw['min_qty'] ?? null);
                    if ($minQtyParsed === 'invalid' || ($minQtyParsed !== null && (float) $minQtyParsed <= 0)) {
                        $addError($sheetName, $rowNum, 'min_qty', $identifier, 'Jumlah minimum (min_qty) harus berupa angka > 0.');

                        continue;
                    }
                    $minQty = round($minQtyParsed !== null ? (float) $minQtyParsed : 1.0, 4);

                    $pricingModeRaw = strtolower((string) (ProductImportSchema::cleanString($raw['pricing_mode'] ?? null) ?? 'fixed'));
                    if (! in_array($pricingModeRaw, ['fixed', 'margin'], true)) {
                        $addError($sheetName, $rowNum, 'pricing_mode', $identifier, "Mode harga '{$pricingModeRaw}' tidak valid. Gunakan fixed atau margin.");

                        continue;
                    }

                    $rulePrice = round((float) $rulePriceParsed, 2);
                    if ($pricingModeRaw === 'margin' && $rulePrice > 10000) {
                        $addError($sheetName, $rowNum, 'price', $identifier, 'Nilai markup persen (mode margin) maksimal 10000%.');

                        continue;
                    }

                    $ruleKey = $vuId.'|'.($priceListId ?? 'null').'|'.($branchId ?? 'null').'|'.number_format($minQty, 4, '.', '');
                    if (isset($seenRuleKeys[$ruleKey])) {
                        $addError($sheetName, $rowNum, 'min_qty', $identifier, "Duplikasi aturan harga khusus untuk kombinasi yang sama (sudah muncul di baris {$seenRuleKeys[$ruleKey]}).");

                        continue;
                    }
                    $seenRuleKeys[$ruleKey] = $rowNum;

                    if (isset($existingRuleKeys[$ruleKey])) {
                        $updatedRulesCount++;
                    } else {
                        $newRulesCount++;
                    }

                    $ruleUpserts[] = [
                        'product_variant_unit_id' => $vuId,
                        'price_list_id' => $priceListId,
                        'branch_id' => $branchId,
                        'min_qty' => $minQty,
                        'pricing_mode' => $pricingModeRaw,
                        'price' => $rulePrice,
                    ];
                }
            }
        }

        return [
            'errors' => $errors,
            'base_updates' => $baseUpdates,
            'rule_upserts' => $ruleUpserts,
            'summary' => [
                'total_rows' => count($rows),
                'base_prices_updated' => count($baseUpdates),
                'new_records' => $newRulesCount,
                'updated_records' => $updatedRulesCount,
                'errors_count' => count($errors),
            ],
        ];
    }

    /**
     * @return array{
     *     price_lists: list<array{code: string, name: string, markup: ?float}>,
     *     branches: list<array{code: string, name: string}>,
     *     sample_skus: list<array{sku: string, name: string, unit_code: string, cost: float, default_price: float}>
     * }
     */
    private function loadReferences(int $merchantId): array
    {
        $priceLists = DB::table('price_lists')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['code', 'name', 'default_markup_percent'])
            ->map(static fn ($r): array => [
                'code' => (string) ($r->code ?? ''),
                'name' => (string) $r->name,
                'markup' => $r->default_markup_percent !== null ? (float) $r->default_markup_percent : null,
            ])
            ->values()
            ->all();

        $branches = DB::table('branches')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['code', 'name'])
            ->map(static fn ($r): array => [
                'code' => (string) ($r->code ?? ''),
                'name' => (string) $r->name,
            ])
            ->values()
            ->all();

        $sampleSkus = DB::table('product_variant_units as pvu')
            ->join('product_variants as pv', 'pv.id', '=', 'pvu.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->where('pvu.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->where('pvu.is_active', true)
            ->where('pv.is_active', true)
            ->where('p.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->limit(200)
            ->get(['pv.sku', 'p.name', 'u.code as unit_code', 'pvu.cost', 'pvu.default_price'])
            ->map(static fn ($r): array => [
                'sku' => (string) $r->sku,
                'name' => (string) $r->name,
                'unit_code' => (string) $r->unit_code,
                'cost' => (float) $r->cost,
                'default_price' => (float) $r->default_price,
            ])
            ->values()
            ->all();

        return [
            'price_lists' => $priceLists,
            'branches' => $branches,
            'sample_skus' => $sampleSkus,
        ];
    }

    private function requireMerchant(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId !== null, 403, 'Merchant context is required.');

        return $merchantId;
    }
}
