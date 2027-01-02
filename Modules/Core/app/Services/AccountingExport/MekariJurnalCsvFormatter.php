<?php

declare(strict_types=1);

namespace Modules\Core\Services\AccountingExport;

/**
 * Formatter CSV Jurnal Umum siap impor ke Mekari Jurnal (*TransactionDate, *TransactionNo, *AccountCode, Description, Debit, Credit, Tags).
 */
class MekariJurnalCsvFormatter implements AccountingCsvFormatterInterface
{
    public function __construct(
        private readonly AccurateCsvFormatter $accurateFormatter,
    ) {}

    public function preset(): string
    {
        return 'mekari_jurnal';
    }

    public function label(): string
    {
        return 'Mekari Jurnal (Impor Jurnal)';
    }

    public function format(string $dataset, array $rows, array $meta = []): array
    {
        $accurate = $this->accurateFormatter->format($dataset, $rows, $meta);

        $headers = [
            '*TransactionDate',
            '*TransactionNo',
            '*AccountCode',
            'Description',
            'Debit',
            'Credit',
            'Tags',
        ];

        $out = [];
        foreach ($accurate['rows'] as $line) {
            // Accurate columns: [0:Tanggal, 1:NoBukti, 2:KodeAkun, 3:NamaAkun, 4:Debit, 5:Kredit, 6:Cabang, 7:Keterangan]
            $out[] = [
                $line[0],
                $line[1],
                $line[2],
                $line[7],
                $line[4],
                $line[5],
                $line[6],
            ];
        }

        return ['headers' => $headers, 'rows' => $out];
    }
}
