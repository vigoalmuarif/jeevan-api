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

class RecipeWorkbookExport implements Export, WithMultipleSheets
{
    public const SHEET_RECIPES = 'Resep & BOM';

    public const SHEET_REFERENCE = 'Panduan & Referensi';

    /** @var list<string> */
    public const HEADERS = [
        'menu_sku',
        'yield_qty',
        'is_active',
        'ingredient_sku',
        'ingredient_unit_code',
        'quantity',
        'waste_percent',
        'item_notes',
        'recipe_notes',
    ];

    /**
     * @param  list<list<mixed>>  $rows
     * @param  array{
     *     menus: list<array{sku: string, name: string, variant: string, type: string}>,
     *     ingredients: list<array{sku: string, name: string, type: string, unit_code: string, conversion: float}>
     * }  $references
     */
    public function __construct(
        private readonly array $rows,
        private readonly array $references,
    ) {}

    public function sheets(): array
    {
        $recipeSheet = new class($this->rows) implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
        {
            /**
             * @param  list<list<mixed>>  $rows
             */
            public function __construct(private readonly array $rows) {}

            public function title(): string
            {
                return RecipeWorkbookExport::SHEET_RECIPES;
            }

            public function headings(): array
            {
                return RecipeWorkbookExport::HEADERS;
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
                    'A' => NumberFormat::FORMAT_TEXT, // menu_sku
                    'D' => NumberFormat::FORMAT_TEXT, // ingredient_sku
                    'E' => NumberFormat::FORMAT_TEXT, // ingredient_unit_code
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
                        $validation->setFormula1('"YA,TIDAK"');
                        $sheet->setDataValidation("C2:C{$maxRow}", $validation);
                    },
                ];
            }
        };

        $refSheet = new class($this->references) implements FromArray, ShouldAutoSize, WithStyles, WithTitle
        {
            /**
             * @param  array{
             *     menus: list<array{sku: string, name: string, variant: string, type: string}>,
             *     ingredients: list<array{sku: string, name: string, type: string, unit_code: string, conversion: float}>
             * }  $references
             */
            public function __construct(private readonly array $references) {}

            public function title(): string
            {
                return RecipeWorkbookExport::SHEET_REFERENCE;
            }

            public function array(): array
            {
                $out = [
                    ['PANDUAN IMPORT RESEP & BOM (F&B)', '', '', '', ''],
                    ['Kolom', 'Wajib', 'Keterangan', '', ''],
                    ['menu_sku', 'Ya', 'SKU varian menu olahan / produk setengah jadi (satu menu boleh terdiri dari banyak baris bahan baku).', '', ''],
                    ['yield_qty', 'Tidak', 'Hasil porsi per resep (default 1, harus > 0). Menggunakan nilai baris pertama untuk menu yang sama.', '', ''],
                    ['is_active', 'Tidak', 'YA atau TIDAK (default YA).', '', ''],
                    ['ingredient_sku', 'Ya', 'SKU varian bahan baku / semi-finished (tidak boleh merujuk diri sendiri / membentuk siklus).', '', ''],
                    ['ingredient_unit_code', 'Ya', 'Kode satuan yang sudah terdaftar pada bahan baku tersebut (mis. GR, ML, PCS).', '', ''],
                    ['quantity', 'Ya', 'Takaran pemakaian bahan baku per resep (> 0).', '', ''],
                    ['waste_percent', 'Tidak', 'Persentase susut/waste bahan (0 - 99.99, default 0).', '', ''],
                    ['item_notes', 'Tidak', 'Catatan khusus untuk baris bahan (maks 255 karakter).', '', ''],
                    ['recipe_notes', 'Tidak', 'Catatan umum resep / SOP penyajian (maks 1000 karakter).', '', ''],
                    ['', '', '', '', ''],
                    ['REFERENSI MENU / PRODUK OLAHAN AKTIF (maks 200)', '', '', '', ''],
                    ['SKU Menu', 'Nama Produk', 'Varian', 'Tipe', ''],
                ];

                foreach ($this->references['menus'] as $menu) {
                    $out[] = [
                        ProductImportSchema::sanitizeExportCell($menu['sku']),
                        ProductImportSchema::sanitizeExportCell($menu['name']),
                        ProductImportSchema::sanitizeExportCell($menu['variant']),
                        $menu['type'],
                        '',
                    ];
                }

                $out[] = ['', '', '', '', ''];
                $out[] = ['REFERENSI BAHAN BAKU & SATUAN AKTIF (maks 300)', '', '', '', ''];
                $out[] = ['SKU Bahan', 'Nama Bahan', 'Tipe', 'Kode Satuan', 'Konversi ke Dasar'];

                foreach ($this->references['ingredients'] as $ing) {
                    $out[] = [
                        ProductImportSchema::sanitizeExportCell($ing['sku']),
                        ProductImportSchema::sanitizeExportCell($ing['name']),
                        $ing['type'],
                        ProductImportSchema::sanitizeExportCell($ing['unit_code']),
                        $ing['conversion'],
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

        return [$recipeSheet, $refSheet];
    }
}
