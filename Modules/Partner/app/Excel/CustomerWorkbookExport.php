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

class CustomerWorkbookExport implements Export, WithMultipleSheets
{
    /**
     * @param  array<int, array<int, mixed>>|null  $customerRows
     * @param  list<array{name: string}>  $customerGroups
     */
    public function __construct(
        private readonly ?array $customerRows = null,
        private readonly array $customerGroups = [],
    ) {}

    public function sheets(): array
    {
        $sampleGroup = $this->customerGroups[0]['name'] ?? '';

        $customerSheet = new class($this->customerRows, $sampleGroup) implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
        {
            /** @param array<int, array<int, mixed>>|null $customRows */
            public function __construct(
                private readonly ?array $customRows,
                private readonly string $sampleGroup,
            ) {}

            public function title(): string
            {
                return PartnerExcelHelper::SHEET_CUSTOMERS;
            }

            public function headings(): array
            {
                return PartnerExcelHelper::CUSTOMER_HEADERS;
            }

            public function array(): array
            {
                if ($this->customRows !== null) {
                    return $this->customRows;
                }

                return [[
                    'CUST-CONTOH-01',
                    'Andi Wijaya (Contoh - Hapus Baris Ini)',
                    'individual',
                    ProductImportSchema::sanitizeExportCell($this->sampleGroup),
                    '',
                    '081298765432',
                    'andi@contoh.id',
                    '',
                    'Jl. Merdeka No. 10, Bandung',
                    '40111',
                    0,
                    0,
                    'YA',
                    'Member reguler',
                ]];
            }

            public function columnFormats(): array
            {
                return [
                    'A' => NumberFormat::FORMAT_TEXT,
                    'F' => NumberFormat::FORMAT_TEXT,
                    'H' => NumberFormat::FORMAT_TEXT,
                    'J' => NumberFormat::FORMAT_TEXT,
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

                        $typeVal = new DataValidation;
                        $typeVal->setType(DataValidation::TYPE_LIST);
                        $typeVal->setAllowBlank(true);
                        $typeVal->setShowDropDown(true);
                        $typeVal->setFormula1('"individual,company"');
                        $sheet->setDataValidation('C2:C1000', $typeVal);

                        $boolVal = new DataValidation;
                        $boolVal->setType(DataValidation::TYPE_LIST);
                        $boolVal->setAllowBlank(true);
                        $boolVal->setShowDropDown(true);
                        $boolVal->setFormula1('"YA,TIDAK"');
                        $sheet->setDataValidation('M2:M1000', $boolVal);
                    },
                ];
            }
        };

        $refSheet = new class($this->customerGroups) implements FromArray, ShouldAutoSize, WithHeadings, WithStyles, WithTitle
        {
            /** @param list<array{name: string}> $customerGroups */
            public function __construct(private readonly array $customerGroups) {}

            public function title(): string
            {
                return PartnerExcelHelper::SHEET_REFERENCE;
            }

            public function headings(): array
            {
                return ['Kategori', 'Nilai Referensi', 'Keterangan'];
            }

            public function array(): array
            {
                $rows = [
                    ['PANDUAN', 'PENTING', 'Hapus baris contoh (CUST-CONTOH-01) sebelum mengunggah.'],
                    ['PANDUAN', 'TYPE', 'Nilai kolom type: individual (perorangan) atau company (perusahaan/toko).'],
                    ['PANDUAN', 'KODE PELANGGAN', 'Kolom code opsional (otomatis dibuat bila kosong). Isi code untuk memperbarui pelanggan existing pada mode Upsert.'],
                    ['', '', ''],
                ];

                if ($this->customerGroups === []) {
                    $rows[] = ['GRUP PELANGGAN', '-', '(Belum ada grup pelanggan aktif; aktifkan opsi auto-create grup jika ingin membuat otomatis)'];
                } else {
                    foreach ($this->customerGroups as $group) {
                        $rows[] = [
                            'GRUP PELANGGAN (customer_group_name)',
                            ProductImportSchema::sanitizeExportCell($group['name']),
                            'Aktif',
                        ];
                    }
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

        return [$customerSheet, $refSheet];
    }
}
