<?php

declare(strict_types=1);

namespace Modules\Product\Excel;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ProductImportErrorReportExport implements FromArray, ShouldAutoSize, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<int, array{sheet_name: string, row_number: int, column_name: ?string, identifier: ?string, message: string}>  $errors
     */
    public function __construct(
        private readonly array $errors,
    ) {}

    public function title(): string
    {
        return 'Laporan Error Import';
    }

    public function headings(): array
    {
        return ['Sheet', 'Baris Excel', 'Kolom', 'SKU / Produk', 'Pesan Error'];
    }

    public function array(): array
    {
        return array_map(
            static fn (array $error): array => [
                ProductImportSchema::sanitizeExportCell($error['sheet_name']),
                $error['row_number'] > 0 ? $error['row_number'] : '-',
                ProductImportSchema::sanitizeExportCell($error['column_name'] ?? '-'),
                ProductImportSchema::sanitizeExportCell($error['identifier'] ?? '-'),
                ProductImportSchema::sanitizeExportCell($error['message']),
            ],
            $this->errors,
        );
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => 'B91C1C'],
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
