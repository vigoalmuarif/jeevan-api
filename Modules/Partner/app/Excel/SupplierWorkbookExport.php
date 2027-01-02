<?php

declare(strict_types=1);

namespace Modules\Partner\Excel;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use Modules\Product\Excel\ProductImportSchema;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class SupplierWorkbookExport implements Export, WithMultipleSheets
{
    /**
     * @param  array<int, array<int, mixed>>|null  $supplierRows
     * @param  array<int, array<int, mixed>>|null  $catalogRows
     * @param  array{suppliers: list<array{code: string, name: string}>, product_skus: list<array{sku: string, name: string}>}  $references
     */
    public function __construct(
        private readonly ?array $supplierRows = null,
        private readonly ?array $catalogRows = null,
        private readonly array $references = ['suppliers' => [], 'product_skus' => []],
    ) {}

    public function sheets(): array
    {
        $sampleSku = $this->references['product_skus'][0]['sku'] ?? 'SKU-PRODUK-01';

        $supplierSheet = new class($this->supplierRows) implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
        {
            /** @param array<int, array<int, mixed>>|null $customRows */
            public function __construct(private readonly ?array $customRows) {}

            public function title(): string
            {
                return PartnerExcelHelper::SHEET_SUPPLIERS;
            }

            public function headings(): array
            {
                return PartnerExcelHelper::SUPPLIER_HEADERS;
            }

            public function array(): array
            {
                if ($this->customRows !== null) {
                    return $this->customRows;
                }

                return [[
                    'SUP-CONTOH-01',
                    'PT Distributor Nusantara (Contoh - Hapus Baris Ini)',
                    'Budi Santoso',
                    '081234567890',
                    'sales@distributor.co.id',
                    '01.234.567.8-901.000',
                    'Jl. Industri Raya No. 12, Jakarta',
                    '14240',
                    14,
                    'BCA',
                    'PT Distributor Nusantara',
                    '1234567890',
                    'YA',
                    'Termin 14 hari',
                ]];
            }

            public function columnFormats(): array
            {
                return [
                    'A' => NumberFormat::FORMAT_TEXT,
                    'D' => NumberFormat::FORMAT_TEXT,
                    'F' => NumberFormat::FORMAT_TEXT,
                    'H' => NumberFormat::FORMAT_TEXT,
                    'L' => NumberFormat::FORMAT_TEXT,
                ];
            }

            public function styles(Worksheet $sheet): array
            {
                return [
                    1 => [
                        'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
                    ],
                ];
            }

            public function registerEvents(): array
            {
                return [
                    AfterSheet::class => function (AfterSheet $event): void {
                        $sheet = $event->sheet->getDelegate();
                        $sheet->freezePane('A2');
                        $val = new DataValidation;
                        $val->setType(DataValidation::TYPE_LIST);
                        $val->setAllowBlank(true);
                        $val->setShowDropDown(true);
                        $val->setFormula1('"YA,TIDAK"');
                        $sheet->setDataValidation('M2:M1000', $val);
                    },
                ];
            }
        };

        $catalogSheet = new class($this->catalogRows, $sampleSku) implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
        {
            /** @param array<int, array<int, mixed>>|null $customRows */
            public function __construct(
                private readonly ?array $customRows,
                private readonly string $sampleSku,
            ) {}

            public function title(): string
            {
                return PartnerExcelHelper::SHEET_SUPPLIER_CATALOG;
            }

            public function headings(): array
            {
                return PartnerExcelHelper::SUPPLIER_CATALOG_HEADERS;
            }

            public function array(): array
            {
                if ($this->customRows !== null) {
                    return $this->customRows;
                }

                return [[
                    'SUP-CONTOH-01',
                    ProductImportSchema::sanitizeExportCell($this->sampleSku),
                    'DIST-SKU-001',
                    2500,
                    12,
                    2,
                    'YA',
                ]];
            }

            public function columnFormats(): array
            {
                return [
                    'A' => NumberFormat::FORMAT_TEXT,
                    'B' => NumberFormat::FORMAT_TEXT,
                    'C' => NumberFormat::FORMAT_TEXT,
                ];
            }

            public function styles(Worksheet $sheet): array
            {
                return [
                    1 => [
                        'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F766E']],
                    ],
                ];
            }

            public function registerEvents(): array
            {
                return [
                    AfterSheet::class => function (AfterSheet $event): void {
                        $sheet = $event->sheet->getDelegate();
                        $sheet->freezePane('A2');
                        $val = new DataValidation;
                        $val->setType(DataValidation::TYPE_LIST);
                        $val->setAllowBlank(true);
                        $val->setShowDropDown(true);
                        $val->setFormula1('"YA,TIDAK"');
                        $sheet->setDataValidation('G2:G1000', $val);
                    },
                ];
            }
        };

        $refSheet = new class($this->references) implements FromArray, ShouldAutoSize, WithHeadings, WithStyles, WithTitle
        {
            /** @param array{suppliers: list<array{code: string, name: string}>, product_skus: list<array{sku: string, name: string}>} $references */
            public function __construct(private readonly array $references) {}

            public function title(): string
            {
                return PartnerExcelHelper::SHEET_REFERENCE;
            }

            public function headings(): array
            {
                return ['Kategori', 'Kode / SKU', 'Nama / Keterangan'];
            }

            public function array(): array
            {
                $rows = [
                    ['PANDUAN', 'PENTING', 'Hapus baris contoh (SUP-CONTOH-01) sebelum mengunggah.'],
                    ['PANDUAN', 'KODE PEMASOK', 'Kolom code opsional pada mode Tambah Baru (akan dibuat otomatis), namun wajib diisi jika ingin mengaitkan Katalog Pemasok atau mode Upsert.'],
                    ['PANDUAN', 'KATALOG PEMASOK', 'Sheet Katalog Pemasok bersifat opsional untuk mengisi harga kontrak, MOQ, lead time, dan SKU distributor.'],
                    ['', '', ''],
                ];

                foreach ($this->references['suppliers'] as $sup) {
                    $rows[] = [
                        'PEMASOK AKTIF',
                        ProductImportSchema::sanitizeExportCell($sup['code']),
                        ProductImportSchema::sanitizeExportCell($sup['name']),
                    ];
                }

                $rows[] = ['', '', ''];
                foreach ($this->references['product_skus'] as $sku) {
                    $rows[] = [
                        'SKU PRODUK AKTIF (product_sku)',
                        ProductImportSchema::sanitizeExportCell($sku['sku']),
                        ProductImportSchema::sanitizeExportCell($sku['name']),
                    ];
                }

                return $rows;
            }

            public function styles(Worksheet $sheet): array
            {
                return [
                    1 => [
                        'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '334155']],
                    ],
                ];
            }
        };

        return [$supplierSheet, $catalogSheet, $refSheet];
    }
}
