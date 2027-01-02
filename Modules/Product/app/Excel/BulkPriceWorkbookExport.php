<?php

declare(strict_types=1);

namespace Modules\Product\Excel;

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
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class BulkPriceWorkbookExport implements Export, WithMultipleSheets
{
    public const SHEET_PRICES = 'Update Harga';

    public const SHEET_REFERENCE = 'Panduan & Referensi';

    /** @var list<string> */
    public const HEADERS = [
        'sku',
        'unit_code',
        'cost',
        'default_price',
        'price_list_code',
        'branch_code',
        'min_qty',
        'pricing_mode',
        'price',
    ];

    /**
     * @param  list<list<mixed>>  $rows
     * @param  array{
     *     price_lists: list<array{code: string, name: string, markup: ?float}>,
     *     branches: list<array{code: string, name: string}>,
     *     sample_skus: list<array{sku: string, name: string, unit_code: string, cost: float, default_price: float}>
     * }  $references
     */
    public function __construct(
        private readonly array $rows,
        private readonly array $references,
    ) {}

    public function sheets(): array
    {
        $priceSheet = new class($this->rows) implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
        {
            /**
             * @param  list<list<mixed>>  $rows
             */
            public function __construct(private readonly array $rows) {}

            public function title(): string
            {
                return BulkPriceWorkbookExport::SHEET_PRICES;
            }

            public function headings(): array
            {
                return BulkPriceWorkbookExport::HEADERS;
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
                    'A' => NumberFormat::FORMAT_TEXT, // sku
                    'B' => NumberFormat::FORMAT_TEXT, // unit_code
                    'E' => NumberFormat::FORMAT_TEXT, // price_list_code
                    'F' => NumberFormat::FORMAT_TEXT, // branch_code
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

                        $maxRow = max(100, count($this->rows) + 50);
                        $validation = new DataValidation;
                        $validation->setType(DataValidation::TYPE_LIST);
                        $validation->setAllowBlank(true);
                        $validation->setShowDropDown(true);
                        $validation->setFormula1('"fixed,margin"');
                        $sheet->setDataValidation("H2:H{$maxRow}", $validation);
                    },
                ];
            }
        };

        $refSheet = new class($this->references) implements FromArray, ShouldAutoSize, WithStyles, WithTitle
        {
            /**
             * @param  array{
             *     price_lists: list<array{code: string, name: string, markup: ?float}>,
             *     branches: list<array{code: string, name: string}>,
             *     sample_skus: list<array{sku: string, name: string, unit_code: string, cost: float, default_price: float}>
             * }  $references
             */
            public function __construct(private readonly array $references) {}

            public function title(): string
            {
                return BulkPriceWorkbookExport::SHEET_REFERENCE;
            }

            public function array(): array
            {
                $out = [
                    ['PANDUAN UPDATE HARGA MASSAL RINGAN', '', '', '', ''],
                    ['Kolom', 'Wajib', 'Keterangan', '', ''],
                    ['sku', 'Ya', 'SKU varian produk yang sudah terdaftar aktif pada merchant ini.', '', ''],
                    ['unit_code', 'Ya', 'Kode satuan yang sudah aktif pada SKU tersebut (mis. PCS, DUS).', '', ''],
                    ['cost', 'Opsional', 'Harga Modal / HPP baru per satuan (>= 0). Kosongkan jika tidak ingin mengubah HPP.', '', ''],
                    ['default_price', 'Opsional', 'Harga Jual Standar baru per satuan (>= 0). Kosongkan jika tidak ingin mengubah harga standar.', '', ''],
                    ['price_list_code', 'Opsional', 'Kode Daftar Harga khusus (mis. GOFOOD, GROSIR). Kosongkan untuk aturan global/cabang.', '', ''],
                    ['branch_code', 'Opsional', 'Kode Cabang khusus. Kosongkan jika berlaku di semua cabang.', '', ''],
                    ['min_qty', 'Opsional', 'Jumlah minimum pembelian untuk harga bertingkat/grosir (> 0, default 1).', '', ''],
                    ['pricing_mode', 'Opsional', 'fixed (harga nominal tetap, default) atau margin (persentase markup <= 10000).', '', ''],
                    ['price', 'Opsional', 'Nilai harga khusus atau persen margin (>= 0). Kosongkan jika hanya memperbarui cost/default_price.', '', ''],
                    ['', '', '', '', ''],
                    ['DAFTAR PRICE LIST AKTIF', '', '', '', ''],
                    ['Kode', 'Nama Daftar Harga', 'Markup Otomatis (%)', '', ''],
                ];

                foreach ($this->references['price_lists'] as $pl) {
                    $out[] = [
                        ProductImportSchema::sanitizeExportCell($pl['code']),
                        ProductImportSchema::sanitizeExportCell($pl['name']),
                        $pl['markup'] !== null ? $pl['markup'] : '',
                        '',
                        '',
                    ];
                }

                $out[] = ['', '', '', '', ''];
                $out[] = ['DAFTAR CABANG AKTIF', '', '', '', ''];
                $out[] = ['Kode Cabang', 'Nama Cabang', '', '', ''];

                foreach ($this->references['branches'] as $br) {
                    $out[] = [
                        ProductImportSchema::sanitizeExportCell($br['code']),
                        ProductImportSchema::sanitizeExportCell($br['name']),
                        '',
                        '',
                        '',
                    ];
                }

                $out[] = ['', '', '', '', ''];
                $out[] = ['CONTOH SKU & HARGA SAAT INI (maks 200)', '', '', '', ''];
                $out[] = ['SKU', 'Nama Produk', 'Kode Satuan', 'HPP (cost)', 'Harga Jual (default_price)'];

                foreach ($this->references['sample_skus'] as $sku) {
                    $out[] = [
                        ProductImportSchema::sanitizeExportCell($sku['sku']),
                        ProductImportSchema::sanitizeExportCell($sku['name']),
                        ProductImportSchema::sanitizeExportCell($sku['unit_code']),
                        $sku['cost'],
                        $sku['default_price'],
                    ];
                }

                return $out;
            }

            public function styles(Worksheet $sheet): array
            {
                return [
                    1 => ['font' => ['bold' => true, 'size' => 12]],
                    2 => ['font' => ['bold' => true]],
                ];
            }
        };

        return [$priceSheet, $refSheet];
    }
}
