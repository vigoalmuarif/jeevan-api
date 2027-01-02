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

class FnbAnalyticsReportExport implements Export, WithMultipleSheets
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
            new FnbMenuEngineeringSheet($this->report),
            new FnbPeakHoursSheet($this->report),
            new FnbTableAndKdsSheet($this->report),
        ];
    }
}

class FnbMenuEngineeringSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Menu Engineering';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        $headers = ['Menu', 'Kategori', 'Qty Terjual', 'Mix (%)', 'Harga Rata-rata (IDR)', 'Penjualan Bersih (IDR)'];
        if (! empty($this->report['can_view_profit'])) {
            $headers[] = 'HPP / Unit (IDR)';
            $headers[] = 'Margin Kontribusi / Unit (IDR)';
            $headers[] = 'Total Kontribusi (IDR)';
            $headers[] = 'Margin (%)';
            $headers[] = 'Kuadran BCG';
            $headers[] = 'Rekomendasi';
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
        foreach ($this->report['menu_engineering']['items'] ?? [] as $row) {
            $line = [
                SalesSummaryReportExport::sanitizeCell((string) $row['product_name']),
                SalesSummaryReportExport::sanitizeCell((string) $row['category_name']),
                (float) $row['qty_sold'],
                (float) $row['mix_pct'],
                (float) $row['avg_price'],
                (float) $row['net_sales'],
            ];
            if ($canProfit) {
                $line[] = (float) ($row['avg_cost'] ?? 0);
                $line[] = (float) ($row['unit_cm'] ?? 0);
                $line[] = (float) ($row['cm_total'] ?? 0);
                $line[] = (float) ($row['margin_pct'] ?? 0);
                $line[] = SalesSummaryReportExport::sanitizeCell((string) ($row['quadrant_label'] ?? '—'));
                $line[] = SalesSummaryReportExport::sanitizeCell((string) ($row['recommendation'] ?? '—'));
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
            'C' => '#,##0.##',
            'D' => '0.00"%"',
            'E' => '#,##0',
            'F' => '#,##0',
        ];
        if (! empty($this->report['can_view_profit'])) {
            $formats['G'] = '#,##0';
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

class FnbPeakHoursSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Peak Hours';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return ['Jam', 'Jumlah Transaksi', 'Total Penjualan (IDR)'];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [];
        foreach ($this->report['peak_hours']['by_hour'] ?? [] as $row) {
            $rows[] = [
                (string) $row['label'],
                (int) $row['tx_count'],
                (float) $row['net_sales'],
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        return ['B' => '#,##0', 'C' => '#,##0'];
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

class FnbTableAndKdsSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Meja & Stasiun KDS';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return ['Bagian', 'Nama Meja / Stasiun', 'Jumlah Trx / Tiket', 'Total Penjualan (IDR)', 'Rata-rata Durasi (Menit)', 'On-Time SLA (%)'];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [];
        foreach ($this->report['table_turnover']['by_table'] ?? [] as $t) {
            $rows[] = [
                'Meja Dine-In',
                SalesSummaryReportExport::sanitizeCell((string) $t['table_label']),
                (int) $t['tx_count'],
                (float) $t['total_sales'],
                (float) $t['avg_turnover_minutes'],
                '',
            ];
        }
        foreach ($this->report['kds_sla']['by_station'] ?? [] as $st) {
            $rows[] = [
                'Stasiun KDS',
                SalesSummaryReportExport::sanitizeCell((string) $st['station_name']),
                (int) $st['total_tickets'],
                0.0,
                (float) $st['avg_prep_minutes'],
                (float) $st['on_time_rate_pct'],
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
            'C' => '#,##0',
            'D' => '#,##0',
            'E' => '0.0',
            'F' => '0.0"%"',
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
