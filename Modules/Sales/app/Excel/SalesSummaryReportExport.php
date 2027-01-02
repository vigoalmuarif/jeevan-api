<?php

declare(strict_types=1);

namespace Modules\Sales\Excel;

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
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class SalesSummaryReportExport implements Export, WithMultipleSheets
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
        $sheets = [
            new SalesSummaryTrendSheet($this->report),
        ];

        if (! empty($this->report['branch_breakdown'])) {
            $sheets[] = new SalesSummaryBranchSheet($this->report);
        }

        return $sheets;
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

class SalesSummaryTrendSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Ringkasan & Tren';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        $headers = [
            'Periode',
            'Transaksi',
            'Penjualan Kotor (IDR)',
            'Total Diskon (IDR)',
            'Retur Bersih (IDR)',
            'Pajak (IDR)',
            'Service Charge (IDR)',
            'Penjualan Bersih (IDR)',
        ];

        if (! empty($this->report['can_view_profit'])) {
            $headers[] = 'HPP / COGS (IDR)';
            $headers[] = 'Laba Kotor (IDR)';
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

        foreach ($this->report['series'] ?? [] as $row) {
            $line = [
                SalesSummaryReportExport::sanitizeCell((string) $row['period']),
                (int) $row['tx_count'],
                (float) $row['gross_sales'],
                (float) $row['discount_total'],
                (float) $row['returns_total'],
                (float) $row['tax_total'],
                (float) $row['service_charge_total'],
                (float) $row['net_sales'],
            ];

            if ($canProfit) {
                $line[] = (float) ($row['total_cogs'] ?? 0);
                $line[] = (float) ($row['gross_profit'] ?? 0);
            }

            $rows[] = $line;
        }

        $s = $this->report['summary'] ?? [];
        $totalRow = [
            'TOTAL',
            (int) ($s['transaction_count'] ?? 0),
            (float) ($s['gross_sales'] ?? 0),
            (float) ($s['discount_total'] ?? 0),
            (float) ($s['returns_total'] ?? 0),
            (float) ($s['tax_total'] ?? 0),
            (float) ($s['service_charge_total'] ?? 0),
            (float) ($s['net_sales'] ?? 0),
        ];

        if ($canProfit) {
            $totalRow[] = (float) ($s['total_cogs'] ?? 0);
            $totalRow[] = (float) ($s['gross_profit'] ?? 0);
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
            'B' => '#,##0',
            'C' => '#,##0',
            'D' => '#,##0',
            'E' => '#,##0',
            'F' => '#,##0',
            'G' => '#,##0',
            'H' => '#,##0',
        ];

        if (! empty($this->report['can_view_profit'])) {
            $formats['I'] = '#,##0';
            $formats['J'] = '#,##0';
        }

        return $formats;
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $lastRow = count($this->report['series'] ?? []) + 2;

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

class SalesSummaryBranchSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Per Cabang';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        $headers = [
            'Cabang',
            'Transaksi',
            'Penjualan Kotor (IDR)',
            'Total Diskon (IDR)',
            'Retur Bersih (IDR)',
            'Penjualan Bersih (IDR)',
            'Rata-rata Nota (IDR)',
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

        foreach ($this->report['branch_breakdown'] ?? [] as $row) {
            $line = [
                SalesSummaryReportExport::sanitizeCell((string) $row['branch_name']),
                (int) $row['tx_count'],
                (float) $row['gross_sales'],
                (float) $row['discount_total'],
                (float) $row['returns_total'],
                (float) $row['net_sales'],
                (float) $row['average_order_value'],
            ];

            if ($canProfit) {
                $line[] = (float) ($row['total_cogs'] ?? 0);
                $line[] = (float) ($row['gross_profit'] ?? 0);
                $line[] = (float) ($row['gross_margin_pct'] ?? 0);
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
        $formats = [
            'B' => '#,##0',
            'C' => '#,##0',
            'D' => '#,##0',
            'E' => '#,##0',
            'F' => '#,##0',
            'G' => '#,##0',
        ];

        if (! empty($this->report['can_view_profit'])) {
            $formats['H'] = '#,##0';
            $formats['I'] = '#,##0';
            $formats['J'] = '0.0"%"';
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
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '0F172A'],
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
