<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Excel\StockAdjustmentTemplateExport;
use Modules\Inventory\Models\StockAdjustment;
use Modules\Merchant\Models\Merchant;
use Modules\Partner\Excel\PartnerExcelHelper;
use Modules\Product\Excel\ProductImportSchema;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StockAdjustmentImportService
{
    public function __construct(
        private readonly StockAdjustmentService $stockAdjustmentService,
        private readonly DocumentNumberService $documentNumberService,
        private readonly StockService $stockService,
    ) {}

    public function downloadTemplate(): BinaryFileResponse
    {
        $merchantId = $this->requireMerchant();
        $references = $this->loadTemplateReferences($merchantId);

        return Excel::download(
            new StockAdjustmentTemplateExport($references),
            'template-penyesuaian-stok-'.now()->format('Ymd-His').'.xlsx',
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function preview(UploadedFile $file, array $options): array
    {
        $merchantId = $this->requireMerchant();
        $analysis = $this->analyze($file->getRealPath(), $merchantId, $options);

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
        $analysis = $this->analyze($file->getRealPath(), $merchantId, $options);

        if ($analysis['errors'] !== []) {
            throw ValidationException::withMessages([
                'file' => 'Terdapat '.count($analysis['errors']).' kesalahan validasi pada file Excel.',
                'import_errors' => array_slice($analysis['errors'], 0, 100),
            ]);
        }

        $reason = (string) ($options['mode'] ?? $options['reason'] ?? 'opening_stock');
        $autoPost = (bool) ($options['auto_post'] ?? false);
        $merchant = Merchant::query()->find($merchantId);
        $tz = ($merchant !== null && ! empty($merchant->timezone)) ? (string) $merchant->timezone : 'Asia/Jakarta';
        $adjustmentDate = ! empty($options['adjustment_date'])
            ? Carbon::parse((string) $options['adjustment_date'])->toDateString()
            : Carbon::now($tz)->toDateString();

        $documents = [];
        $itemsByWarehouse = $analysis['items_by_warehouse'];
        ksort($itemsByWarehouse);

        $docLabel = $reason === 'opening_stock' ? 'Saldo Awal' : 'Koreksi Stok';
        $docNotes = "Import {$docLabel} dari Excel ({$file->getClientOriginalName()})";

        foreach ($itemsByWarehouse as $warehouseId => $items) {
            if ($reason === 'opening_stock') {
                $documents[] = $this->stockAdjustmentService->createOpeningStockFromImport(
                    merchantId: $merchantId,
                    warehouseId: (int) $warehouseId,
                    adjustmentDate: $adjustmentDate,
                    items: $items,
                    actorUserId: $userId ? (int) $userId : null,
                    notes: $docNotes,
                    autoPost: $autoPost,
                );
            } else {
                $documents[] = $this->createCorrectionDocumentFromImport(
                    merchantId: $merchantId,
                    warehouseId: (int) $warehouseId,
                    adjustmentDate: $adjustmentDate,
                    items: $items,
                    actorUserId: $userId ? (int) $userId : null,
                    notes: $docNotes,
                    autoPost: $autoPost,
                );
            }
        }

        return [
            'summary' => [
                ...$analysis['summary'],
                'documents' => $documents,
                'documents_count' => count($documents),
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{id: int, document_number: string, warehouse_id: int, warehouse_code: ?string, warehouse_name: string, status: string, items_count: int}
     */
    private function createCorrectionDocumentFromImport(
        int $merchantId,
        int $warehouseId,
        string $adjustmentDate,
        array $items,
        ?int $actorUserId,
        string $notes,
        bool $autoPost,
    ): array {
        return DB::transaction(function () use ($merchantId, $warehouseId, $adjustmentDate, $items, $actorUserId, $notes, $autoPost): array {
            $hasCode = Schema::hasColumn('warehouses', 'code');
            $wh = DB::table('warehouses')
                ->where('id', $warehouseId)
                ->where('merchant_id', $merchantId)
                ->first($hasCode ? ['id', 'name', 'code'] : ['id', 'name']);

            // DEC-07: Urutkan deterministik product_variant_id ASC
            usort($items, static fn (array $a, array $b): int => ((int) $a['product_variant_id']) <=> ((int) $b['product_variant_id']));

            $attrs = [
                'merchant_id' => $merchantId,
                'document_number' => $this->documentNumberService->nextStockAdjustmentNumber(),
                'warehouse_id' => $warehouseId,
                'adjustment_date' => $adjustmentDate,
                'reason' => 'correction',
                'status' => 'draft',
                'notes' => $notes,
                'created_by' => $actorUserId,
                'updated_by' => $actorUserId,
            ];
            if (Schema::hasColumn('stock_adjustments', 'adjustment_mode')) {
                $attrs['adjustment_mode'] = 'delta';
            }

            $adjustment = StockAdjustment::query()->create($attrs);

            $hasItemMeta = Schema::hasColumn('stock_adjustment_items', 'batch_number');
            $now = now();
            $rows = [];
            foreach ($items as $item) {
                $unitQty = round((float) $item['unit_quantity'], 4, PHP_ROUND_HALF_UP);
                $convRate = round((float) ($item['conversion_rate'] ?? 1), 6, PHP_ROUND_HALF_UP);
                $baseQty = round($unitQty * ($convRate > 0 ? $convRate : 1.0), 4, PHP_ROUND_HALF_UP);

                $row = [
                    'merchant_id' => $merchantId,
                    'stock_adjustment_id' => $adjustment->id,
                    'product_variant_id' => (int) $item['product_variant_id'],
                    'unit_id' => (int) $item['unit_id'],
                    'unit_quantity' => $unitQty,
                    'conversion_rate' => $convRate > 0 ? $convRate : 1.0,
                    'base_quantity' => $baseQty,
                    'unit_cost' => $item['unit_cost'] !== null ? round((float) $item['unit_cost'], 4, PHP_ROUND_HALF_UP) : null,
                    'notes' => $item['notes'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if ($hasItemMeta) {
                    $row['system_quantity'] = null;
                    $row['counted_quantity'] = null;
                    $row['batch_number'] = $item['batch_number'] ?? null;
                    $row['expiry_date'] = $item['expiry_date'] ?? null;
                }
                $rows[] = $row;
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('stock_adjustment_items')->insert($chunk);
            }

            if ($autoPost) {
                $persistedItems = DB::table('stock_adjustment_items')
                    ->where('merchant_id', $merchantId)
                    ->where('stock_adjustment_id', $adjustment->id)
                    ->orderBy('product_variant_id', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                $hasBatches = Schema::hasTable('stock_batches') && Schema::hasTable('stock_mutation_batches');
                foreach ($persistedItems as $persisted) {
                    $conv = (float) $persisted->conversion_rate > 0 ? (float) $persisted->conversion_rate : 1.0;
                    $baseQty = round((float) $persisted->base_quantity, 4, PHP_ROUND_HALF_UP);
                    $baseUnitCost = ($baseQty > 0 && $persisted->unit_cost !== null)
                        ? ((float) $persisted->unit_cost / $conv)
                        : null;

                    $mutation = $this->stockService->recordMutation(
                        warehouseId: $warehouseId,
                        productVariantId: (int) $persisted->product_variant_id,
                        baseQuantity: $baseQty,
                        mutationType: 'stock_adjustment',
                        incomingUnitCost: $baseUnitCost,
                        referenceType: 'stock_adjustment',
                        referenceId: (int) $adjustment->id,
                        referenceNumber: (string) $adjustment->document_number,
                        notes: $persisted->notes ?: $notes,
                        mutatedAt: now(),
                    );

                    if ($baseQty > 0 && $hasBatches && $hasItemMeta) {
                        $batchNumber = trim((string) ($persisted->batch_number ?? ''));
                        $expiryDate = $persisted->expiry_date ? Carbon::parse((string) $persisted->expiry_date)->toDateString() : null;
                        if ($batchNumber !== '' || $expiryDate !== null) {
                            app(StockBatchService::class)->addBatch(
                                warehouseId: $warehouseId,
                                productVariantId: (int) $persisted->product_variant_id,
                                batchNumber: $batchNumber !== '' ? $batchNumber : (string) $adjustment->document_number,
                                expiryDate: $expiryDate,
                                baseQuantity: $baseQty,
                                unitCost: (float) $mutation->unit_cost,
                                sourceType: 'stock_adjustment',
                                sourceId: (int) $adjustment->id,
                                notes: $persisted->notes ?: $notes,
                                stockMutationId: (int) $mutation->id,
                            );
                        }
                    }
                }

                $adjustment->status = 'posted';
                $adjustment->posted_at = now();
                $adjustment->posted_by = $actorUserId;
                $adjustment->updated_by = $actorUserId;
                $adjustment->save();
            }

            return [
                'id' => (int) $adjustment->id,
                'document_number' => (string) $adjustment->document_number,
                'warehouse_id' => $warehouseId,
                'warehouse_code' => $hasCode ? ($wh->code ?? null) : null,
                'warehouse_name' => (string) ($wh->name ?? ''),
                'status' => (string) $adjustment->status,
                'items_count' => count($rows),
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function analyze(string $absolutePath, int $merchantId, array $options): array
    {
        $reason = (string) ($options['mode'] ?? $options['reason'] ?? 'opening_stock');
        $isOpening = $reason === 'opening_stock';

        $sheets = PartnerExcelHelper::readSheets($absolutePath, [
            'items' => [StockAdjustmentTemplateExport::SHEET_ITEMS, 'stok awal', 'stock_adjustment', 'opening_stock'],
        ], fallbackFirstSheetKey: 'items');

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

        $sheetName = $sheets['items']['sheet_name'];
        $rows = $sheets['items']['rows'];

        if ($rows === []) {
            $addError($sheetName, 1, null, null, 'File Excel tidak memiliki baris data penyesuaian stok.');
        }

        if (count($rows) > PartnerExcelHelper::MAX_ROWS) {
            $addError($sheetName, 0, null, null, 'Total baris melebihi batas maksimum '.PartnerExcelHelper::MAX_ROWS.' baris per file.');
        }

        foreach (['warehouse_code', 'sku', 'unit_code', 'quantity'] as $req) {
            if ($rows !== [] && ! in_array($req, $sheets['items']['headers'], true)) {
                $addError($sheetName, 1, $req, null, "Kolom wajib '{$req}' tidak ditemukan pada baris header.");
            }
        }

        // Lookups (0 N+1)
        $hasWhCode = Schema::hasColumn('warehouses', 'code');
        $warehouses = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get($hasWhCode ? ['id', 'code', 'name'] : ['id', 'name']);

        $whByCode = [];
        $whByName = [];
        foreach ($warehouses as $w) {
            $code = $hasWhCode ? (string) ($w->code ?? '') : '';
            $entry = ['id' => (int) $w->id, 'code' => $code, 'name' => (string) $w->name];
            if ($code !== '') {
                $whByCode[ProductImportSchema::normalizeLookupKey($code)] = $entry;
            }
            $whByName[ProductImportSchema::normalizeLookupKey($entry['name'])] ??= $entry;
        }

        $accessibleWarehouseIds = $this->resolveAccessibleWarehouseIds($merchantId);

        $unitsByCode = [];
        $unitsByName = [];
        foreach (
            DB::table('units')
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereNull('merchant_id')->orWhere('merchant_id', $merchantId))
                ->get(['id', 'code', 'name']) as $u
        ) {
            $unitsByCode[ProductImportSchema::normalizeLookupKey((string) $u->code)] ??= (int) $u->id;
            $unitsByName[ProductImportSchema::normalizeLookupKey((string) $u->name)] ??= (int) $u->id;
        }

        $variantsBySku = [];
        foreach (
            DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('pv.merchant_id', $merchantId)
                ->where('p.merchant_id', $merchantId)
                ->whereNull('pv.deleted_at')
                ->whereNull('p.deleted_at')
                ->get(['pv.id as variant_id', 'pv.sku', 'p.type', 'p.track_stock']) as $v
        ) {
            $variantsBySku[ProductImportSchema::normalizeLookupKey((string) $v->sku)] = [
                'variant_id' => (int) $v->variant_id,
                'type' => (string) $v->type,
                'track_stock' => (bool) $v->track_stock,
            ];
        }

        $variantUnitsMap = [];
        foreach (
            DB::table('product_variant_units')
                ->where('merchant_id', $merchantId)
                ->whereNull('deleted_at')
                ->get(['product_variant_id', 'unit_id', 'conversion_value', 'cost']) as $pvu
        ) {
            $variantUnitsMap[(int) $pvu->product_variant_id][(int) $pvu->unit_id] = [
                'conversion_value' => (float) $pvu->conversion_value,
                'cost' => (float) $pvu->cost,
            ];
        }

        $itemsByWarehouse = [];
        $seenKeys = [];
        $validItemsCount = 0;

        if ($errors === []) {
            foreach ($rows as $entry) {
                $rowNum = $entry['row_number'];
                $raw = $entry['data'];

                $whRaw = ProductImportSchema::cleanString($raw['warehouse_code'] ?? null);
                $skuRaw = ProductImportSchema::cleanString($raw['sku'] ?? null);
                $unitRaw = ProductImportSchema::cleanString($raw['unit_code'] ?? null);
                $identifier = ($skuRaw ?? '-').' @ '.($whRaw ?? '-');

                if ($whRaw === null) {
                    $addError($sheetName, $rowNum, 'warehouse_code', $identifier, 'Kode lokasi stok/gudang wajib diisi.');

                    continue;
                }
                $whKey = ProductImportSchema::normalizeLookupKey($whRaw);
                $whMatch = $whByCode[$whKey] ?? $whByName[$whKey] ?? null;
                if ($whMatch === null) {
                    $addError($sheetName, $rowNum, 'warehouse_code', $identifier, "Lokasi stok/gudang '{$whRaw}' tidak ditemukan atau tidak aktif.");

                    continue;
                }
                $warehouseId = $whMatch['id'];
                if ($accessibleWarehouseIds !== null && ! in_array($warehouseId, $accessibleWarehouseIds, true)) {
                    $addError($sheetName, $rowNum, 'warehouse_code', $identifier, "Anda tidak memiliki akses cabang ke lokasi '{$whRaw}'.");

                    continue;
                }

                if ($skuRaw === null) {
                    $addError($sheetName, $rowNum, 'sku', $identifier, 'SKU wajib diisi.');

                    continue;
                }
                $varMatch = $variantsBySku[ProductImportSchema::normalizeLookupKey($skuRaw)] ?? null;
                if ($varMatch === null) {
                    $addError($sheetName, $rowNum, 'sku', $skuRaw, "SKU '{$skuRaw}' tidak ditemukan di katalog produk aktif.");

                    continue;
                }
                if ($varMatch['type'] === 'service' || ! $varMatch['track_stock']) {
                    $addError($sheetName, $rowNum, 'sku', $skuRaw, "Produk '{$skuRaw}' bertipe jasa atau tidak melacak stok.");

                    continue;
                }
                $variantId = $varMatch['variant_id'];

                if ($unitRaw === null) {
                    $addError($sheetName, $rowNum, 'unit_code', $skuRaw, 'Kode satuan wajib diisi.');

                    continue;
                }
                $uKey = ProductImportSchema::normalizeLookupKey($unitRaw);
                $unitId = $unitsByCode[$uKey] ?? $unitsByName[$uKey] ?? null;
                if ($unitId === null || ! isset($variantUnitsMap[$variantId][$unitId])) {
                    $addError($sheetName, $rowNum, 'unit_code', $skuRaw, "Satuan '{$unitRaw}' tidak terdaftar untuk SKU '{$skuRaw}'.");

                    continue;
                }
                $unitMeta = $variantUnitsMap[$variantId][$unitId];

                $dupKey = "{$warehouseId}:{$variantId}";
                if (isset($seenKeys[$dupKey])) {
                    $addError($sheetName, $rowNum, 'sku', $identifier, "SKU '{$skuRaw}' pada lokasi '{$whRaw}' duplikat dengan baris {$seenKeys[$dupKey]}.");

                    continue;
                }
                $seenKeys[$dupKey] = $rowNum;

                $qtyParsed = ProductImportSchema::parseNumeric($raw['quantity'] ?? null, 4);
                if ($qtyParsed === null || $qtyParsed === 'invalid') {
                    $addError($sheetName, $rowNum, 'quantity', $identifier, 'Jumlah (quantity) wajib berupa angka valid.');

                    continue;
                }
                $qtyVal = (float) $qtyParsed;
                if ($isOpening && $qtyVal <= 0) {
                    $addError($sheetName, $rowNum, 'quantity', $identifier, 'Untuk Saldo Awal (opening_stock), jumlah (quantity) wajib lebih besar dari 0.');

                    continue;
                }
                if (! $isOpening && $qtyVal == 0.0) {
                    $addError($sheetName, $rowNum, 'quantity', $identifier, 'Jumlah koreksi (quantity) tidak boleh 0.');

                    continue;
                }

                $costParsed = ProductImportSchema::parseNumeric($raw['unit_cost'] ?? null, 4);
                if ($costParsed === 'invalid' || ($costParsed !== null && (float) $costParsed < 0)) {
                    $addError($sheetName, $rowNum, 'unit_cost', $identifier, 'Harga modal satuan (unit_cost) harus berupa angka >= 0.');
                    $costParsed = null;
                }
                $unitCost = $costParsed !== null
                    ? (float) $costParsed
                    : ($isOpening ? (float) $unitMeta['cost'] : null);

                $batchNumber = ProductImportSchema::cleanString($raw['batch_number'] ?? null);
                if ($batchNumber !== null && mb_strlen($batchNumber) > 80) {
                    $addError($sheetName, $rowNum, 'batch_number', $identifier, 'Nomor batch maksimal 80 karakter.');
                }

                $expiryDate = ProductImportSchema::parseDate($raw['expiry_date'] ?? null);
                if ($expiryDate === 'invalid') {
                    $addError($sheetName, $rowNum, 'expiry_date', $identifier, 'Format tanggal kedaluwarsa (expiry_date) tidak valid. Gunakan YYYY-MM-DD.');
                    $expiryDate = null;
                }

                $notes = ProductImportSchema::cleanString($raw['notes'] ?? null);
                if ($notes !== null && mb_strlen($notes) > 255) {
                    $addError($sheetName, $rowNum, 'notes', $identifier, 'Catatan maksimal 255 karakter.');
                }

                $itemsByWarehouse[$warehouseId][] = [
                    'product_variant_id' => $variantId,
                    'unit_id' => $unitId,
                    'unit_quantity' => $qtyVal,
                    'conversion_rate' => $unitMeta['conversion_value'] > 0 ? $unitMeta['conversion_value'] : 1.0,
                    'unit_cost' => $unitCost ?? 0.0,
                    'batch_number' => $batchNumber,
                    'expiry_date' => $expiryDate,
                    'notes' => $notes,
                ];
                $validItemsCount++;
            }
        }

        return [
            'errors' => $errors,
            'items_by_warehouse' => $itemsByWarehouse,
            'summary' => [
                'total_rows' => count($rows),
                'valid_items' => $validItemsCount,
                'warehouses_count' => count($itemsByWarehouse),
                'errors_count' => count($errors),
            ],
        ];
    }

    /**
     * @return list<int>|null
     */
    private function resolveAccessibleWarehouseIds(int $merchantId): ?array
    {
        $user = auth()->guard('merchant')->user();
        if ($user === null || $user->hasRole('owner') || ! Schema::hasTable('user_branches') || ! Schema::hasTable('branch_warehouses')) {
            return null;
        }

        $branchIds = DB::table('user_branches')
            ->where('user_id', $user->id)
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
     * @return array{warehouses: list<array{code: string, name: string, is_system_outlet: bool}>, units: list<array{code: string, name: string}>, sample_skus: list<array{sku: string, name: string, unit_code: string}>}
     */
    private function loadTemplateReferences(int $merchantId): array
    {
        $hasCode = Schema::hasColumn('warehouses', 'code');
        $hasOutlet = Schema::hasColumn('warehouses', 'is_system_outlet');
        $accessibleIds = $this->resolveAccessibleWarehouseIds($merchantId);

        $whCols = ['id', 'name'];
        if ($hasCode) {
            $whCols[] = 'code';
        }
        if ($hasOutlet) {
            $whCols[] = 'is_system_outlet';
        }

        $warehouses = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->when($accessibleIds !== null, fn ($q) => $q->whereIn('id', $accessibleIds))
            ->when($hasOutlet, fn ($q) => $q->orderByDesc('is_system_outlet'))
            ->orderBy('name')
            ->get($whCols)
            ->map(static fn ($r): array => [
                'code' => $hasCode ? (string) ($r->code ?? $r->name) : (string) $r->name,
                'name' => (string) $r->name,
                'is_system_outlet' => $hasOutlet ? (bool) ($r->is_system_outlet ?? false) : false,
            ])
            ->all();

        $units = DB::table('units')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('merchant_id')->orWhere('merchant_id', $merchantId))
            ->orderBy('code')
            ->get(['code', 'name'])
            ->map(static fn ($r): array => ['code' => (string) $r->code, 'name' => (string) $r->name])
            ->all();

        $sampleSkus = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('product_variant_units as pvu', function ($join) use ($merchantId): void {
                $join->on('pvu.product_variant_id', '=', 'pv.id')
                    ->where('pvu.merchant_id', '=', $merchantId)
                    ->where('pvu.is_base', '=', true)
                    ->whereNull('pvu.deleted_at');
            })
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->where('p.track_stock', true)
            ->where('p.type', '<>', 'service')
            ->where('p.is_active', true)
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->orderBy('p.name')
            ->limit(200)
            ->get(['pv.sku', 'p.name', 'u.code as unit_code'])
            ->map(static fn ($r): array => [
                'sku' => (string) $r->sku,
                'name' => (string) $r->name,
                'unit_code' => (string) $r->unit_code,
            ])
            ->all();

        return [
            'warehouses' => $warehouses,
            'units' => $units,
            'sample_skus' => $sampleSkus,
        ];
    }

    private function requireMerchant(): int
    {
        abort_unless(MerchantContext::check(), 403, 'Merchant context is required.');

        return (int) MerchantContext::id();
    }
}
