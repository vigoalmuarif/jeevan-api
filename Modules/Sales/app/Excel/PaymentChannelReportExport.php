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

class PaymentChannelReportExport implements Export, WithMultipleSheets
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
            new PaymentMethodSummarySheet($this->report),
            new SalesChannelSummarySheet($this->report),
        ];
    }
}

class PaymentMethodSummarySheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Metode Pembayaran';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'Metode Pembayaran',
            'Kode',
            'Jumlah Pembayaran',
            'Transaksi',
            'Bruto Diterima (IDR)',
            'Biaya MDR / Fee (IDR)',
            'Net Settlement (IDR)',
            'Porsi (%)',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [];
        foreach ($this->report['payment_methods'] ?? [] as $row) {
            $rows[] = [
                SalesSummaryReportExport::sanitizeCell((string) $row['label']),
                SalesSummaryReportExport::sanitizeCell((string) $row['method_code']),
                (int) $row['payment_count'],
                (int) $row['tx_count'],
                (float) $row['gross_amount'],
                (float) $row['mdr_fee_amount'],
                (float) $row['net_settlement'],
                (float) $row['share_pct'],
            ];
        }

        $s = $this->report['summary'] ?? [];
        $rows[] = [
            'TOTAL',
            '',
            (int) ($s['total_payments'] ?? 0),
            (int) ($s['transaction_count'] ?? 0),
            (float) ($s['total_received'] ?? 0),
            (float) ($s['total_mdr_fee'] ?? 0),
            (float) ($s['total_net_settlement'] ?? 0),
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
        $lastRow = count($this->report['payment_methods'] ?? []) + 2;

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

class SalesChannelSummarySheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Channel & Order Type';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'Tipe Pesanan',
            'Channel / Price List',
            'Transaksi',
            'Penjualan Kotor (IDR)',
            'Rata-rata Nota (IDR)',
            'Porsi (%)',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [];
        foreach ($this->report['channels'] ?? [] as $row) {
            $rows[] = [
                SalesSummaryReportExport::sanitizeCell((string) $row['order_type_label']),
                SalesSummaryReportExport::sanitizeCell((string) $row['sales_channel']),
                (int) $row['tx_count'],
                (float) $row['gross_sales'],
                (float) $row['average_order_value'],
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
            'C' => '#,##0',
            'D' => '#,##0',
            'E' => '#,##0',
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
