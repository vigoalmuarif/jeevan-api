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

class ShiftVarianceReportExport implements Export, WithMultipleSheets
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
            new ShiftCashierSummarySheet($this->report),
            new ShiftDetailListSheet($this->report),
        ];
    }
}

class ShiftCashierSummarySheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Performa per Kasir';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'Kasir',
            'Jumlah Shift',
            'Transaksi Selesai',
            'Void',
            'Total Omzet (IDR)',
            'Akumulasi Selisih Kas (IDR)',
            'Shift Kurang (Short)',
            'Shift Lebih (Over)',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [];
        foreach ($this->report['by_cashier'] ?? [] as $row) {
            $rows[] = [
                SalesSummaryReportExport::sanitizeCell((string) $row['cashier_name']),
                (int) $row['shift_count'],
                (int) $row['tx_count'],
                (int) $row['voided_count'],
                (float) $row['total_sales'],
                (float) $row['net_variance'],
                (int) $row['short_count'],
                (int) $row['over_count'],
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
            'B' => '#,##0',
            'C' => '#,##0',
            'D' => '#,##0',
            'E' => '#,##0',
            'F' => '#,##0',
            'G' => '#,##0',
            'H' => '#,##0',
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

class ShiftDetailListSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Rincian Shift';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'Cabang',
            'Kasir',
            'Status',
            'Waktu Buka',
            'Waktu Tutup',
            'Trx',
            'Total Omzet (IDR)',
            'Kas Awal (IDR)',
            'Kas Ekspektasi (IDR)',
            'Kas Aktual (IDR)',
            'Selisih Kas (IDR)',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [];
        foreach ($this->report['shifts'] ?? [] as $row) {
            $rows[] = [
                SalesSummaryReportExport::sanitizeCell((string) $row['branch_name']),
                SalesSummaryReportExport::sanitizeCell((string) $row['cashier_name']),
                $row['status'] === 'closed' ? 'Tutup' : 'Aktif',
                SalesSummaryReportExport::sanitizeCell((string) $row['opened_at']),
                SalesSummaryReportExport::sanitizeCell((string) ($row['closed_at'] ?? '—')),
                (int) $row['tx_count'],
                (float) $row['total_sales'],
                (float) $row['opening_cash'],
                $row['expected_cash'] !== null ? (float) $row['expected_cash'] : 0.0,
                $row['actual_cash'] !== null ? (float) $row['actual_cash'] : 0.0,
                $row['variance'] !== null ? (float) $row['variance'] : 0.0,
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
            'F' => '#,##0',
            'G' => '#,##0',
            'H' => '#,##0',
            'I' => '#,##0',
            'J' => '#,##0',
            'K' => '#,##0',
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
