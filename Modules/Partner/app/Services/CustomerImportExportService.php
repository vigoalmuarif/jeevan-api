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
use Modules\Partner\Excel\CustomerWorkbookExport;
use Modules\Partner\Excel\PartnerExcelHelper;
use Modules\Partner\Models\Customer;
use Modules\Product\Excel\ProductImportSchema;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CustomerImportExportService
{
    public function downloadTemplate(): BinaryFileResponse
    {
        $merchantId = $this->requireMerchant();
        $groups = $this->loadActiveGroups($merchantId);

        return Excel::download(
            new CustomerWorkbookExport(customerGroups: array_values($groups)),
            'template-import-pelanggan-'.now()->format('Ymd-His').'.xlsx',
        );
    }

    public function exportExisting(Request $request): BinaryFileResponse
    {
        $merchantId = $this->requireMerchant();
        $groupsByLower = $this->loadActiveGroups($merchantId);
        $groupNameById = [];
        foreach ($groupsByLower as $g) {
            $groupNameById[$g['id']] = $g['name'];
        }

        $query = Customer::query()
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
                    ->orWhereRaw('LOWER(COALESCE(phone, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$like]);
            });
        }

        $rows = [];
        foreach ($query->get() as $customer) {
            $groupName = $customer->customer_group_id !== null
                ? ($groupNameById[(int) $customer->customer_group_id] ?? '')
                : '';

            $rows[] = [
                ProductImportSchema::sanitizeExportCell((string) $customer->code),
                ProductImportSchema::sanitizeExportCell((string) $customer->name),
                (string) ($customer->type ?: 'individual'),
                ProductImportSchema::sanitizeExportCell($groupName),
                ProductImportSchema::sanitizeExportCell((string) ($customer->contact_person ?? '')),
                ProductImportSchema::sanitizeExportCell((string) ($customer->phone ?? '')),
                ProductImportSchema::sanitizeExportCell((string) ($customer->email ?? '')),
                ProductImportSchema::sanitizeExportCell((string) ($customer->tax_id ?? '')),
                ProductImportSchema::sanitizeExportCell((string) ($customer->address ?? '')),
                ProductImportSchema::sanitizeExportCell((string) ($customer->postal_code ?? '')),
                round((float) ($customer->credit_limit ?? 0), 2),
                (int) ($customer->payment_term_days ?? 0),
                $customer->is_active ? 'YA' : 'TIDAK',
                ProductImportSchema::sanitizeExportCell((string) ($customer->notes ?? '')),
            ];
        }

        return Excel::download(
            new CustomerWorkbookExport(
                customerRows: $rows,
                customerGroups: array_values($groupsByLower),
            ),
            'data-pelanggan-'.now()->format('Ymd-His').'.xlsx',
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

        DB::transaction(function () use ($analysis, $merchantId, $userId): void {
            $createdGroupIds = [];
            if ($analysis['pending_groups'] !== [] && Schema::hasTable('customer_groups')) {
                $now = now();
                foreach ($analysis['pending_groups'] as $groupName) {
                    $key = ProductImportSchema::normalizeLookupKey($groupName);
                    $existingId = DB::table('customer_groups')
                        ->where('merchant_id', $merchantId)
                        ->whereNull('deleted_at')
                        ->whereRaw('LOWER(name) = ?', [$key])
                        ->value('id');

                    if ($existingId !== null) {
                        $createdGroupIds[$key] = (int) $existingId;

                        continue;
                    }

                    $createdGroupIds[$key] = (int) DB::table('customer_groups')->insertGetId([
                        'merchant_id' => $merchantId,
                        'name' => Str::limit($groupName, 100, ''),
                        'is_active' => true,
                        'created_by' => $userId,
                        'updated_by' => $userId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            foreach ($analysis['customers'] as $item) {
                $attrs = $item['attributes'];
                if ($attrs['customer_group_id'] === null && ! empty($item['pending_group_key'])) {
                    $attrs['customer_group_id'] = $createdGroupIds[$item['pending_group_key']] ?? null;
                }

                if ($item['existing_id'] !== null) {
                    $customer = Customer::query()
                        ->where('merchant_id', $merchantId)
                        ->lockForUpdate()
                        ->findOrFail((int) $item['existing_id']);
                    $customer->fill($attrs);
                    $customer->updated_by = $userId;
                    $customer->save();
                } else {
                    $customer = new Customer;
                    $customer->merchant_id = $merchantId;
                    $customer->code = $item['code'] ?? $this->generateUniqueCode($merchantId);
                    $customer->fill($attrs);
                    $customer->created_by = $userId;
                    $customer->updated_by = $userId;
                    $customer->save();
                }
            }
        });

        return [
            'summary' => $analysis['summary'],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function analyze(string $absolutePath, int $merchantId, array $options): array
    {
        $isUpsert = ((string) ($options['mode'] ?? 'create_only')) === 'upsert_by_code';
        $autoCreateGroups = (bool) ($options['auto_create_groups'] ?? false);

        $sheets = PartnerExcelHelper::readSheets($absolutePath, [
            'customers' => [PartnerExcelHelper::SHEET_CUSTOMERS, 'customer', 'customers', 'member'],
        ], fallbackFirstSheetKey: 'customers');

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

        $sheetName = $sheets['customers']['sheet_name'];
        $rows = $sheets['customers']['rows'];
        $totalRows = count($rows);

        if ($totalRows === 0) {
            $addError($sheetName, 1, null, null, 'Sheet Pelanggan tidak memiliki baris data untuk diimpor.');
        }

        if ($totalRows > PartnerExcelHelper::MAX_ROWS) {
            $addError($sheetName, 0, null, null, 'Total baris melebihi batas maksimum '.PartnerExcelHelper::MAX_ROWS.' baris per file.');
        }

        if ($rows !== [] && ! in_array('name', $sheets['customers']['headers'], true)) {
            $addError($sheetName, 1, 'name', null, "Kolom wajib 'name' tidak ditemukan pada baris header.");
        }

        $existingByCode = [];
        foreach (DB::table('customers')->where('merchant_id', $merchantId)->whereNull('deleted_at')->get(['id', 'code']) as $r) {
            $existingByCode[ProductImportSchema::normalizeLookupKey((string) $r->code)] = (int) $r->id;
        }

        $groupsByLower = $this->loadActiveGroups($merchantId);
        $pendingGroups = [];
        $seenCodes = [];
        $parsedCustomers = [];
        $newCount = 0;
        $updatedCount = 0;

        if ($errors === []) {
            foreach ($rows as $entry) {
                $rowNum = $entry['row_number'];
                $raw = $entry['data'];

                $code = ProductImportSchema::cleanString($raw['code'] ?? null);
                $name = ProductImportSchema::cleanString($raw['name'] ?? null);
                $identifier = $code ?? $name ?? "Baris {$rowNum}";

                if ($name === null) {
                    $addError($sheetName, $rowNum, 'name', $identifier, 'Nama pelanggan wajib diisi.');
                } elseif (mb_strlen($name) > 150) {
                    $addError($sheetName, $rowNum, 'name', $identifier, 'Nama pelanggan maksimal 150 karakter.');
                }

                $existingId = null;
                if ($code !== null) {
                    if (mb_strlen($code) > 30) {
                        $addError($sheetName, $rowNum, 'code', $identifier, 'Kode pelanggan maksimal 30 karakter.');
                    } else {
                        $codeLower = ProductImportSchema::normalizeLookupKey($code);
                        if (isset($seenCodes[$codeLower])) {
                            $addError($sheetName, $rowNum, 'code', $code, "Kode pelanggan '{$code}' duplikat dengan baris {$seenCodes[$codeLower]}.");
                        } else {
                            $seenCodes[$codeLower] = $rowNum;
                        }

                        $existingId = $existingByCode[$codeLower] ?? null;
                        if ($existingId !== null && ! $isUpsert) {
                            $addError($sheetName, $rowNum, 'code', $code, "Kode pelanggan '{$code}' sudah terdaftar. Gunakan mode Upsert untuk memperbarui.");
                        }
                    }
                }

                $typeRaw = ProductImportSchema::cleanString($raw['type'] ?? null);
                $type = $typeRaw !== null ? mb_strtolower($typeRaw) : 'individual';
                if (! in_array($type, ['individual', 'company'], true)) {
                    $addError($sheetName, $rowNum, 'type', $identifier, "Tipe pelanggan '{$typeRaw}' tidak valid. Gunakan: individual atau company.");
                    $type = 'individual';
                }

                $groupRaw = ProductImportSchema::cleanString($raw['customer_group_name'] ?? null);
                $groupId = null;
                $pendingGroupKey = null;
                if ($groupRaw !== null) {
                    $gKey = ProductImportSchema::normalizeLookupKey($groupRaw);
                    if (isset($groupsByLower[$gKey])) {
                        $groupId = $groupsByLower[$gKey]['id'];
                    } elseif ($autoCreateGroups) {
                        $pendingGroups[$gKey] ??= $groupRaw;
                        $pendingGroupKey = $gKey;
                    } else {
                        $addError($sheetName, $rowNum, 'customer_group_name', $identifier, "Grup pelanggan '{$groupRaw}' tidak ditemukan. Aktifkan opsi auto-create grup atau buat grup terlebih dahulu.");
                    }
                }

                $email = ProductImportSchema::cleanString($raw['email'] ?? null);
                if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    $addError($sheetName, $rowNum, 'email', $identifier, "Format email '{$email}' tidak valid.");
                }

                $creditLimit = ProductImportSchema::parseNumeric($raw['credit_limit'] ?? null, 2);
                if ($creditLimit === 'invalid' || ($creditLimit !== null && (float) $creditLimit < 0)) {
                    $addError($sheetName, $rowNum, 'credit_limit', $identifier, 'Limit kredit (credit_limit) harus berupa angka >= 0.');
                    $creditLimit = '0.00';
                }

                $termDays = ProductImportSchema::parseNumeric($raw['payment_term_days'] ?? null, 0);
                if ($termDays === 'invalid' || ($termDays !== null && ((int) $termDays < 0 || (int) $termDays > 3650))) {
                    $addError($sheetName, $rowNum, 'payment_term_days', $identifier, 'Termin pembayaran (payment_term_days) harus berupa angka 0–3650 hari.');
                    $termDays = '0';
                }

                $isActiveParsed = ProductImportSchema::parseBoolean($raw['is_active'] ?? null);
                if ($isActiveParsed === 'invalid') {
                    $addError($sheetName, $rowNum, 'is_active', $identifier, 'Kolom is_active harus bernilai YA atau TIDAK.');
                    $isActiveParsed = true;
                }

                if ($existingId === null) {
                    $newCount++;
                } else {
                    $updatedCount++;
                }

                $parsedCustomers[] = [
                    'existing_id' => $existingId,
                    'code' => $code,
                    'pending_group_key' => $pendingGroupKey,
                    'attributes' => [
                        'name' => $name ?? '',
                        'type' => $type,
                        'customer_group_id' => $groupId,
                        'contact_person' => Str::limit((string) (ProductImportSchema::cleanString($raw['contact_person'] ?? null) ?? ''), 150, '') ?: null,
                        'phone' => Str::limit((string) (ProductImportSchema::cleanString($raw['phone'] ?? null) ?? ''), 25, '') ?: null,
                        'email' => $email,
                        'tax_id' => Str::limit((string) (ProductImportSchema::cleanString($raw['tax_id'] ?? null) ?? ''), 30, '') ?: null,
                        'address' => ProductImportSchema::cleanString($raw['address'] ?? null),
                        'postal_code' => Str::limit((string) (ProductImportSchema::cleanString($raw['postal_code'] ?? null) ?? ''), 10, '') ?: null,
                        'credit_limit' => $creditLimit ?? '0.00',
                        'payment_term_days' => (int) ($termDays ?? 0),
                        'is_active' => (bool) ($isActiveParsed ?? true),
                        'notes' => ProductImportSchema::cleanString($raw['notes'] ?? null),
                    ],
                ];
            }
        }

        return [
            'errors' => $errors,
            'customers' => $parsedCustomers,
            'pending_groups' => array_values($pendingGroups),
            'summary' => [
                'total_rows' => $totalRows,
                'new_records' => $newCount,
                'updated_records' => $updatedCount,
                'auto_created_groups' => count($pendingGroups),
                'errors_count' => count($errors),
            ],
        ];
    }

    /**
     * @return array<string, array{id: int, name: string}>
     */
    private function loadActiveGroups(int $merchantId): array
    {
        if (! Schema::hasTable('customer_groups')) {
            return [];
        }

        $map = [];
        foreach (DB::table('customer_groups')->where('merchant_id', $merchantId)->where('is_active', true)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']) as $row) {
            $map[ProductImportSchema::normalizeLookupKey((string) $row->name)] = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
            ];
        }

        return $map;
    }

    private function generateUniqueCode(int $merchantId): string
    {
        do {
            $code = Str::upper(Str::random(8));
        } while (DB::table('customers')->where('merchant_id', $merchantId)->where('code', $code)->whereNull('deleted_at')->exists());

        return $code;
    }

    private function requireMerchant(): int
    {
        abort_unless(MerchantContext::check(), 403, 'Merchant context is required.');

        return (int) MerchantContext::id();
    }
}
