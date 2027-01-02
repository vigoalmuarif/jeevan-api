<?php

declare(strict_types=1);

namespace Modules\Core\Services\AccountingExport;

use Illuminate\Support\Carbon;

/**
 * Formatter CSV Jurnal Umum siap impor ke Accurate Online (DD/MM/YYYY, Debit/Kredit seimbang).
 */
class AccurateCsvFormatter implements AccountingCsvFormatterInterface
{
    public function preset(): string
    {
        return 'accurate';
    }

    public function label(): string
    {
        return 'Accurate Online (Impor Jurnal)';
    }

    public function format(string $dataset, array $rows, array $meta = []): array
    {
        $headers = [
            'Tanggal',
            'No. Bukti',
            'Kode Akun',
            'Nama Akun',
            'Debit',
            'Kredit',
            'Cabang',
            'Keterangan',
        ];

        $lines = match ($dataset) {
            'sales_daily' => $this->buildSalesDailyLines($rows),
            'sales_detail' => $this->buildSalesDetailLines($rows),
            'purchases' => $this->buildPurchaseLines($rows),
            'expenses_cash' => $this->buildCashLines($rows),
            default => [],
        };

        return ['headers' => $headers, 'rows' => $lines];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, string>>
     */
    private function buildSalesDailyLines(array $rows): array
    {
        $out = [];
        foreach ($rows as $idx => $r) {
            $date = $this->formatDate((string) $r['date']);
            $docNo = 'SLS-'.str_replace('-', '', (string) $r['date']).'-'.str_pad((string) ($idx + 1), 3, '0', STR_PAD_LEFT);
            $branch = (string) $r['branch_name'];
            $desc = "Rekap Penjualan {$r['date']} ({$r['payment_method']}, {$r['tx_count']} nota)";
            $cashCode = (string) ($r['account_code'] ?: '1101');

            $grandTotal = round((float) $r['grand_total'], 2);
            $dpp = round((float) $r['dpp'], 2);
            $tax = round((float) $r['tax_amount'], 2);
            $cogs = round((float) $r['total_cogs'], 2);

            if ($grandTotal > 0) {
                $out[] = [$date, $docNo, $cashCode, "Kas/Bank - {$r['payment_method']}", $this->num($grandTotal), '0.00', $branch, $desc];
                if ($dpp > 0) {
                    $out[] = [$date, $docNo, '4101', 'Pendapatan Penjualan', '0.00', $this->num($dpp), $branch, $desc];
                }
                if ($tax > 0) {
                    $out[] = [$date, $docNo, '2102', 'Hutang Pajak Penjualan (PPN/PB1)', '0.00', $this->num($tax), $branch, $desc];
                }
            }

            if ($cogs > 0) {
                $out[] = [$date, $docNo, '5101', 'Harga Pokok Penjualan (HPP)', $this->num($cogs), '0.00', $branch, $desc];
                $out[] = [$date, $docNo, '1301', 'Persediaan Barang', '0.00', $this->num($cogs), $branch, $desc];
            }
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, string>>
     */
    private function buildSalesDetailLines(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $date = $this->formatDate((string) $r['date']);
            $docNo = (string) $r['transaction_number'];
            $branch = (string) $r['branch_name'];
            $desc = "Penjualan {$docNo} - {$r['customer_name']} ({$r['payment_summary']})";

            $grandTotal = round((float) $r['grand_total'], 2);
            $tax = round((float) $r['tax_amount'], 2);
            $dpp = round($grandTotal - $tax, 2);
            $cogs = round((float) $r['total_cogs'], 2);

            if ($grandTotal > 0) {
                $out[] = [$date, $docNo, '1101', 'Kas / Bank Penjualan', $this->num($grandTotal), '0.00', $branch, $desc];
                if ($dpp > 0) {
                    $out[] = [$date, $docNo, '4101', 'Pendapatan Penjualan', '0.00', $this->num($dpp), $branch, $desc];
                }
                if ($tax > 0) {
                    $out[] = [$date, $docNo, '2102', 'Hutang Pajak Penjualan', '0.00', $this->num($tax), $branch, $desc];
                }
            }

            if ($cogs > 0) {
                $out[] = [$date, $docNo, '5101', 'Harga Pokok Penjualan (HPP)', $this->num($cogs), '0.00', $branch, $desc];
                $out[] = [$date, $docNo, '1301', 'Persediaan Barang', '0.00', $this->num($cogs), $branch, $desc];
            }
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, string>>
     */
    private function buildPurchaseLines(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $date = $this->formatDate((string) $r['date']);
            $docNo = (string) $r['document_number'];
            $branch = (string) $r['branch_name'];
            $desc = "Faktur Pembelian {$docNo} - {$r['supplier_name']}";

            $grandTotal = round((float) $r['grand_total'], 2);
            $tax = round((float) $r['tax_amount'], 2);
            $dpp = round($grandTotal - $tax, 2);

            if ($grandTotal > 0) {
                if ($dpp > 0) {
                    $out[] = [$date, $docNo, '1301', 'Persediaan Barang', $this->num($dpp), '0.00', $branch, $desc];
                }
                if ($tax > 0) {
                    $out[] = [$date, $docNo, '1401', 'PPN Masukan', $this->num($tax), '0.00', $branch, $desc];
                }
                $out[] = [$date, $docNo, '2101', 'Hutang Usaha Supplier', '0.00', $this->num($grandTotal), $branch, $desc];
            }
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, string>>
     */
    private function buildCashLines(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $date = $this->formatDate((string) $r['date']);
            $docNo = (string) $r['transaction_number'];
            $branch = (string) $r['branch_name'];
            $amount = round((float) $r['amount'], 2);
            if ($amount <= 0) {
                continue;
            }

            $cashCode = (string) ($r['cash_account_code'] ?: '1101');
            $cashName = (string) ($r['cash_account_name'] ?: 'Kas/Bank');
            $counterCode = (string) ($r['external_account_code'] ?: ($r['direction'] === 'out' ? '6199' : '4201'));
            $counterName = (string) ($r['category_name'] ?: ($r['direction'] === 'out' ? 'Biaya Operasional' : 'Pendapatan Lain-lain'));
            $desc = trim((string) ($r['description'] ?: $counterName));

            if ($r['direction'] === 'out') {
                $out[] = [$date, $docNo, $counterCode, $counterName, $this->num($amount), '0.00', $branch, $desc];
                $out[] = [$date, $docNo, $cashCode, $cashName, '0.00', $this->num($amount), $branch, $desc];
            } else {
                $out[] = [$date, $docNo, $cashCode, $cashName, $this->num($amount), '0.00', $branch, $desc];
                $out[] = [$date, $docNo, $counterCode, $counterName, '0.00', $this->num($amount), $branch, $desc];
            }
        }

        return $out;
    }

    private function formatDate(string $isoDate): string
    {
        return Carbon::parse($isoDate)->format('d/m/Y');
    }

    private function num(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
