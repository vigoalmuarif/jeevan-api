<?php

declare(strict_types=1);

namespace Modules\Inventory\Excel;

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

class StockOpnameWorksheetExport implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  list<string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     */
    public function __construct(
        private readonly array $headers,
        private readonly array $rows,
        private readonly bool $isBlindMasked,
    ) {}

    public function title(): string
    {
        return 'Lembar Kerja Opname';
    }

    public function headings(): array
    {
        return $this->headers;
    }

    public function array(): array
    {
        return array_map(
            static fn (array $row): array => array_map(
                static fn (mixed $cell): mixed => ProductImportSchema::sanitizeExportCell($cell),
                $row,
            ),
            $this->rows,
        );
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_TEXT, // SKU
            'F' => NumberFormat::FORMAT_TEXT, // No Batch
            'G' => NumberFormat::FORMAT_TEXT, // Tanggal Expired (YYYY-MM-DD)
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

                // Kolom Aksi Expired: I jika blind masked, J jika non-blind
                $actionCol = $this->isBlindMasked ? 'I' : 'J';
                $maxRow = max(100, count($this->rows) + 20);
                $validation = new DataValidation;
                $validation->setType(DataValidation::TYPE_LIST);
                $validation->setAllowBlank(true);
                $validation->setShowDropDown(true);
                $validation->setFormula1('"keep_expired,write_off_on_post"');
                $sheet->setDataValidation("{$actionCol}2:{$actionCol}{$maxRow}", $validation);
            },
        ];
    }
}
