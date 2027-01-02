<?php

declare(strict_types=1);

namespace Modules\Product\Excel\Sheets;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use Modules\Product\Excel\ProductImportSchema;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ProductsSheetExport implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<int, array<int, mixed>>|null  $customRows
     */
    public function __construct(
        private readonly string $sampleUnitCode = 'PCS',
        private readonly string $sampleCategoryCode = '',
        private readonly string $sampleBrandName = '',
        private readonly ?array $customRows = null,
    ) {}

    public function title(): string
    {
        return ProductImportSchema::SHEET_PRODUCTS;
    }

    public function headings(): array
    {
        return ProductImportSchema::PRODUCT_HEADERS;
    }

    public function array(): array
    {
        if ($this->customRows !== null) {
            return $this->customRows;
        }

        return [
            [
                '',
                'Air Mineral 600ml (Contoh - Hapus Baris Ini)',
                'product',
                'CONTOH-AM-600',
                '',
                'YA',
                ProductImportSchema::sanitizeExportCell($this->sampleCategoryCode),
                ProductImportSchema::sanitizeExportCell($this->sampleBrandName),
                ProductImportSchema::sanitizeExportCell($this->sampleUnitCode),
                '8999999000001',
                2500,
                4000,
                'TIDAK',
                '',
                '',
                'YA',
                'YA',
                'YA',
                10,
                0.6,
                '',
                'ALL',
                '',
                'YA',
                'Contoh produk sederhana (1 baris = 1 produk).',
                '',
                'TIDAK',
            ],
            [
                'GRP-KOPI-BOTOL',
                'Kopi Susu Botol (Contoh Multi-Varian)',
                'product',
                'CONTOH-KOPI-ORI',
                'Original',
                'YA',
                ProductImportSchema::sanitizeExportCell($this->sampleCategoryCode),
                ProductImportSchema::sanitizeExportCell($this->sampleBrandName),
                ProductImportSchema::sanitizeExportCell($this->sampleUnitCode),
                '8999999000002',
                8000,
                15000,
                'TIDAK',
                '',
                '',
                'YA',
                'YA',
                'YA',
                5,
                0.35,
                '',
                'ALL',
                '',
                'YA',
                'Baris 1 dari produk multi-varian dengan product_group_key sama.',
                '',
                'YA',
            ],
            [
                'GRP-KOPI-BOTOL',
                'Kopi Susu Botol (Contoh Multi-Varian)',
                'product',
                'CONTOH-KOPI-AREN',
                'Gula Aren',
                'TIDAK',
                ProductImportSchema::sanitizeExportCell($this->sampleCategoryCode),
                ProductImportSchema::sanitizeExportCell($this->sampleBrandName),
                ProductImportSchema::sanitizeExportCell($this->sampleUnitCode),
                '8999999000003',
                8500,
                16000,
                'TIDAK',
                '',
                '',
                'YA',
                'YA',
                'YA',
                5,
                0.35,
                '',
                'ALL',
                '',
                'YA',
                'Baris 2 dari produk multi-varian dengan product_group_key sama.',
                '',
                'YA',
            ],
        ];
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_TEXT, // product_group_key
            'D' => NumberFormat::FORMAT_TEXT, // sku
            'I' => NumberFormat::FORMAT_TEXT, // base_unit_code
            'J' => NumberFormat::FORMAT_TEXT, // barcode
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '1E293B'],
                ],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $sheet->freezePane('A2');

                $this->applyDropdown($sheet, 'C2:C1000', '"product,raw_material,semi_finished,service"');
                foreach (['F', 'M', 'P', 'Q', 'R', 'X', 'AA'] as $boolCol) {
                    $this->applyDropdown($sheet, "{$boolCol}2:{$boolCol}1000", '"YA,TIDAK"');
                }
            },
        ];
    }

    private function applyDropdown(Worksheet $sheet, string $range, string $formula): void
    {
        $validation = new DataValidation;
        $validation->setType(DataValidation::TYPE_LIST);
        $validation->setErrorStyle(DataValidation::STYLE_INFORMATION);
        $validation->setAllowBlank(true);
        $validation->setShowDropDown(true);
        $validation->setFormula1($formula);
        $sheet->setDataValidation($range, $validation);
    }
}
