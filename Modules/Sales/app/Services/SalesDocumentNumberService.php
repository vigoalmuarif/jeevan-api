<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Services\DocumentNumberSeriesService;

class SalesDocumentNumberService
{
    public function nextShiftNumber(): string
    {
        return $this->nextNumber('cashier_shifts', 'shift_number', 'SHF');
    }

    public function nextTransactionNumber(): string
    {
        return $this->nextNumber('sales_transactions', 'transaction_number', 'POS');
    }

    public function nextReturnNumber(): string
    {
        return $this->nextNumber('sales_returns', 'return_number', 'SRT');
    }

    /**
     * Generate nomor antrian harian per cabang (misal: Q-001, Q-002) secara atomik.
     */
    public function nextQueueNumber(int $branchId): string
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $period = now()->format('Ymd');
        $docType = 'QUE-B'.$branchId;
        $next = $this->incrementSequence((int) $merchantId, $docType, $period);

        return 'Q-'.str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    }

    public function nextKitchenTicketNumber(int $branchId): string
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $period = now()->format('Ymd');
        $docType = 'KOT-B'.$branchId;
        $next = $this->incrementSequence((int) $merchantId, $docType, $period);

        return 'KOT-'.str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Increment sequence atomically in 1 SQL query on PostgreSQL (UPSERT RETURNING),
     * with portable fallback on SQLite/MySQL.
     */
    private function incrementSequence(int $merchantId, string $docType, string $period, int $minStart = 1): int
    {
        $now = now();

        if (DB::getDriverName() === 'pgsql') {
            $row = DB::selectOne(
                'INSERT INTO sales_document_sequences (merchant_id, doc_type, period, last_number, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON CONFLICT (merchant_id, doc_type, period)
                 DO UPDATE SET last_number = GREATEST(sales_document_sequences.last_number + 1, ?), updated_at = EXCLUDED.updated_at
                 RETURNING last_number',
                [$merchantId, $docType, $period, $minStart, $now, $now, $minStart]
            );

            return (int) ($row->last_number ?? $minStart);
        }

        DB::table('sales_document_sequences')->insertOrIgnore([
            'merchant_id' => $merchantId,
            'doc_type' => $docType,
            'period' => $period,
            'last_number' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $seqRow = DB::table('sales_document_sequences')
            ->where('merchant_id', $merchantId)
            ->where('doc_type', $docType)
            ->where('period', $period)
            ->lockForUpdate()
            ->first();

        $next = max($minStart, (int) ($seqRow?->last_number ?? 0) + 1);

        DB::table('sales_document_sequences')
            ->where('merchant_id', $merchantId)
            ->where('doc_type', $docType)
            ->where('period', $period)
            ->update([
                'last_number' => $next,
                'updated_at' => $now,
            ]);

        return $next;
    }

    private function nextNumber(string $table, string $column, string $code): string
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $seriesType = match ($code) {
            'POS' => 'sales_transaction',
            'SRT' => 'sales_return',
            'SHF' => 'cashier_shift',
            default => null,
        };

        $now = now();
        $custom = $seriesType !== null
            ? app(DocumentNumberSeriesService::class)->resolveRuntimeConfig((int) $merchantId, $seriesType, $now)
            : null;

        $period = $custom['period_key'] ?? $now->format('Ymd');
        $prefix = $custom['rendered_prefix'] ?? ($code.'-'.$period.'-');
        $padding = $custom['padding_length'] ?? 6;
        $minStart = $custom['next_number'] ?? 1;

        // Fast-path 1-query atomic increment on PostgreSQL when sequence row already exists for this period.
        if (DB::getDriverName() === 'pgsql') {
            $updated = DB::selectOne(
                'UPDATE sales_document_sequences
                 SET last_number = GREATEST(last_number + 1, ?), updated_at = ?
                 WHERE merchant_id = ? AND doc_type = ? AND period = ? AND last_number > 0
                 RETURNING last_number',
                [$minStart, $now, $merchantId, $code, $period]
            );
            if ($updated !== null) {
                return $prefix.str_pad((string) (int) $updated->last_number, $padding, '0', STR_PAD_LEFT);
            }
        }

        // Ensure sequence row exists for (merchant_id, doc_type, period) without locking the merchants table.
        DB::table('sales_document_sequences')->insertOrIgnore([
            'merchant_id' => $merchantId,
            'doc_type' => $code,
            'period' => $period,
            'last_number' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $seqRow = DB::table('sales_document_sequences')
            ->where('merchant_id', $merchantId)
            ->where('doc_type', $code)
            ->where('period', $period)
            ->lockForUpdate()
            ->first();

        $current = (int) ($seqRow?->last_number ?? 0);

        // Self-heal if existing records already exist for this period before sequence row was initialized.
        if ($current === 0) {
            $previous = DB::table($table)
                ->where('merchant_id', $merchantId)
                ->where($column, 'like', $prefix.'%')
                ->orderByDesc($column)
                ->value($column);

            if ($previous) {
                $suffix = substr((string) $previous, strlen($prefix));
                if (ctype_digit($suffix)) {
                    $current = (int) $suffix;
                }
            }
        }

        $next = max($minStart, $current + 1);

        DB::table('sales_document_sequences')
            ->where('merchant_id', $merchantId)
            ->where('doc_type', $code)
            ->where('period', $period)
            ->update([
                'last_number' => $next,
                'updated_at' => $now,
            ]);

        return $prefix.str_pad((string) $next, $padding, '0', STR_PAD_LEFT);
    }
}
