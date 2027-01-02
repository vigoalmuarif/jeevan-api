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
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class AdditionalUnitsSheetExport implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<int, array<int, mixed>>|null  $customRows
     */
    public function __construct(
        private readonly string $sampleUnitCode = 'BOX',
        private readonly ?array $customRows = null,
    ) {}

    public function title(): string
    {
        return ProductImportSchema::SHEET_ADDITIONAL_UNITS;
    }

    public function headings(): array
    {
        return ProductImportSchema::ADDITIONAL_UNIT_HEADERS;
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
                24,
                '8999999000099',
                58000,
                88000,
            ],
        ];
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_TEXT, // sku
            'B' => NumberFormat::FORMAT_TEXT, // unit_code
            'D' => NumberFormat::FORMAT_TEXT, // barcode
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '0F766E'],
                ],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $event->sheet->getDelegate()->freezePane('A2');
            },
        ];
    }
}
