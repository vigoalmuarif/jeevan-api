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

class SpecialPricesSheetExport implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<int, array<int, mixed>>|null  $customRows
     */
    public function __construct(
        private readonly string $sampleUnitCode = 'PCS',
        private readonly string $samplePriceListCode = '',
        private readonly string $sampleBranchCode = '',
        private readonly ?array $customRows = null,
    ) {}

    public function title(): string
    {
        return ProductImportSchema::SHEET_SPECIAL_PRICES;
    }

    public function headings(): array
    {
        return ProductImportSchema::SPECIAL_PRICE_HEADERS;
    }

    public function array(): array
    {
        if ($this->customRows !== null) {
            return $this->customRows;
        }

        return [
            [
                'CONTOH-AM-600',
                ProductImportSchema::sanitizeExportCell($this->sampleUnitCode),
                ProductImportSchema::sanitizeExportCell($this->samplePriceListCode),
                ProductImportSchema::sanitizeExportCell($this->sampleBranchCode),
                12,
                'fixed',
                3500,
                'Harga grosir minimal beli 12 pcs (Contoh - Hapus Baris Ini)',
            ],
        ];
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_TEXT, // sku
            'B' => NumberFormat::FORMAT_TEXT, // unit_code
            'C' => NumberFormat::FORMAT_TEXT, // price_list_code
            'D' => NumberFormat::FORMAT_TEXT, // branch_code
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '4338CA'],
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

                $validation = new DataValidation;
                $validation->setType(DataValidation::TYPE_LIST);
                $validation->setErrorStyle(DataValidation::STYLE_INFORMATION);
                $validation->setAllowBlank(true);
                $validation->setShowDropDown(true);
                $validation->setFormula1('"fixed,margin,follow_center"');
                $sheet->setDataValidation('F2:F1000', $validation);
            },
        ];
    }
}
