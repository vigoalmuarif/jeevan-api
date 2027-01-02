<?php

declare(strict_types=1);

namespace Modules\Core\Services\AccountingExport;

class GenericAccountingCsvFormatter implements AccountingCsvFormatterInterface
{
    public function preset(): string
    {
        return 'generic';
    }

    public function label(): string
    {
        return 'Standar Excel (Umum)';
    }

    public function format(string $dataset, array $rows, array $meta = []): array
    {
        return match ($dataset) {
            'sales_daily' => $this->formatSalesDaily($rows),
            'sales_detail' => $this->formatSalesDetail($rows),
            'purchases' => $this->formatPurchases($rows),
            'expenses_cash' => $this->formatExpensesCash($rows),
            default => ['headers' => [], 'rows' => []],
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    private function formatSalesDaily(array $rows): array
    {
        $headers = [
            'Tanggal',
            'Cabang',
            'Metode Bayar',
            'Kode Akun Kas',
            'Jumlah Nota',
            'DPP (Pra-Pajak)',
            'Diskon',
            'Service Charge',
            'Pajak (PPN/PB1)',
            'Total Penjualan',
            'HPP (COGS)',
        ];

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                (string) $r['date'],
                (string) $r['branch_name'],
                (string) $r['payment_method'],
                (string) $r['account_code'],
                (string) $r['tx_count'],
                $this->num($r['dpp']),
                $this->num($r['discount_total']),
                $this->num($r['service_charge_total']),
                $this->num($r['tax_amount']),
                $this->num($r['grand_total']),
                $this->num($r['total_cogs']),
            ];
        }

        return ['headers' => $headers, 'rows' => $out];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    private function formatSalesDetail(array $rows): array
    {
        $headers = [
            'Tanggal',
            'No. Transaksi',
            'Cabang',
            'Pelanggan',
            'Subtotal',
            'Diskon',
            'Service Charge',
            'Pajak (PPN/PB1)',
            'Grand Total',
            'HPP (COGS)',
            'Metode Pembayaran',
        ];

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                (string) $r['date'],
                (string) $r['transaction_number'],
                (string) $r['branch_name'],
                (string) $r['customer_name'],
                $this->num($r['subtotal']),
                $this->num($r['discount_amount']),
                $this->num($r['service_charge_amount']),
                $this->num($r['tax_amount']),
                $this->num($r['grand_total']),
                $this->num($r['total_cogs']),
                (string) $r['payment_summary'],
            ];
        }

        return ['headers' => $headers, 'rows' => $out];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    private function formatPurchases(array $rows): array
    {
        $headers = [
            'Tanggal Faktur',
            'No. Dokumen',
            'No. Faktur Supplier',
            'Cabang',
            'Supplier',
            'Subtotal',
            'Diskon',
            'Pajak',
            'Grand Total',
            'Sudah Dibayar',
            'Status Bayar',
        ];

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                (string) $r['date'],
                (string) $r['document_number'],
                (string) $r['supplier_invoice_number'],
                (string) $r['branch_name'],
                (string) $r['supplier_name'],
                $this->num($r['items_subtotal']),
                $this->num($r['discount_amount']),
                $this->num($r['tax_amount']),
                $this->num($r['grand_total']),
                $this->num($r['paid_amount']),
                (string) $r['payment_status'],
            ];
        }

        return ['headers' => $headers, 'rows' => $out];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    private function formatExpensesCash(array $rows): array
    {
        $headers = [
            'Tanggal',
            'No. Transaksi',
            'Cabang',
            'Kode Akun Kas/Bank',
            'Akun Kas/Bank',
            'Arah',
            'Jenis',
            'Kategori',
            'Klasifikasi',
            'Kode Akun Eksternal',
            'Nominal',
            'Referensi',
            'Keterangan',
        ];

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                (string) $r['date'],
                (string) $r['transaction_number'],
                (string) $r['branch_name'],
                (string) $r['cash_account_code'],
                (string) $r['cash_account_name'],
                $r['direction'] === 'in' ? 'Masuk' : 'Keluar',
                (string) $r['transaction_type'],
                (string) $r['category_name'],
                (string) $r['classification'],
                (string) $r['external_account_code'],
                $this->num($r['amount']),
                (string) $r['reference_number'],
                (string) $r['description'],
            ];
        }

        return ['headers' => $headers, 'rows' => $out];
    }

    private function num(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
