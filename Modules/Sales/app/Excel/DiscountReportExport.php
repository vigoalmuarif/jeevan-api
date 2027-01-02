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

class DiscountReportExport implements Export, WithMultipleSheets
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
            new DiscountBySourceSheet($this->report),
            new DiscountAuditLogSheet($this->report),
        ];
    }
}

class DiscountBySourceSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Ringkasan Promo & Diskon';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'Sumber Potongan',
            'Nama Diskon / Promo / Voucher',
            'Kode',
            'Jumlah Pemakaian',
            'Transaksi',
            'Total Potongan (IDR)',
            'Porsi (%)',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [];
        foreach ($this->report['by_name'] ?? [] as $row) {
            $rows[] = [
                SalesSummaryReportExport::sanitizeCell((string) $row['source_label']),
                SalesSummaryReportExport::sanitizeCell((string) $row['name']),
                SalesSummaryReportExport::sanitizeCell((string) ($row['source_code'] ?? '')),
                (int) $row['usage_count'],
                (int) $row['tx_count'],
                (float) $row['discount_amount'],
                (float) $row['share_pct'],
            ];
        }

        $s = $this->report['summary'] ?? [];
        $rows[] = [
            'TOTAL',
            '',
            '',
            (int) ($s['total_usages'] ?? 0),
            (int) ($s['affected_transactions'] ?? 0),
            (float) ($s['total_discount_amount'] ?? 0),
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
            'D' => '#,##0',
            'E' => '#,##0',
            'F' => '#,##0',
            'G' => '0.0"%"',
        ];
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $lastRow = count($this->report['by_name'] ?? []) + 2;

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

class DiscountAuditLogSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    public function title(): string
    {
        return 'Log Audit Diskon';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'Waktu',
            'No. Transaksi',
            'Cabang',
            'Sumber',
            'Nama / Promo',
            'Kode',
            'Nominal Potongan (IDR)',
            'Kasir',
            'Supervisor (PIN)',
            'Alasan / Catatan',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [];
        foreach ($this->report['logs'] ?? [] as $row) {
            $reason = trim(implode(' — ', array_filter([$row['reason_label'] ?? null, $row['reason_note'] ?? null])));
            $rows[] = [
                SalesSummaryReportExport::sanitizeCell((string) $row['sold_at']),
                SalesSummaryReportExport::sanitizeCell((string) $row['transaction_number']),
                SalesSummaryReportExport::sanitizeCell((string) $row['branch_name']),
                SalesSummaryReportExport::sanitizeCell((string) $row['source_label']),
                SalesSummaryReportExport::sanitizeCell((string) $row['name']),
                SalesSummaryReportExport::sanitizeCell((string) ($row['source_code'] ?? '')),
                (float) $row['discount_amount'],
                SalesSummaryReportExport::sanitizeCell((string) $row['cashier_name']),
                SalesSummaryReportExport::sanitizeCell((string) ($row['authorizer_name'] ?? '—')),
                SalesSummaryReportExport::sanitizeCell($reason !== '' ? $reason : '—'),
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
            'G' => '#,##0',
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
