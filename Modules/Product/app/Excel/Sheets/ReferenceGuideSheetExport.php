<?php

declare(strict_types=1);

namespace Modules\Product\Excel\Sheets;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Modules\Product\Excel\ProductImportSchema;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ReferenceGuideSheetExport implements FromArray, ShouldAutoSize, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $references
     */
    public function __construct(
        private readonly array $references,
    ) {}

    public function title(): string
    {
        return ProductImportSchema::SHEET_REFERENCE;
    }

    public function headings(): array
    {
        return ['Kategori Referensi', 'Kode', 'Nama / Keterangan', 'Info Tambahan'];
    }

    public function array(): array
    {
        $rows = [
            ['PANDUAN', 'PENTING-1', 'Hapus baris contoh (CONTOH-*) sebelum mengunggah file produksi.', 'Maksimal 10.000 baris total per file.'],
            ['PANDUAN', 'PENTING-2', 'Pastikan kolom barcode & sku berformat Text agar angka panjang (EAN-13) tidak berubah menjadi notasi ilmiah.', 'Unik per merchant.'],
            ['PANDUAN', 'MULTI-VARIAN', 'Isi product_group_key yang sama untuk menggabungkan beberapa baris menjadi varian dari 1 produk.', 'Setiap varian wajib memiliki sku unik dan base_unit_code sama.'],
            ['PANDUAN', 'ALOKASI CABANG', 'Isi branch_allocation dengan ALL (semua cabang aktif), NONE (tidak dialokasikan), atau daftar kode cabang pisah koma.', 'Contoh: CBG-01, CBG-02'],
            ['PANDUAN', 'HARGA KHUSUS', 'Sheet Harga Khusus bersifat opsional. Kosongkan price_list_code/branch_code jika berlaku umum.', 'pricing_mode: fixed | margin | follow_center'],
            ['PANDUAN', 'STOK AWAL', 'Sheet Stok Awal bersifat opsional (memerlukan modul Inventori & izin Penyesuaian Stok + Laporan Stok).', 'Otomatis menerbitkan dokumen Penyesuaian Stok (Saldo Awal) per lokasi/gudang.'],
            ['', '', '', ''],
        ];

        $this->appendSection($rows, 'SATUAN (base_unit_code / unit_code)', $this->references['units'] ?? [], fn (array $item) => [
            $item['code'] ?? '',
            $item['name'] ?? '',
            ($item['is_global'] ?? false) ? 'Global' : 'Merchant',
        ]);

        $this->appendSection($rows, 'CABANG (branch_allocation / branch_code)', $this->references['branches'] ?? [], fn (array $item) => [
            $item['code'] ?? '',
            $item['name'] ?? '',
            ($item['is_main'] ?? false) ? 'Cabang Utama' : 'Cabang',
        ]);

        $this->appendSection($rows, 'LOKASI STOK / GUDANG & OUTLET (warehouse_code)', $this->references['warehouses'] ?? [], fn (array $item) => [
            $item['code'] ?? '',
            $item['name'] ?? '',
            ($item['is_system_outlet'] ?? false) ? 'Stok Outlet' : 'Gudang Fisik',
        ]);

        $this->appendSection($rows, 'GRUP ASSORTMENT (assortment_group_codes)', $this->references['assortment_groups'] ?? [], fn (array $item) => [
            $item['code'] ?? '',
            $item['name'] ?? '',
            '',
        ]);

        $this->appendSection($rows, 'DAFTAR HARGA (price_list_code)', $this->references['price_lists'] ?? [], fn (array $item) => [
            $item['code'] ?? '',
            $item['name'] ?? '',
            ($item['is_default'] ?? false) ? 'Default' : '',
        ]);

        $this->appendSection($rows, 'KATEGORI (category_codes)', $this->references['categories'] ?? [], fn (array $item) => [
            $item['code'] ?? '',
            $item['name'] ?? '',
            ($item['is_global'] ?? false) ? 'Global' : 'Merchant',
        ]);

        $this->appendSection($rows, 'MEREK (brand_name)', $this->references['brands'] ?? [], fn (array $item) => [
            '-',
            $item['name'] ?? '',
            ($item['is_global'] ?? false) ? 'Global' : 'Merchant',
        ]);

        $this->appendSection($rows, 'PAJAK (tax_code)', $this->references['taxes'] ?? [], fn (array $item) => [
            $item['code'] ?? '',
            $item['name'] ?? '',
            isset($item['rate']) ? $item['rate'].'%' : '',
        ]);

        $this->appendSection($rows, 'PEMASOK (supplier_codes)', $this->references['suppliers'] ?? [], fn (array $item) => [
            $item['code'] ?? '',
            $item['name'] ?? '',
            '',
        ]);

        $this->appendSection($rows, 'GRUP MODIFIER / TOPPING F&B (modifier_groups)', $this->references['modifier_groups'] ?? [], fn (array $item) => [
            '-',
            $item['name'] ?? '',
            $item['selection_type'] ?? '',
        ]);

        return $rows;
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '334155'],
                ],
            ],
        ];
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, array<string, mixed>>  $items
     * @param  callable(array<string, mixed>): array{0: mixed, 1: mixed, 2: mixed}  $mapper
     */
    private function appendSection(array &$rows, string $sectionLabel, array $items, callable $mapper): void
    {
        if ($items === []) {
            $rows[] = [$sectionLabel, '-', '(Belum ada data aktif)', ''];
            $rows[] = ['', '', '', ''];

            return;
        }

        foreach ($items as $item) {
            [$code, $name, $extra] = $mapper($item);
            $rows[] = [
                $sectionLabel,
                ProductImportSchema::sanitizeExportCell((string) $code),
                ProductImportSchema::sanitizeExportCell((string) $name),
                ProductImportSchema::sanitizeExportCell((string) $extra),
            ];
        }

        $rows[] = ['', '', '', ''];
    }
}
