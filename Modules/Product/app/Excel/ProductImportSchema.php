<?php

declare(strict_types=1);

namespace Modules\Product\Excel;

use PhpOffice\PhpSpreadsheet\Shared\Date;

final class ProductImportSchema
{
    public const MAX_TOTAL_ROWS = 10000;

    public const SYNC_ROW_THRESHOLD = 500;

    public const SHEET_PRODUCTS = 'Produk & Varian';

    public const SHEET_ADDITIONAL_UNITS = 'Satuan Tambahan';

    public const SHEET_SPECIAL_PRICES = 'Harga Khusus';

    public const SHEET_OPENING_STOCK = 'Stok Awal';

    public const SHEET_REFERENCE = 'Panduan & Referensi';

    /** @var list<string> */
    public const PRODUCT_HEADERS = [
        'product_group_key',
        'name',
        'type',
        'sku',
        'variant_name',
        'is_default_variant',
        'category_codes',
        'brand_name',
        'base_unit_code',
        'barcode',
        'cost',
        'default_price',
        'is_taxable',
        'tax_code',
        'tax_rate',
        'track_stock',
        'can_be_sold',
        'can_be_purchased',
        'min_stock',
        'weight',
        'supplier_codes',
        'branch_allocation',
        'assortment_group_codes',
        'is_active',
        'description',
        'modifier_groups',
        'send_to_kitchen',
    ];

    /** @var list<string> */
    public const REQUIRED_PRODUCT_HEADERS = [
        'name',
        'sku',
        'base_unit_code',
    ];

    /** @var list<string> */
    public const ADDITIONAL_UNIT_HEADERS = [
        'sku',
        'unit_code',
        'conversion_value',
        'barcode',
        'cost',
        'default_price',
    ];

    /** @var list<string> */
    public const REQUIRED_ADDITIONAL_UNIT_HEADERS = [
        'sku',
        'unit_code',
        'conversion_value',
    ];

    /** @var list<string> */
    public const SPECIAL_PRICE_HEADERS = [
        'sku',
        'unit_code',
        'price_list_code',
        'branch_code',
        'min_qty',
        'pricing_mode',
        'price',
        'reason',
    ];

    /** @var list<string> */
    public const REQUIRED_SPECIAL_PRICE_HEADERS = [
        'sku',
        'unit_code',
        'price',
    ];

    /** @var list<string> */
    public const OPENING_STOCK_HEADERS = [
        'sku',
        'unit_code',
        'warehouse_code',
        'quantity',
        'unit_cost',
        'batch_number',
        'expiry_date',
        'notes',
    ];

    /** @var list<string> */
    public const REQUIRED_OPENING_STOCK_HEADERS = [
        'sku',
        'unit_code',
        'warehouse_code',
        'quantity',
    ];

    public static function normalizeHeader(mixed $value): string
    {
        $text = trim((string) ($value ?? ''));
        $text = mb_strtolower($text);
        $text = preg_replace('/[\s\-]+/', '_', $text) ?? $text;

        return trim($text, '_');
    }

    public static function cleanString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_float($value)) {
            // Hindari scientific notation bila Excel menyimpan barcode panjang sebagai float
            if (floor($value) === $value && abs($value) >= 1e9) {
                return sprintf('%.0f', $value);
            }

            return trim((string) $value);
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return list<string>
     */
    public static function parseCsvList(mixed $value): array
    {
        $text = self::cleanString($value);
        if ($text === null) {
            return [];
        }

        $parts = preg_split('/[,;]+/', $text) ?: [];
        $result = [];
        foreach ($parts as $part) {
            $cleaned = trim($part);
            if ($cleaned !== '') {
                $result[] = $cleaned;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * Mengembalikan true, false, null (jika kosong), atau string 'invalid' jika tidak dikenali.
     */
    public static function parseBoolean(mixed $value): bool|string|null
    {
        if (is_bool($value)) {
            return $value;
        }

        $text = self::cleanString($value);
        if ($text === null) {
            return null;
        }

        $lower = mb_strtolower($text);

        if (in_array($lower, ['ya', 'y', 'yes', 'true', '1', 'aktif'], true)) {
            return true;
        }

        if (in_array($lower, ['tidak', 'tdk', 'no', 'n', 'false', '0', 'nonaktif'], true)) {
            return false;
        }

        return 'invalid';
    }

    /**
     * Mengembalikan string desimal terstandarisasi, null jika kosong, atau 'invalid' jika format salah.
     */
    public static function parseNumeric(mixed $value, int $scale = 2): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            if (! is_finite((float) $value)) {
                return 'invalid';
            }

            return number_format(round((float) $value, $scale, PHP_ROUND_HALF_UP), $scale, '.', '');
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        // Hapus prefix Rp dan spasi
        $cleaned = preg_replace('/^(rp\.?\s*)/i', '', $raw) ?? $raw;
        $cleaned = str_replace(' ', '', $cleaned);

        // Tangani format lokal Indonesia (15.000,50) vs standar internasional (15000.50)
        if (str_contains($cleaned, ',') && str_contains($cleaned, '.')) {
            $lastComma = strrpos($cleaned, ',');
            $lastDot = strrpos($cleaned, '.');
            if ($lastComma > $lastDot) {
                $cleaned = str_replace('.', '', $cleaned);
                $cleaned = str_replace(',', '.', $cleaned);
            } else {
                $cleaned = str_replace(',', '', $cleaned);
            }
        } elseif (str_contains($cleaned, ',')) {
            $parts = explode(',', $cleaned);
            if (count($parts) === 2 && strlen($parts[1]) <= 4) {
                $cleaned = $parts[0].'.'.$parts[1];
            } else {
                $cleaned = str_replace(',', '', $cleaned);
            }
        } elseif (substr_count($cleaned, '.') > 1) {
            $cleaned = str_replace('.', '', $cleaned);
        }

        if (! is_numeric($cleaned)) {
            return 'invalid';
        }

        return number_format(round((float) $cleaned, $scale, PHP_ROUND_HALF_UP), $scale, '.', '');
    }

    /**
     * Cegah Excel Formula Injection saat mengekspor data teks ke .xlsx/.csv.
     */
    public static function sanitizeExportCell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        $firstChar = $value[0];
        if (in_array($firstChar, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    public static function normalizeLookupKey(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    /**
     * Parse tanggal Excel (string YYYY-MM-DD atau serial angka Excel) menjadi string YYYY-MM-DD,
     * null jika kosong, atau 'invalid' jika format tidak valid.
     */
    public static function parseDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            if ($value <= 0) {
                return 'invalid';
            }

            try {
                return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } catch (\Throwable) {
                return 'invalid';
            }
        }

        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
            [$y, $m, $d] = array_map('intval', explode('-', $text));

            return checkdate($m, $d, $y) ? $text : 'invalid';
        }

        return 'invalid';
    }
}
