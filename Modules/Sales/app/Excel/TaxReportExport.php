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

class TaxReportExport implements Export, WithMultipleSheets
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
            new TaxDailySheet($this->report),
            new TaxByRateSheet($this->report),
        ];
    }
}

class TaxDailySheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Pajak Harian';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'Tanggal',
            'Transaksi',
            'Penjualan Termasuk Pajak (IDR)',
            'DPP / Dasar Pajak (IDR)',
            'Pajak Terkumpul (IDR)',
            'Koreksi Pajak Retur (IDR)',
            'Pajak Bersih (IDR)',
            'Service Charge (IDR)',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [];
        foreach ($this->report['daily'] ?? [] as $row) {
            $rows[] = [
                SalesSummaryReportExport::sanitizeCell((string) $row['date']),
                (int) $row['tx_count'],
                (float) $row['gross_sales'],
                (float) $row['taxable_base'],
                (float) $row['tax_collected'],
                (float) $row['return_tax_reversed'],
                (float) $row['net_tax_payable'],
                (float) $row['service_charge_amount'],
            ];
        }

        $s = $this->report['summary'] ?? [];
        $rows[] = [
            'TOTAL',
            (int) ($s['transaction_count'] ?? 0),
            (float) ($s['gross_sales_incl_tax'] ?? 0),
            (float) ($s['taxable_base'] ?? 0),
            (float) ($s['tax_collected'] ?? 0),
            (float) ($s['return_tax_reversed'] ?? 0),
            (float) ($s['net_tax_payable'] ?? 0),
            (float) ($s['service_charge_total'] ?? 0),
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
            'H' => '#,##0',
        ];
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $lastRow = count($this->report['daily'] ?? []) + 2;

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

class TaxByRateSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Per Tarif Pajak';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'Tarif Pajak',
            'Persentase (%)',
            'Jumlah Baris Item',
            'DPP / Dasar Pengenaan (IDR)',
            'Total Pajak (IDR)',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [];
        foreach ($this->report['by_rate'] ?? [] as $row) {
            $rows[] = [
                SalesSummaryReportExport::sanitizeCell((string) $row['label']),
                (float) $row['tax_rate'],
                (int) $row['line_count'],
                (float) $row['taxable_base'],
                (float) $row['tax_amount'],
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
            'B' => '0.00"%"',
            'C' => '#,##0',
            'D' => '#,##0',
            'E' => '#,##0',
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
