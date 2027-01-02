<?php

declare(strict_types=1);

namespace Modules\Partner\Excel;

use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\SkipsUnknownSheets;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Product\Excel\ProductImportSchema;
use Modules\Product\Excel\RawSheetRowsCollector;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

final class PartnerExcelHelper
{
    public const MAX_ROWS = 10000;

    public const SHEET_SUPPLIERS = 'Pemasok';

    public const SHEET_SUPPLIER_CATALOG = 'Katalog Pemasok';

    public const SHEET_CUSTOMERS = 'Pelanggan';

    public const SHEET_REFERENCE = 'Panduan & Referensi';

    /** @var list<string> */
    public const SUPPLIER_HEADERS = [
        'code',
        'name',
        'contact_person',
        'phone',
        'email',
        'tax_id',
        'address',
        'postal_code',
        'payment_term_days',
        'bank_name',
        'bank_account_name',
        'bank_account_number',
        'is_active',
        'notes',
    ];

    /** @var list<string> */
    public const SUPPLIER_CATALOG_HEADERS = [
        'supplier_code',
        'product_sku',
        'supplier_sku',
        'contract_price',
        'min_order_qty',
        'lead_time_days',
        'is_preferred',
    ];

    /** @var list<string> */
    public const CUSTOMER_HEADERS = [
        'code',
        'name',
        'type',
        'customer_group_name',
        'contact_person',
        'phone',
        'email',
        'tax_id',
        'address',
        'postal_code',
        'credit_limit',
        'payment_term_days',
        'is_active',
        'notes',
    ];

    /**
     * Membaca sheet-sheet kandidat dari file Excel (.xlsx/.xls) menjadi array terstruktur.
     *
     * @param  array<string, list<string>>  $sheetCandidatesMap  key => list nama sheet kandidat (urutan prioritas)
     * @param  string|null  $fallbackFirstSheetKey  key yang menerima sheet pertama bila tidak ditemukan kecocokan nama
     * @return array<string, array{sheet_name: string, present: bool, headers: list<string>, rows: list<array{row_number: int, data: array<string, mixed>}>}>
     */
    public static function readSheets(
        string $absoluteFilePath,
        array $sheetCandidatesMap,
        ?string $fallbackFirstSheetKey = null,
    ): array {
        if (! is_file($absoluteFilePath)) {
            throw new RuntimeException('File Excel tidak ditemukan.');
        }

        $reader = IOFactory::createReaderForFile($absoluteFilePath);
        $reader->setReadDataOnly(true);
        $availableNames = method_exists($reader, 'listWorksheetNames')
            ? $reader->listWorksheetNames($absoluteFilePath)
            : [];

        if ($availableNames === []) {
            throw new RuntimeException('File Excel tidak memiliki lembar kerja (sheet) yang valid.');
        }

        $normalizedAvailable = [];
        foreach ($availableNames as $name) {
            $normalizedAvailable[mb_strtolower(trim($name))] = $name;
        }

        $resolvedNames = [];
        $collectors = [];
        $sheetImports = [];

        foreach ($sheetCandidatesMap as $key => $candidates) {
            $matched = null;
            foreach ($candidates as $candidate) {
                $norm = mb_strtolower(trim($candidate));
                if (isset($normalizedAvailable[$norm])) {
                    $matched = $normalizedAvailable[$norm];
                    break;
                }
            }

            if ($matched === null && $key === $fallbackFirstSheetKey) {
                $matched = $availableNames[0];
            }

            $resolvedNames[$key] = $matched;
            if ($matched !== null) {
                $collector = new RawSheetRowsCollector;
                $collectors[$key] = $collector;
                $sheetImports[$matched] = $collector;
            }
        }

        if ($sheetImports !== []) {
            Excel::import(new class($sheetImports) implements Import, SkipsUnknownSheets, WithMultipleSheets
            {
                /** @param array<string, ToArray> $map */
                public function __construct(private readonly array $map) {}

                public function sheets(): array
                {
                    return $this->map;
                }

                public function onUnknownSheet(string|int $sheetName): void {}
            }, $absoluteFilePath);
        }

        $result = [];
        foreach ($sheetCandidatesMap as $key => $_) {
            $matched = $resolvedNames[$key];
            if ($matched === null || ! isset($collectors[$key])) {
                $result[$key] = [
                    'sheet_name' => $sheetCandidatesMap[$key][0] ?? $key,
                    'present' => false,
                    'headers' => [],
                    'rows' => [],
                ];

                continue;
            }

            $parsed = self::parseRawRows($collectors[$key]->rows);
            $result[$key] = [
                'sheet_name' => $matched,
                'present' => true,
                'headers' => $parsed['headers'],
                'rows' => $parsed['rows'],
            ];
        }

        return $result;
    }

    /**
     * @param  array<int, array<int|string, mixed>>  $rawRows
     * @return array{headers: list<string>, rows: list<array{row_number: int, data: array<string, mixed>}>}
     */
    private static function parseRawRows(array $rawRows): array
    {
        if ($rawRows === []) {
            return ['headers' => [], 'rows' => []];
        }

        $headerRow = array_values($rawRows[0] ?? []);
        $headers = [];
        $columnMap = [];
        foreach ($headerRow as $index => $cell) {
            $normalized = ProductImportSchema::normalizeHeader($cell);
            if ($normalized !== '') {
                $headers[] = $normalized;
                $columnMap[$index] = $normalized;
            }
        }

        $rows = [];
        $count = count($rawRows);
        for ($i = 1; $i < $count; $i++) {
            $rawRow = array_values($rawRows[$i] ?? []);
            $assoc = [];
            $hasValue = false;

            foreach ($columnMap as $colIndex => $headerName) {
                $val = $rawRow[$colIndex] ?? null;
                $assoc[$headerName] = $val;
                if (ProductImportSchema::cleanString($val) !== null) {
                    $hasValue = true;
                }
            }

            if (! $hasValue) {
                continue;
            }

            $rows[] = [
                'row_number' => $i + 1,
                'data' => $assoc,
            ];
        }

        return ['headers' => $headers, 'rows' => $rows];
    }
}
