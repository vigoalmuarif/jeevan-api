<?php

declare(strict_types=1);

namespace Modules\Inventory\Excel;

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
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class StockAdjustmentTemplateExport implements Export, WithMultipleSheets
{
    public const SHEET_ITEMS = 'Penyesuaian Stok';

    public const SHEET_REFERENCE = 'Panduan & Referensi';

    /** @var list<string> */
    public const HEADERS = [
        'warehouse_code',
        'sku',
        'unit_code',
        'quantity',
        'unit_cost',
        'batch_number',
        'expiry_date',
        'notes',
    ];

    /**
     * @param  array{
     *     warehouses: list<array{code: string, name: string, is_system_outlet: bool}>,
     *     units: list<array{code: string, name: string}>,
     *     sample_skus: list<array{sku: string, name: string, unit_code: string}>
     * }  $references
     */
    public function __construct(
        private readonly array $references,
    ) {}

    public function sheets(): array
    {
        $sampleWh = $this->references['warehouses'][0]['code'] ?? 'OUT-MAIN';
        $sampleSku = $this->references['sample_skus'][0]['sku'] ?? 'SKU-CONTOH-01';
        $sampleUnit = $this->references['sample_skus'][0]['unit_code'] ?? ($this->references['units'][0]['code'] ?? 'PCS');

        $itemsSheet = new class($sampleWh, $sampleSku, $sampleUnit) implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
        {
            public function __construct(
                private readonly string $sampleWh,
                private readonly string $sampleSku,
                private readonly string $sampleUnit,
            ) {}

            public function title(): string
            {
                return StockAdjustmentTemplateExport::SHEET_ITEMS;
            }

            public function headings(): array
            {
                return StockAdjustmentTemplateExport::HEADERS;
            }

            public function array(): array
            {
                return [[
                    ProductImportSchema::sanitizeExportCell($this->sampleWh),
                    ProductImportSchema::sanitizeExportCell($this->sampleSku),
                    ProductImportSchema::sanitizeExportCell($this->sampleUnit),
                    50,
                    10000,
                    '',
                    '',
                    'Contoh saldo awal / koreksi (hapus baris ini sebelum upload)',
                ]];
            }

            public function columnFormats(): array
            {
                return [
                    'A' => NumberFormat::FORMAT_TEXT,
                    'B' => NumberFormat::FORMAT_TEXT,
                    'C' => NumberFormat::FORMAT_TEXT,
                    'F' => NumberFormat::FORMAT_TEXT,
                    'G' => NumberFormat::FORMAT_TEXT,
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
                        $event->sheet->getDelegate()->freezePane('A2');
                    },
                ];
            }
        };

        $refSheet = new class($this->references) implements FromArray, ShouldAutoSize, WithHeadings, WithStyles, WithTitle
        {
            /** @param array<string, mixed> $references */
            public function __construct(private readonly array $references) {}

            public function title(): string
            {
                return StockAdjustmentTemplateExport::SHEET_REFERENCE;
            }

            public function headings(): array
            {
                return ['Kategori', 'Kode', 'Nama / Keterangan', 'Info'];
            }

            public function array(): array
            {
                $rows = [
                    ['PANDUAN', 'SALDO AWAL', 'Untuk alasan opening_stock (Saldo Awal), quantity wajib > 0 dan unit_cost opsional (fallback ke HPP master produk).', 'Memerlukan izin inventory.adjustment.create & inventory.report'],
                    ['PANDUAN', 'KOREKSI STOK', 'Untuk alasan correction (Koreksi Stok), quantity boleh positif (+) atau negatif (-), tidak boleh 0.', '1 dokumen diterbitkan per lokasi stok/gudang.'],
                    ['PANDUAN', 'EXPIRY DATE', 'Isi format YYYY-MM-DD (mis. 2027-12-31) bila produk melacak batch/kedaluwarsa.', 'Opsional'],
                    ['', '', '', ''],
                ];

                foreach ($this->references['warehouses'] as $wh) {
                    $rows[] = [
                        'LOKASI STOK (warehouse_code)',
                        ProductImportSchema::sanitizeExportCell((string) $wh['code']),
                        ProductImportSchema::sanitizeExportCell((string) $wh['name']),
                        $wh['is_system_outlet'] ? 'Stok Outlet' : 'Gudang Fisik',
                    ];
                }

                $rows[] = ['', '', '', ''];
                foreach ($this->references['sample_skus'] as $sku) {
                    $rows[] = [
                        'CONTOH SKU AKTIF',
                        ProductImportSchema::sanitizeExportCell((string) $sku['sku']),
                        ProductImportSchema::sanitizeExportCell((string) $sku['name']),
                        'Satuan Dasar: '.ProductImportSchema::sanitizeExportCell((string) $sku['unit_code']),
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

        return [$itemsSheet, $refSheet];
    }
}
