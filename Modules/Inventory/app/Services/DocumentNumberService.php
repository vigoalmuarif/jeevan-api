<?php

namespace Modules\Inventory\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Services\DocumentNumberSeriesService;

class DocumentNumberService
{
    public function nextStockTransferNumber(): string
    {
        return $this->nextDocumentNumber('stock_transfer', 'stock_transfers', 'TRF');
    }

    public function nextStockAdjustmentNumber(): string
    {
        return $this->nextDocumentNumber('stock_adjustment', 'stock_adjustments', 'ADJ');
    }

    public function nextStockRequestNumber(): string
    {
        return $this->nextDocumentNumber('stock_request', 'stock_requests', 'STR');
    }

    public function nextStockOpnameNumber(): string
    {
        return $this->nextDocumentNumber('stock_opname', 'stock_opnames', 'OPN');
    }

    private function nextDocumentNumber(string $seriesType, string $table, string $defaultPrefix): string
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        // Serialize generation per merchant to avoid duplicate numbers on concurrent requests.
        DB::table('merchants')->where('id', $merchantId)->lockForUpdate()->first();

        $now = now();
        $custom = app(DocumentNumberSeriesService::class)->resolveRuntimeConfig((int) $merchantId, $seriesType, $now);

        $prefix = $custom['rendered_prefix'] ?? ($defaultPrefix.'-'.$now->format('Ymd').'-');
        $padding = $custom['padding_length'] ?? 6;
        $minStart = $custom['next_number'] ?? 1;

        $previousNumber = DB::table($table)
            ->where('merchant_id', $merchantId)
            ->where('document_number', 'like', $prefix.'%')
            ->orderByDesc('document_number')
            ->value('document_number');

        $current = 0;
        if ($previousNumber) {
            $suffix = substr((string) $previousNumber, strlen($prefix));
            if (ctype_digit($suffix)) {
                $current = (int) $suffix;
            }
        }

        $sequence = max($minStart, $current + 1);

        return $prefix.str_pad((string) $sequence, $padding, '0', STR_PAD_LEFT);
    }

    public function nextStockOpnameGroupCode(): string
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        DB::table('merchants')->where('id', $merchantId)->lockForUpdate()->first();

        $prefix = 'OPG-'.now()->format('Ymd').'-';
        $previousCode = DB::table('stock_opnames')
            ->where('merchant_id', $merchantId)
            ->where('session_group_code', 'like', $prefix.'%')
            ->orderByDesc('session_group_code')
            ->value('session_group_code');

        $sequence = $previousCode && preg_match('/-(\d+)$/', $previousCode, $matches)
            ? ((int) $matches[1]) + 1
            : 1;

        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }
}
