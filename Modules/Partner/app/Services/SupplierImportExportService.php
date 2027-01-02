<?php

declare(strict_types=1);

namespace Modules\Partner\Services;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Core\Helpers\MerchantContext;
use Modules\Partner\Excel\PartnerExcelHelper;
use Modules\Partner\Excel\SupplierWorkbookExport;
use Modules\Partner\Models\Supplier;
use Modules\Product\Excel\ProductImportSchema;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SupplierImportExportService
{
    public function downloadTemplate(): BinaryFileResponse
    {
        $merchantId = $this->requireMerchant();
        $references = $this->loadTemplateReferences($merchantId);

        return Excel::download(
            new SupplierWorkbookExport(references: $references),
            'template-import-pemasok-'.now()->format('Ymd-His').'.xlsx',
        );
    }

    public function exportExisting(Request $request): BinaryFileResponse
    {
        $merchantId = $this->requireMerchant();
        $references = $this->loadTemplateReferences($merchantId);

        $query = Supplier::query()
            ->where('merchant_id', $merchantId)
            ->orderBy('name')
            ->orderBy('id');

        $isActive = $request->input('filter.is_active') ?? $request->input('is_active');
        if ($isActive !== null && $isActive !== '') {
            $query->where('is_active', filter_var($isActive, FILTER_VALIDATE_BOOLEAN));
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(code) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(phone, \'\')) LIKE ?', [$like]);
            });
        }

        $suppliers = $query->get();
        $supplierRows = [];
        $supplierCodeById = [];

        foreach ($suppliers as $supplier) {
            $supplierCodeById[(int) $supplier->id] = (string) $supplier->code;
            $supplierRows[] = [
                ProductImportSchema::sanitizeExportCell((string) $supplier->code),
                ProductImportSchema::sanitizeExportCell((string) $supplier->name),
                ProductImportSchema::sanitizeExportCell((string) ($supplier->contact_person ?? '')),
                ProductImportSchema::sanitizeExportCell((string) ($supplier->phone ?? '')),
                ProductImportSchema::sanitizeExportCell((string) ($supplier->email ?? '')),
                ProductImportSchema::sanitizeExportCell((string) ($supplier->tax_id ?? '')),
                ProductImportSchema::sanitizeExportCell((string) ($supplier->address ?? '')),
                ProductImportSchema::sanitizeExportCell((string) ($supplier->postal_code ?? '')),
                (int) ($supplier->payment_term_days ?? 0),
                ProductImportSchema::sanitizeExportCell((string) ($supplier->bank_name ?? '')),
                ProductImportSchema::sanitizeExportCell((string) ($supplier->bank_account_name ?? '')),
                ProductImportSchema::sanitizeExportCell((string) ($supplier->bank_account_number ?? '')),
                $supplier->is_active ? 'YA' : 'TIDAK',
                ProductImportSchema::sanitizeExportCell((string) ($supplier->notes ?? '')),
            ];
        }

        $catalogRows = [];
        $supplierIds = array_keys($supplierCodeById);
        if ($supplierIds !== [] && Schema::hasTable('product_supplier') && Schema::hasTable('product_variants')) {
            $hasExtendedCols = Schema::hasColumn('product_supplier', 'contract_price');
            $cols = ['ps.supplier_id', 'ps.product_id'];
            if ($hasExtendedCols) {
                $cols = [...$cols, 'ps.supplier_sku', 'ps.contract_price', 'ps.min_order_qty', 'ps.lead_time_days', 'ps.is_preferred'];
            }

            $catalogRecords = DB::table('product_supplier as ps')
                ->where('ps.merchant_id', $merchantId)
                ->whereIn('ps.supplier_id', $supplierIds)
                ->orderBy('ps.supplier_id')
                ->orderBy('ps.product_id')
                ->get($cols);

            $productIds = $catalogRecords->pluck('product_id')->unique()->values()->all();
            $defaultSkuByProduct = [];
            if ($productIds !== []) {
                $variants = DB::table('product_variants')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('product_id', $productIds)
                    ->whereNull('deleted_at')
                    ->orderByDesc('is_default')
                    ->orderBy('id')
                    ->get(['product_id', 'sku']);

                foreach ($variants as $v) {
                    $defaultSkuByProduct[(int) $v->product_id] ??= (string) $v->sku;
                }
            }

            foreach ($catalogRecords as $rec) {
                $sku = $defaultSkuByProduct[(int) $rec->product_id] ?? null;
                $supCode = $supplierCodeById[(int) $rec->supplier_id] ?? null;
                if ($sku === null || $supCode === null) {
                    continue;
                }

                $catalogRows[] = [
                    ProductImportSchema::sanitizeExportCell($supCode),
                    ProductImportSchema::sanitizeExportCell($sku),
                    $hasExtendedCols ? ProductImportSchema::sanitizeExportCell((string) ($rec->supplier_sku ?? '')) : '',
                    $hasExtendedCols && $rec->contract_price !== null ? round((float) $rec->contract_price, 2) : '',
                    $hasExtendedCols && $rec->min_order_qty !== null ? (float) $rec->min_order_qty : '',
                    $hasExtendedCols && $rec->lead_time_days !== null ? (int) $rec->lead_time_days : '',
                    $hasExtendedCols && (bool) ($rec->is_preferred ?? false) ? 'YA' : 'TIDAK',
                ];
            }
        }

        return Excel::download(
            new SupplierWorkbookExport(
                supplierRows: $supplierRows,
                catalogRows: $catalogRows,
                references: $references,
            ),
            'data-pemasok-'.now()->format('Ymd-His').'.xlsx',
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function preview(UploadedFile $file, array $options): array
    {
        $merchantId = $this->requireMerchant();
        $mode = (string) ($options['mode'] ?? 'create_only');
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
        $mode = (string) ($options['mode'] ?? 'create_only');
        $userId = auth()->guard('merchant')->id();
        $analysis = $this->analyze($file->getRealPath(), $merchantId, $mode);

        if ($analysis['errors'] !== []) {
            throw ValidationException::withMessages([
                'file' => 'Terdapat '.count($analysis['errors']).' kesalahan validasi pada file Excel.',
                'import_errors' => array_slice($analysis['errors'], 0, 100),
            ]);
        }

        $codeToSupplierId = $analysis['existing_supplier_ids'];

        DB::transaction(function () use ($analysis, $merchantId, $userId, &$codeToSupplierId): void {
            foreach ($analysis['suppliers'] as $item) {
                if ($item['existing_id'] !== null) {
                    $supplier = Supplier::query()
                        ->where('merchant_id', $merchantId)
                        ->lockForUpdate()
                        ->findOrFail((int) $item['existing_id']);
                    $supplier->fill($item['attributes']);
                    $supplier->updated_by = $userId;
                    $supplier->save();
                } else {
                    $supplier = new Supplier;
                    $supplier->merchant_id = $merchantId;
                    $supplier->code = $item['code'] ?? $this->generateUniqueCode($merchantId);
                    $supplier->fill($item['attributes']);
                    $supplier->created_by = $userId;
                    $supplier->updated_by = $userId;
                    $supplier->save();
                }

                $codeToSupplierId[ProductImportSchema::normalizeLookupKey((string) $supplier->code)] = (int) $supplier->id;
            }

            if ($analysis['catalog'] !== [] && Schema::hasTable('product_supplier')) {
                $hasExtendedCols = Schema::hasColumn('product_supplier', 'contract_price');
                $now = now();

                foreach ($analysis['catalog'] as $cat) {
                    $supplierId = $codeToSupplierId[$cat['supplier_code_lower']] ?? null;
                    if ($supplierId === null) {
                        continue;
                    }

                    $productId = (int) $cat['product_id'];
                    if ($hasExtendedCols && $cat['is_preferred']) {
                        DB::table('product_supplier')
                            ->where('merchant_id', $merchantId)
                            ->where('product_id', $productId)
                            ->where('supplier_id', '<>', $supplierId)
                            ->update(['is_preferred' => false, 'updated_at' => $now]);
                    }

                    $existing = DB::table('product_supplier')
                        ->where('merchant_id', $merchantId)
                        ->where('supplier_id', $supplierId)
                        ->where('product_id', $productId)
                        ->first();

                    $payload = ['updated_at' => $now];
                    if ($hasExtendedCols) {
                        $payload['supplier_sku'] = $cat['supplier_sku'];
                        $payload['contract_price'] = $cat['contract_price'];
                        $payload['min_order_qty'] = $cat['min_order_qty'];
                        $payload['lead_time_days'] = $cat['lead_time_days'];
                        $payload['is_preferred'] = $cat['is_preferred'];
                    }

                    if ($existing !== null) {
                        DB::table('product_supplier')->where('id', $existing->id)->update($payload);
                    } else {
                        DB::table('product_supplier')->insert([
                            ...$payload,
                            'merchant_id' => $merchantId,
                            'supplier_id' => $supplierId,
                            'product_id' => $productId,
                            'created_at' => $now,
                        ]);
                    }
                }
            }
        });

        return [
            'summary' => $analysis['summary'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function analyze(string $absolutePath, int $merchantId, string $mode): array
    {
        $isUpsert = $mode === 'upsert_by_code';
        $sheets = PartnerExcelHelper::readSheets($absolutePath, [
            'suppliers' => [PartnerExcelHelper::SHEET_SUPPLIERS, 'supplier', 'suppliers'],
            'catalog' => [PartnerExcelHelper::SHEET_SUPPLIER_CATALOG, 'supplier_catalog', 'katalog'],
        ], fallbackFirstSheetKey: 'suppliers');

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

        $supSheetName = $sheets['suppliers']['sheet_name'];
        $supRows = $sheets['suppliers']['rows'];
        $catRows = $sheets['catalog']['rows'];
        $totalRows = count($supRows) + count($catRows);

        if ($totalRows === 0) {
            $addError($supSheetName, 1, null, null, 'File Excel tidak memiliki baris data untuk diimpor.');
        }

        if ($supRows === [] && ! ($isUpsert && $catRows !== [])) {
            $addError($supSheetName, 1, null, null, 'Sheet Pemasok tidak memiliki baris data.');
        }

        if ($totalRows > PartnerExcelHelper::MAX_ROWS) {
            $addError($supSheetName, 0, null, null, 'Total baris melebihi batas maksimum '.PartnerExcelHelper::MAX_ROWS.' baris per file.');
        }

        if ($supRows !== [] && ! in_array('name', $sheets['suppliers']['headers'], true)) {
            $addError($supSheetName, 1, 'name', null, "Kolom wajib 'name' tidak ditemukan pada baris header.");
        }

        if ($catRows !== []) {
            foreach (['supplier_code', 'product_sku'] as $req) {
                if (! in_array($req, $sheets['catalog']['headers'], true)) {
                    $addError(PartnerExcelHelper::SHEET_SUPPLIER_CATALOG, 1, $req, null, "Kolom wajib '{$req}' tidak ditemukan pada baris header.");
                }
            }
        }

        $existingSupplierIds = [];
        foreach (DB::table('suppliers')->where('merchant_id', $merchantId)->whereNull('deleted_at')->get(['id', 'code']) as $row) {
            $existingSupplierIds[ProductImportSchema::normalizeLookupKey((string) $row->code)] = (int) $row->id;
        }

        $productIdBySku = [];
        if ($catRows !== [] && Schema::hasTable('product_variants')) {
            $variantRows = DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('pv.merchant_id', $merchantId)
                ->where('p.merchant_id', $merchantId)
                ->whereNull('pv.deleted_at')
                ->whereNull('p.deleted_at')
                ->get(['pv.sku', 'p.id as product_id']);

            foreach ($variantRows as $v) {
                $productIdBySku[ProductImportSchema::normalizeLookupKey((string) $v->sku)] = (int) $v->product_id;
            }
        }

        $parsedSuppliers = [];
        $seenCodes = [];
        $newCount = 0;
        $updatedCount = 0;

        if ($errors === []) {
            foreach ($supRows as $entry) {
                $rowNum = $entry['row_number'];
                $raw = $entry['data'];

                $code = ProductImportSchema::cleanString($raw['code'] ?? null);
                $name = ProductImportSchema::cleanString($raw['name'] ?? null);
                $identifier = $code ?? $name ?? "Baris {$rowNum}";

                if ($name === null) {
                    $addError($supSheetName, $rowNum, 'name', $identifier, 'Nama pemasok wajib diisi.');
                } elseif (mb_strlen($name) > 150) {
                    $addError($supSheetName, $rowNum, 'name', $identifier, 'Nama pemasok maksimal 150 karakter.');
                }

                $codeLower = null;
                $existingId = null;
                if ($code !== null) {
                    if (mb_strlen($code) > 30) {
                        $addError($supSheetName, $rowNum, 'code', $identifier, 'Kode pemasok maksimal 30 karakter.');
                    } else {
                        $codeLower = ProductImportSchema::normalizeLookupKey($code);
                        if (isset($seenCodes[$codeLower])) {
                            $addError($supSheetName, $rowNum, 'code', $code, "Kode pemasok '{$code}' duplikat dengan baris {$seenCodes[$codeLower]}.");
                        } else {
                            $seenCodes[$codeLower] = $rowNum;
                        }

                        $existingId = $existingSupplierIds[$codeLower] ?? null;
                        if ($existingId !== null && ! $isUpsert) {
                            $addError($supSheetName, $rowNum, 'code', $code, "Kode pemasok '{$code}' sudah terdaftar. Gunakan mode Upsert untuk memperbarui.");
                        }
                    }
                }

                $email = ProductImportSchema::cleanString($raw['email'] ?? null);
                if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    $addError($supSheetName, $rowNum, 'email', $identifier, "Format email '{$email}' tidak valid.");
                }

                $termDays = ProductImportSchema::parseNumeric($raw['payment_term_days'] ?? null, 0);
                if ($termDays === 'invalid' || ($termDays !== null && ((int) $termDays < 0 || (int) $termDays > 3650))) {
                    $addError($supSheetName, $rowNum, 'payment_term_days', $identifier, 'Termin pembayaran (payment_term_days) harus berupa angka 0–3650 hari.');
                    $termDays = '0';
                }

                $isActiveParsed = ProductImportSchema::parseBoolean($raw['is_active'] ?? null);
                if ($isActiveParsed === 'invalid') {
                    $addError($supSheetName, $rowNum, 'is_active', $identifier, 'Kolom is_active harus bernilai YA atau TIDAK.');
                    $isActiveParsed = true;
                }

                if ($existingId === null) {
                    $newCount++;
                } else {
                    $updatedCount++;
                }

                $parsedSuppliers[] = [
                    'existing_id' => $existingId,
                    'code' => $code,
                    'attributes' => [
                        'name' => $name ?? '',
                        'contact_person' => Str::limit((string) (ProductImportSchema::cleanString($raw['contact_person'] ?? null) ?? ''), 150, '') ?: null,
                        'phone' => Str::limit((string) (ProductImportSchema::cleanString($raw['phone'] ?? null) ?? ''), 25, '') ?: null,
                        'email' => $email,
                        'tax_id' => Str::limit((string) (ProductImportSchema::cleanString($raw['tax_id'] ?? null) ?? ''), 30, '') ?: null,
                        'address' => ProductImportSchema::cleanString($raw['address'] ?? null),
                        'postal_code' => Str::limit((string) (ProductImportSchema::cleanString($raw['postal_code'] ?? null) ?? ''), 10, '') ?: null,
                        'payment_term_days' => (int) ($termDays ?? 0),
                        'bank_name' => Str::limit((string) (ProductImportSchema::cleanString($raw['bank_name'] ?? null) ?? ''), 100, '') ?: null,
                        'bank_account_name' => Str::limit((string) (ProductImportSchema::cleanString($raw['bank_account_name'] ?? null) ?? ''), 150, '') ?: null,
                        'bank_account_number' => Str::limit((string) (ProductImportSchema::cleanString($raw['bank_account_number'] ?? null) ?? ''), 50, '') ?: null,
                        'is_active' => (bool) ($isActiveParsed ?? true),
                        'notes' => ProductImportSchema::cleanString($raw['notes'] ?? null),
                    ],
                ];
            }

            $parsedCatalog = [];
            $seenCatalogKeys = [];
            foreach ($catRows as $entry) {
                $rowNum = $entry['row_number'];
                $raw = $entry['data'];

                $supCode = ProductImportSchema::cleanString($raw['supplier_code'] ?? null);
                $sku = ProductImportSchema::cleanString($raw['product_sku'] ?? null);
                $identifier = ($supCode ?? '-').' / '.($sku ?? '-');

                if ($supCode === null) {
                    $addError(PartnerExcelHelper::SHEET_SUPPLIER_CATALOG, $rowNum, 'supplier_code', $identifier, 'Kode pemasok (supplier_code) wajib diisi.');

                    continue;
                }

                $supCodeLower = ProductImportSchema::normalizeLookupKey($supCode);
                if (! isset($seenCodes[$supCodeLower]) && ! isset($existingSupplierIds[$supCodeLower])) {
                    $addError(PartnerExcelHelper::SHEET_SUPPLIER_CATALOG, $rowNum, 'supplier_code', $supCode, "Pemasok '{$supCode}' tidak ditemukan di Sheet Pemasok maupun database.");

                    continue;
                }

                if ($sku === null) {
                    $addError(PartnerExcelHelper::SHEET_SUPPLIER_CATALOG, $rowNum, 'product_sku', $identifier, 'SKU produk (product_sku) wajib diisi.');

                    continue;
                }

                $skuLower = ProductImportSchema::normalizeLookupKey($sku);
                $productId = $productIdBySku[$skuLower] ?? null;
                if ($productId === null) {
                    $addError(PartnerExcelHelper::SHEET_SUPPLIER_CATALOG, $rowNum, 'product_sku', $sku, "SKU produk '{$sku}' tidak ditemukan di katalog produk merchant ini.");

                    continue;
                }

                $catKey = "{$supCodeLower}:{$productId}";
                if (isset($seenCatalogKeys[$catKey])) {
                    $addError(PartnerExcelHelper::SHEET_SUPPLIER_CATALOG, $rowNum, 'product_sku', $identifier, "Pasangan pemasok & produk duplikat dengan baris {$seenCatalogKeys[$catKey]}.");

                    continue;
                }
                $seenCatalogKeys[$catKey] = $rowNum;

                $contractPrice = ProductImportSchema::parseNumeric($raw['contract_price'] ?? null, 4);
                if ($contractPrice === 'invalid' || ($contractPrice !== null && (float) $contractPrice < 0)) {
                    $addError(PartnerExcelHelper::SHEET_SUPPLIER_CATALOG, $rowNum, 'contract_price', $identifier, 'Harga kontrak (contract_price) harus berupa angka >= 0.');
                    $contractPrice = null;
                }

                $moq = ProductImportSchema::parseNumeric($raw['min_order_qty'] ?? null, 4);
                if ($moq === 'invalid' || ($moq !== null && (float) $moq <= 0)) {
                    $addError(PartnerExcelHelper::SHEET_SUPPLIER_CATALOG, $rowNum, 'min_order_qty', $identifier, 'Minimum order (min_order_qty) harus berupa angka > 0.');
                    $moq = null;
                }

                $leadDays = ProductImportSchema::parseNumeric($raw['lead_time_days'] ?? null, 0);
                if ($leadDays === 'invalid' || ($leadDays !== null && (int) $leadDays < 0)) {
                    $addError(PartnerExcelHelper::SHEET_SUPPLIER_CATALOG, $rowNum, 'lead_time_days', $identifier, 'Lead time (lead_time_days) harus berupa angka >= 0.');
                    $leadDays = null;
                }

                $isPref = ProductImportSchema::parseBoolean($raw['is_preferred'] ?? null);
                if ($isPref === 'invalid') {
                    $addError(PartnerExcelHelper::SHEET_SUPPLIER_CATALOG, $rowNum, 'is_preferred', $identifier, 'Kolom is_preferred harus bernilai YA atau TIDAK.');
                    $isPref = false;
                }

                $parsedCatalog[] = [
                    'supplier_code_lower' => $supCodeLower,
                    'product_id' => $productId,
                    'supplier_sku' => Str::limit((string) (ProductImportSchema::cleanString($raw['supplier_sku'] ?? null) ?? ''), 100, '') ?: null,
                    'contract_price' => $contractPrice,
                    'min_order_qty' => $moq,
                    'lead_time_days' => $leadDays !== null ? (int) $leadDays : null,
                    'is_preferred' => (bool) ($isPref ?? false),
                ];
            }
        } else {
            $parsedCatalog = [];
        }

        return [
            'errors' => $errors,
            'suppliers' => $parsedSuppliers,
            'catalog' => $parsedCatalog,
            'existing_supplier_ids' => $existingSupplierIds,
            'summary' => [
                'total_rows' => $totalRows,
                'new_records' => $newCount,
                'updated_records' => $updatedCount,
                'catalog_items' => count($parsedCatalog),
                'errors_count' => count($errors),
            ],
        ];
    }

    /**
     * @return array{suppliers: list<array{code: string, name: string}>, product_skus: list<array{sku: string, name: string}>}
     */
    private function loadTemplateReferences(int $merchantId): array
    {
        $suppliers = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('code')
            ->limit(200)
            ->get(['code', 'name'])
            ->map(static fn ($r): array => ['code' => (string) $r->code, 'name' => (string) $r->name])
            ->all();

        $skus = [];
        if (Schema::hasTable('product_variants') && Schema::hasTable('products')) {
            $skus = DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('pv.merchant_id', $merchantId)
                ->where('p.merchant_id', $merchantId)
                ->where('pv.is_default', true)
                ->where('p.is_active', true)
                ->whereNull('pv.deleted_at')
                ->whereNull('p.deleted_at')
                ->orderBy('p.name')
                ->limit(200)
                ->get(['pv.sku', 'p.name'])
                ->map(static fn ($r): array => ['sku' => (string) $r->sku, 'name' => (string) $r->name])
                ->all();
        }

        return [
            'suppliers' => $suppliers,
            'product_skus' => $skus,
        ];
    }

    private function generateUniqueCode(int $merchantId): string
    {
        do {
            $code = 'SUP-'.Str::upper(Str::random(6));
        } while (DB::table('suppliers')->where('merchant_id', $merchantId)->where('code', $code)->whereNull('deleted_at')->exists());

        return $code;
    }

    private function requireMerchant(): int
    {
        abort_unless(MerchantContext::check(), 403, 'Merchant context is required.');

        return (int) MerchantContext::id();
    }
}
