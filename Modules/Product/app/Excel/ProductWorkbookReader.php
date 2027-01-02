<?php

declare(strict_types=1);

namespace Modules\Product\Excel;

use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\SkipsUnknownSheets;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

class ProductWorkbookReader
{
    /**
     * Membaca workbook Excel (.xlsx/.xls) dari path absolut dan mengembalikan baris terstruktur
     * per sheet lengkap dengan nomor baris asli (1-indexed) serta daftar header yang ditemukan.
     *
     * @return array{
     *     products: array{headers: list<string>, rows: list<array{row_number: int, data: array<string, mixed>}>, sheet_name: string},
     *     additional_units: array{headers: list<string>, rows: list<array{row_number: int, data: array<string, mixed>}>, present: bool},
     *     special_prices: array{headers: list<string>, rows: list<array{row_number: int, data: array<string, mixed>}>, present: bool},
     *     opening_stocks: array{headers: list<string>, rows: list<array{row_number: int, data: array<string, mixed>}>, present: bool},
     *     total_data_rows: int
     * }
     */
    public function read(string $absoluteFilePath): array
    {
        if (! is_file($absoluteFilePath)) {
            throw new RuntimeException('File import Excel tidak ditemukan di penyimpanan.');
        }

        $reader = IOFactory::createReaderForFile($absoluteFilePath);
        $reader->setReadDataOnly(true);
        $sheetNames = method_exists($reader, 'listWorksheetNames')
            ? $reader->listWorksheetNames($absoluteFilePath)
            : [];

        if ($sheetNames === []) {
            throw new RuntimeException('File Excel tidak memiliki lembar kerja (sheet) yang dapat dibaca.');
        }

        $productsSheetName = $this->resolveSheetName($sheetNames, [
            ProductImportSchema::SHEET_PRODUCTS,
            'produk',
            'products',
        ]) ?? $sheetNames[0];

        $additionalUnitsSheetName = $this->resolveSheetName($sheetNames, [
            ProductImportSchema::SHEET_ADDITIONAL_UNITS,
            'satuan tambahan',
            'additional_units',
            'additional units',
        ]);

        $specialPricesSheetName = $this->resolveSheetName($sheetNames, [
            ProductImportSchema::SHEET_SPECIAL_PRICES,
            'harga khusus',
            'special_prices',
            'special prices',
        ]);

        $openingStockSheetName = $this->resolveSheetName($sheetNames, [
            ProductImportSchema::SHEET_OPENING_STOCK,
            'stok awal',
            'opening_stock',
            'opening_stocks',
            'opening stock',
        ]);

        $productsCollector = new RawSheetRowsCollector;
        $additionalUnitsCollector = new RawSheetRowsCollector;
        $specialPricesCollector = new RawSheetRowsCollector;
        $openingStockCollector = new RawSheetRowsCollector;

        $sheetImports = [
            $productsSheetName => $productsCollector,
        ];

        if ($additionalUnitsSheetName !== null) {
            $sheetImports[$additionalUnitsSheetName] = $additionalUnitsCollector;
        }

        if ($specialPricesSheetName !== null) {
            $sheetImports[$specialPricesSheetName] = $specialPricesCollector;
        }

        if ($openingStockSheetName !== null) {
            $sheetImports[$openingStockSheetName] = $openingStockCollector;
        }

        Excel::import(new class($sheetImports) implements Import, SkipsUnknownSheets, WithMultipleSheets
        {
            /** @param array<string, ToArray> $map */
            public function __construct(private readonly array $map) {}

            public function sheets(): array
            {
                return $this->map;
            }

            public function onUnknownSheet(string|int $sheetName): void
            {
                // Abaikan sheet referensi atau sheet tambahan lainnya.
            }
        }, $absoluteFilePath);

        $productsParsed = $this->parseSheetRows($productsCollector->rows);
        $additionalUnitsParsed = $additionalUnitsSheetName !== null
            ? $this->parseSheetRows($additionalUnitsCollector->rows)
            : ['headers' => [], 'rows' => []];
        $specialPricesParsed = $specialPricesSheetName !== null
            ? $this->parseSheetRows($specialPricesCollector->rows)
            : ['headers' => [], 'rows' => []];
        $openingStockParsed = $openingStockSheetName !== null
            ? $this->parseSheetRows($openingStockCollector->rows)
            : ['headers' => [], 'rows' => []];

        $totalRows = count($productsParsed['rows'])
            + count($additionalUnitsParsed['rows'])
            + count($specialPricesParsed['rows'])
            + count($openingStockParsed['rows']);

        return [
            'products' => [
                'headers' => $productsParsed['headers'],
                'rows' => $productsParsed['rows'],
                'sheet_name' => $productsSheetName,
            ],
            'additional_units' => [
                'headers' => $additionalUnitsParsed['headers'],
                'rows' => $additionalUnitsParsed['rows'],
                'present' => $additionalUnitsSheetName !== null,
            ],
            'special_prices' => [
                'headers' => $specialPricesParsed['headers'],
                'rows' => $specialPricesParsed['rows'],
                'present' => $specialPricesSheetName !== null,
            ],
            'opening_stocks' => [
                'headers' => $openingStockParsed['headers'],
                'rows' => $openingStockParsed['rows'],
                'present' => $openingStockSheetName !== null,
            ],
            'total_data_rows' => $totalRows,
        ];
    }

    /**
     * @param  array<int, string>  $availableNames
     * @param  list<string>  $candidates
     */
    private function resolveSheetName(array $availableNames, array $candidates): ?string
    {
        $normalizedMap = [];
        foreach ($availableNames as $name) {
            $normalizedMap[mb_strtolower(trim($name))] = $name;
        }

        foreach ($candidates as $candidate) {
            $key = mb_strtolower(trim($candidate));
            if (isset($normalizedMap[$key])) {
                return $normalizedMap[$key];
            }
        }

        return null;
    }

    /**
     * @param  array<int, array<int|string, mixed>>  $rawRows
     * @return array{headers: list<string>, rows: list<array{row_number: int, data: array<string, mixed>}>}
     */
    private function parseSheetRows(array $rawRows): array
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
            $hasNonEmptyValue = false;

            foreach ($columnMap as $colIndex => $headerName) {
                $value = $rawRow[$colIndex] ?? null;
                $assoc[$headerName] = $value;
                if (ProductImportSchema::cleanString($value) !== null) {
                    $hasNonEmptyValue = true;
                }
            }

            if (! $hasNonEmptyValue) {
                continue;
            }

            $rows[] = [
                'row_number' => $i + 1, // Baris Excel 1-indexed (baris 1 = header)
                'data' => $assoc,
            ];
        }

        return [
            'headers' => $headers,
            'rows' => $rows,
        ];
    }
}
