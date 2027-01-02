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

class OpeningStockSheetExport implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<int, array<int, mixed>>|null  $customRows
     */
    public function __construct(
        private readonly string $sampleUnitCode = 'PCS',
        private readonly string $sampleWarehouseCode = '',
        private readonly ?array $customRows = null,
    ) {}

    public function title(): string
    {
        return ProductImportSchema::SHEET_OPENING_STOCK;
    }

    public function headings(): array
    {
        return ProductImportSchema::OPENING_STOCK_HEADERS;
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
                ProductImportSchema::sanitizeExportCell($this->sampleWarehouseCode),
                100,
                2500,
                '',
                '',
                'Contoh saldo awal (hapus baris ini atau kosongkan sheet jika tidak mengimpor stok awal)',
            ],
        ];
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_TEXT, // sku
            'B' => NumberFormat::FORMAT_TEXT, // unit_code
            'C' => NumberFormat::FORMAT_TEXT, // warehouse_code
            'F' => NumberFormat::FORMAT_TEXT, // batch_number
            'G' => NumberFormat::FORMAT_TEXT, // expiry_date (YYYY-MM-DD)
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => 'B45309'],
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
