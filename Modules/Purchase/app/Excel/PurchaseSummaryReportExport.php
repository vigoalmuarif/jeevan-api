<?php

declare(strict_types=1);

namespace Modules\Purchase\Excel;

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

class PurchaseSummaryReportExport implements Export, WithMultipleSheets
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
            new PurchaseBySupplierSheet($this->report),
            new PurchaseByProductSheet($this->report),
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

class PurchaseBySupplierSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Rekap per Supplier';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'Supplier',
            'Jumlah Faktur',
            'Pembelian Kotor (IDR)',
            'Retur Pembelian (IDR)',
            'Pembelian Bersih (IDR)',
            'Sudah Dibayar (IDR)',
            'Sisa Hutang (IDR)',
            'Porsi (%)',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [];
        foreach ($this->report['by_supplier'] ?? [] as $row) {
            $rows[] = [
                PurchaseSummaryReportExport::sanitizeCell((string) $row['supplier_name']),
                (int) $row['invoice_count'],
                (float) $row['gross_purchase'],
                (float) $row['return_total'],
                (float) $row['net_purchase'],
                (float) $row['paid_total'],
                (float) $row['outstanding_balance'],
                (float) $row['share_pct'],
            ];
        }

        $s = $this->report['summary'] ?? [];
        $rows[] = [
            'TOTAL',
            (int) ($s['invoice_count'] ?? 0),
            (float) ($s['gross_purchase'] ?? 0),
            (float) ($s['return_total'] ?? 0),
            (float) ($s['net_purchase'] ?? 0),
            (float) ($s['paid_total'] ?? 0),
            (float) ($s['outstanding_balance'] ?? 0),
            100.0,
        ];

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        return [
            'B' => '#,##0',
            'C' => '#,##0',
            'D' => '#,##0',
            'E' => '#,##0',
            'F' => '#,##0',
            'G' => '#,##0',
            'H' => '0.0"%"',
        ];
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $lastRow = count($this->report['by_supplier'] ?? []) + 2;

        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F172A']],
            ],
            $lastRow => [
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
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

class PurchaseByProductSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Rekap per Produk';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'Produk',
            'SKU',
            'Faktur',
            'Qty Dibeli',
            'Harga Rata-rata (IDR)',
            'Harga Terendah (IDR)',
            'Harga Tertinggi (IDR)',
            'Total Pembelian (IDR)',
            'Porsi (%)',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [];
        foreach ($this->report['by_product'] ?? [] as $row) {
            $rows[] = [
                PurchaseSummaryReportExport::sanitizeCell((string) $row['product_name']),
                PurchaseSummaryReportExport::sanitizeCell((string) ($row['sku'] ?? '')),
                (int) $row['invoice_count'],
                (float) $row['qty_purchased'],
                (float) $row['avg_unit_price'],
                (float) $row['min_unit_price'],
                (float) $row['max_unit_price'],
                (float) $row['total_amount'],
                (float) $row['share_pct'],
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        return [
            'B' => NumberFormat::FORMAT_TEXT,
            'C' => '#,##0',
            'D' => '#,##0.##',
            'E' => '#,##0',
            'F' => '#,##0',
            'G' => '#,##0',
            'H' => '#,##0',
            'I' => '0.0"%"',
        ];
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
