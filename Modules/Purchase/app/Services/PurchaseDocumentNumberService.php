<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Services\DocumentNumberSeriesService;

class PurchaseDocumentNumberService
{
    /** @var array<string, array{prefix:string,table:string}> */
    private const DOCUMENTS = [
        'purchase_order' => ['prefix' => 'PO', 'table' => 'purchase_orders'],
        'goods_receipt' => ['prefix' => 'GR', 'table' => 'goods_receipts'],
        'purchase_invoice' => ['prefix' => 'PI', 'table' => 'purchase_invoices'],
        'purchase_payment' => ['prefix' => 'PAY', 'table' => 'purchase_payments'],
        'purchase_request' => ['prefix' => 'PR', 'table' => 'purchase_requests'],
        'purchase_return' => ['prefix' => 'PRET', 'table' => 'purchase_returns'],
    ];

    public function generate(string $type): string
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $document = self::DOCUMENTS[$type] ?? throw new InvalidArgumentException('Jenis dokumen pembelian tidak dikenal.');

        if (DB::transactionLevel() === 0) {
            throw new LogicException('PurchaseDocumentNumberService::generate() harus dipanggil di dalam DB::transaction().');
        }

        $now = now();
        $custom = app(DocumentNumberSeriesService::class)->resolveRuntimeConfig((int) $merchantId, $type, $now);

        $periodKey = $custom['period_key'] ?? $now->format('Ymd');
        $prefix = $custom['rendered_prefix'] ?? ($document['prefix'].'-'.$periodKey.'-');
        $padding = $custom['padding_length'] ?? 6;
        $minStart = $custom['next_number'] ?? 1;

        if (Schema::hasTable('purchase_document_sequences')) {
            $sequence = $this->nextSequenceFromTable((int) $merchantId, $type, $periodKey, $document['table'], $prefix, $minStart);

            return $prefix.str_pad((string) $sequence, $padding, '0', STR_PAD_LEFT);
        }

        DB::table('merchants')->where('id', $merchantId)->lock('for no key update')->first();

        $sequence = max($minStart, $this->existingMaxSequence((int) $merchantId, $document['table'], $prefix) + 1);

        return $prefix.str_pad((string) $sequence, $padding, '0', STR_PAD_LEFT);
    }

    private function nextSequenceFromTable(
        int $merchantId,
        string $type,
        string $periodKey,
        string $documentTable,
        string $prefix,
        int $minStart = 1,
    ): int {
        if (DB::getDriverName() === 'pgsql') {
            $exists = DB::table('purchase_document_sequences')
                ->where('merchant_id', $merchantId)
                ->where('document_type', $type)
                ->where('period_key', $periodKey)
                ->exists();

            $seed = $exists ? 1 : max($minStart, $this->existingMaxSequence($merchantId, $documentTable, $prefix) + 1);
            $now = now()->toDateTimeString();

            $row = DB::selectOne(
                'INSERT INTO purchase_document_sequences (merchant_id, document_type, period_key, last_sequence, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON CONFLICT (merchant_id, document_type, period_key)
                 DO UPDATE SET last_sequence = GREATEST(purchase_document_sequences.last_sequence + 1, ?), updated_at = EXCLUDED.updated_at
                 RETURNING last_sequence',
                [$merchantId, $type, $periodKey, $seed, $now, $now, $minStart]
            );

            return (int) $row->last_sequence;
        }

        $existing = DB::table('purchase_document_sequences')
            ->where('merchant_id', $merchantId)
            ->where('document_type', $type)
            ->where('period_key', $periodKey)
            ->lockForUpdate()
            ->first();

        $now = now();
        if ($existing) {
            $next = max($minStart, (int) $existing->last_sequence + 1);
            DB::table('purchase_document_sequences')
                ->where('id', $existing->id)
                ->update([
                    'last_sequence' => $next,
                    'updated_at' => $now,
                ]);

            return $next;
        }

        $next = max($minStart, $this->existingMaxSequence($merchantId, $documentTable, $prefix) + 1);
        DB::table('purchase_document_sequences')->insert([
            'merchant_id' => $merchantId,
            'document_type' => $type,
            'period_key' => $periodKey,
            'last_sequence' => $next,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $next;
    }

    private function existingMaxSequence(int $merchantId, string $documentTable, string $prefix): int
    {
        $lastNumber = DB::table($documentTable)
            ->where('merchant_id', $merchantId)
            ->where('document_number', 'like', $prefix.'%')
            ->orderByDesc('document_number')
            ->value('document_number');

        if (! $lastNumber) {
            return 0;
        }

        $suffix = substr((string) $lastNumber, strlen($prefix));

        return ctype_digit($suffix) ? (int) $suffix : 0;
    }
}
