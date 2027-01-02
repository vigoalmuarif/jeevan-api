<?php

declare(strict_types=1);

namespace Modules\Sales\Excel;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ItemSalesReportExport implements Export, FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Penjualan Produk';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        $groupBy = (string) ($this->report['filters']['group_by'] ?? 'product');
        $labelHeader = match ($groupBy) {
            'category' => 'Kategori',
            'variant' => 'Varian Produk',
            default => 'Produk',
        };

        $headers = [
            $labelHeader,
            'SKU',
            'Kategori',
            'Qty Terjual',
            'Transaksi',
            'Penjualan Kotor (IDR)',
            'Diskon Item (IDR)',
            'Alokasi Diskon Nota (IDR)',
            'Penjualan Bersih (IDR)',
            'Kontribusi (%)',
        ];

        if (! empty($this->report['can_view_profit'])) {
            $headers[] = 'HPP / COGS (IDR)';
            $headers[] = 'Laba Kotor (IDR)';
            $headers[] = 'Margin (%)';
        }

        return $headers;
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $canProfit = ! empty($this->report['can_view_profit']);
        $rows = [];

        foreach ($this->report['rows'] ?? [] as $row) {
            $line = [
                SalesSummaryReportExport::sanitizeCell((string) $row['label']),
                SalesSummaryReportExport::sanitizeCell((string) ($row['sku'] ?? '')),
                SalesSummaryReportExport::sanitizeCell((string) ($row['category_name'] ?? '')),
                (float) $row['qty_sold'],
                (int) $row['tx_count'],
                (float) $row['gross_sales'],
                (float) $row['item_discount'],
                (float) $row['order_discount_allocated'],
                (float) $row['net_sales'],
                (float) $row['revenue_share_pct'],
            ];

            if ($canProfit) {
                $line[] = (float) ($row['total_cogs'] ?? 0);
                $line[] = (float) ($row['gross_profit'] ?? 0);
                $line[] = (float) ($row['gross_margin_pct'] ?? 0);
            }

            $rows[] = $line;
        }

        $s = $this->report['summary'] ?? [];
        $totalRow = [
            'TOTAL',
            '',
            '',
            (float) ($s['total_qty_sold'] ?? 0),
            '',
            (float) ($s['gross_sales'] ?? 0),
            '',
            '',
            (float) ($s['net_sales'] ?? 0),
            100.0,
        ];

        if ($canProfit) {
            $totalRow[] = (float) ($s['total_cogs'] ?? 0);
            $totalRow[] = (float) ($s['gross_profit'] ?? 0);
            $totalRow[] = (float) ($s['gross_margin_pct'] ?? 0);
        }

        $rows[] = $totalRow;

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $formats = [
            'B' => NumberFormat::FORMAT_TEXT,
            'D' => '#,##0.##',
            'E' => '#,##0',
            'F' => '#,##0',
            'G' => '#,##0',
            'H' => '#,##0',
            'I' => '#,##0',
            'J' => '0.0"%"',
        ];

        if (! empty($this->report['can_view_profit'])) {
            $formats['K'] = '#,##0';
            $formats['L'] = '#,##0';
            $formats['M'] = '0.0"%"';
        }

        return $formats;
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $lastRow = count($this->report['rows'] ?? []) + 2;

        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '0F172A'],
                ],
            ],
            $lastRow => [
                'font' => ['bold' => true],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => 'F1F5F9'],
                ],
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
