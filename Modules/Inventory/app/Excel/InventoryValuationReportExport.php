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
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class InventoryValuationReportExport implements Export, WithMultipleSheets
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    /**
     * @return array<int, object>
     */
    public function sheets(): array
    {
        return [
            new InventoryValuationSummarySheet($this->report),
            new InventoryDeadStockSheet($this->report),
            new InventoryValuationItemsSheet($this->report),
        ];
    }

    public static function sanitizeCell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        $trimmed = ltrim($value);
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}

class InventoryValuationSummarySheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Valuasi per Lokasi';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        $headers = ['Lokasi Gudang / Outlet', 'Tipe', 'Jumlah SKU', 'Total Qty'];
        if (! empty($this->report['can_view_value'])) {
            $headers[] = 'Nilai Aset Stok (IDR)';
            $headers[] = 'Porsi (%)';
        }

        return $headers;
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $canVal = ! empty($this->report['can_view_value']);
        $rows = [];
        foreach ($this->report['by_warehouse'] ?? [] as $row) {
            $line = [
                InventoryValuationReportExport::sanitizeCell((string) $row['warehouse_name']),
                ! empty($row['is_system_outlet']) ? 'Outlet' : 'Gudang Fisik',
                (int) $row['sku_count'],
                (float) $row['total_quantity'],
            ];
            if ($canVal) {
                $line[] = (float) ($row['total_valuation'] ?? 0);
                $line[] = (float) $row['share_pct'];
            }
            $rows[] = $line;
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $formats = ['C' => '#,##0', 'D' => '#,##0.##'];
        if (! empty($this->report['can_view_value'])) {
            $formats['E'] = '#,##0';
            $formats['F'] = '0.0"%"';
        }

        return $formats;
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F172A']],
            ],
        ];
    }

    /**
     * @return array<class-string, callable>
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => static function (AfterSheet $event): void {
                $event->sheet->getDelegate()->freezePane('A2');
            },
        ];
    }
}

class InventoryDeadStockSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Stok Mati (Dead Stock)';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        $headers = ['Produk', 'SKU', 'Kategori', 'Lokasi', 'Qty Tersedia', 'Mutasi Terakhir'];
        if (! empty($this->report['can_view_value'])) {
            $headers[] = 'Avg Cost (IDR)';
            $headers[] = 'Nilai Mengendap (IDR)';
        }

        return $headers;
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $canVal = ! empty($this->report['can_view_value']);
        $rows = [];
        foreach ($this->report['dead_stocks'] ?? [] as $row) {
            $line = [
                InventoryValuationReportExport::sanitizeCell((string) $row['product_name']),
                InventoryValuationReportExport::sanitizeCell((string) ($row['sku'] ?? '')),
                InventoryValuationReportExport::sanitizeCell((string) ($row['category_name'] ?? '')),
                InventoryValuationReportExport::sanitizeCell((string) $row['warehouse_name']),
                (float) $row['quantity'],
                InventoryValuationReportExport::sanitizeCell((string) ($row['last_mutated_at'] ?? '—')),
            ];
            if ($canVal) {
                $line[] = (float) ($row['avg_cost'] ?? 0);
                $line[] = (float) ($row['stock_value'] ?? 0);
            }
            $rows[] = $line;
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $formats = ['B' => NumberFormat::FORMAT_TEXT, 'E' => '#,##0.##'];
        if (! empty($this->report['can_view_value'])) {
            $formats['G'] = '#,##0';
            $formats['H'] = '#,##0';
        }

        return $formats;
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F172A']],
            ],
        ];
    }

    /**
     * @return array<class-string, callable>
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => static function (AfterSheet $event): void {
                $event->sheet->getDelegate()->freezePane('A2');
            },
        ];
    }
}

class InventoryValuationItemsSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Rincian Item';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        $headers = ['Produk', 'SKU', 'Kategori', 'Lokasi', 'Qty', 'Status'];
        if (! empty($this->report['can_view_value'])) {
            $headers[] = 'Avg Cost (IDR)';
            $headers[] = 'Nilai Aset (IDR)';
        }

        return $headers;
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $canVal = ! empty($this->report['can_view_value']);
        $rows = [];
        foreach ($this->report['items'] ?? [] as $row) {
            $line = [
                InventoryValuationReportExport::sanitizeCell((string) $row['product_name']),
                InventoryValuationReportExport::sanitizeCell((string) ($row['sku'] ?? '')),
                InventoryValuationReportExport::sanitizeCell((string) ($row['category_name'] ?? '')),
                InventoryValuationReportExport::sanitizeCell((string) $row['warehouse_name']),
                (float) $row['quantity'],
                ! empty($row['is_dead_stock']) ? 'Stok Mati' : 'Aktif',
            ];
            if ($canVal) {
                $line[] = (float) ($row['avg_cost'] ?? 0);
                $line[] = (float) ($row['stock_value'] ?? 0);
            }
            $rows[] = $line;
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $formats = ['B' => NumberFormat::FORMAT_TEXT, 'E' => '#,##0.##'];
        if (! empty($this->report['can_view_value'])) {
            $formats['G'] = '#,##0';
            $formats['H'] = '#,##0';
        }

        return $formats;
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F172A']],
            ],
        ];
    }

    /**
     * @return array<class-string, callable>
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => static function (AfterSheet $event): void {
                $event->sheet->getDelegate()->freezePane('A2');
            },
        ];
    }
}
