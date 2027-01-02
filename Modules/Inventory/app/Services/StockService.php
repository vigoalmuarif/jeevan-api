<?php

namespace Modules\Inventory\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Helpers\SchemaCache;

/** The single write path for current stock and the immutable stock ledger. */
class StockService
{
    private static ?bool $hasStockBatchesTable = null;

    public static function resetSchemaCache(): void
    {
        self::$hasStockBatchesTable = null;
    }

    public function recordMutation(
        int $warehouseId,
        int $productVariantId,
        float $baseQuantity,
        string $mutationType,
        ?float $incomingUnitCost = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $referenceNumber = null,
        ?string $notes = null,
        mixed $mutatedAt = null,
        // [DITAMBAH] Biaya masuk ASLI dari mutasi masuk yang sedang dibalik (mis. void penerimaan
        // barang). Hanya dipakai untuk mutasi keluar (quantity < 0). Lihat penjelasan di bawah.
        ?float $reversedUnitCost = null,
        ?bool $allowNegativeOverride = null,
        bool $skipAutoFefo = false,
    ): object {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('recordMutation harus selalu dijalankan di dalam DB::transaction().');
        }

        $quantity = round($baseQuantity, 4);
        if ($quantity == 0.0) {
            throw ValidationException::withMessages(['quantity' => 'Jumlah mutasi stok tidak boleh nol.']);
        }

        $stock = DB::table('warehouse_stocks')
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $productVariantId)
            ->lockForUpdate()
            ->first();

        if (! $stock) {
            DB::table('warehouse_stocks')->insertOrIgnore([
                'merchant_id' => $merchantId,
                'warehouse_id' => $warehouseId,
                'product_variant_id' => $productVariantId,
                'quantity' => 0,
                'avg_cost' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $stock = DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $productVariantId)
                ->lockForUpdate()
                ->first();
        }

        if (! $stock) {
            throw new \RuntimeException('Saldo stok tidak dapat dikunci untuk diperbarui.');
        }

        $before = (float) $stock->quantity;
        $averageCostBefore = (float) $stock->avg_cost;
        $after = round($before + $quantity, 4);

        $allowNegative = $allowNegativeOverride ?? $this->allowsNegativeStock();
        if ($after < 0 && ! $allowNegative) {
            throw ValidationException::withMessages([
                'items' => 'Stok tidak mencukupi. Pengurangan akan membuat saldo stok menjadi negatif.',
            ]);
        }

        if ($quantity > 0) {
            $unitCost = $incomingUnitCost ?? $averageCostBefore;
            $averageCostAfter = $before > 0
                ? (($before * $averageCostBefore) + ($quantity * $unitCost)) / $after
                : $unitCost;
        } else {
            // [DIUBAH - DEC-08] Pembalikan mutasi masuk ($reversedUnitCost terisi): nilai persediaan
            // yang keluar adalah sebesar biaya masuk aslinya, sehingga moving average kembali ke
            // posisi sebelum mutasi masuk tersebut.
            if ($reversedUnitCost !== null) {
                $unitCost = $reversedUnitCost;
                if ($after > 0) {
                    $revertedValue = ($before * $averageCostBefore) + ($quantity * $reversedUnitCost);
                    $averageCostAfter = $revertedValue > 0
                        ? ($revertedValue / $after)
                        : $averageCostBefore;
                } else {
                    $averageCostAfter = $averageCostBefore;
                }
            } else {
                // Mutasi keluar biasa: biaya = rata-rata berjalan.
                // [DEC-09] Jika avg_cost <= 0 (mis. stok awal 0 atau penjualan mendahului input barang),
                // gunakan fallback dari harga modal master/mutasi terakhir agar HPP tidak 0.
                $unitCost = $averageCostBefore;
                if ($unitCost <= 0) {
                    $fallback = $this->resolveFallbackCost((int) $merchantId, $productVariantId);
                    if ($fallback > 0) {
                        $unitCost = $fallback;
                        $averageCostBefore = $fallback;
                    }
                }
                $averageCostAfter = $averageCostBefore;
            }
        }

        $unitCost = round(max(0, $unitCost), 4);
        $averageCostAfter = $after == 0.0 ? 0 : round(max(0, $averageCostAfter), 4);
        $effectiveAt = $mutatedAt ? Carbon::parse($mutatedAt) : now();

        DB::table('warehouse_stocks')
            ->where('id', $stock->id)
            ->update([
                'quantity' => $after,
                'avg_cost' => $averageCostAfter,
                'last_mutated_at' => $effectiveAt,
                'updated_at' => now(),
            ]);

        $mutationId = DB::table('stock_mutations')->insertGetId([
            'merchant_id' => $merchantId,
            'warehouse_id' => $warehouseId,
            'product_variant_id' => $productVariantId,
            'mutation_type' => $mutationType,
            'quantity' => $quantity,
            'quantity_before' => $before,
            'quantity_after' => $after,
            'unit_cost' => $unitCost,
            'total_cost' => round($quantity * $unitCost, 4),
            'avg_cost_after' => $averageCostAfter,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reference_number' => $referenceNumber,
            'notes' => $notes,
            'mutated_at' => $effectiveAt,
            'created_by' => auth()->guard('merchant')->id(),
            'created_at' => now(),
        ]);

        // Pemotongan otomatis Smart FEFO untuk mutasi keluar (selain void GR, retur pembelian, expiry write-off, void adjustment, dan batch eksplisit seperti Stock Opname).
        if (! $skipAutoFefo && $quantity < 0 && ! in_array($mutationType, ['purchase_receipt_void', 'purchase_return', 'expiry_writeoff', 'stock_adjustment_void'], true)) {
            if (self::$hasStockBatchesTable === null) {
                self::$hasStockBatchesTable = SchemaCache::hasTable('stock_batches');
            }
            if (self::$hasStockBatchesTable) {
                app(StockBatchService::class)->deductFefo(
                    warehouseId: $warehouseId,
                    productVariantId: $productVariantId,
                    baseQuantity: abs($quantity),
                    stockMutationId: (int) $mutationId,
                    mutationType: $mutationType,
                );
            }
        }

        // Pemulihan batch otomatis saat void penjualan POS / void resep berdasarkan stock_mutation_batches asal.
        if ($quantity > 0 && in_array($mutationType, ['sales_void', 'recipe_void'], true) && $referenceType && $referenceId) {
            if (self::$hasStockBatchesTable === null) {
                self::$hasStockBatchesTable = SchemaCache::hasTable('stock_batches');
            }
            if (self::$hasStockBatchesTable) {
                $sourceTypes = $mutationType === 'recipe_void' ? ['recipe_out'] : ['sales_out', 'pos_sale'];
                $sourceMutationId = DB::table('stock_mutations')
                    ->where('merchant_id', $merchantId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('product_variant_id', $productVariantId)
                    ->where('reference_type', $referenceType)
                    ->where('reference_id', $referenceId)
                    ->whereIn('mutation_type', $sourceTypes)
                    ->orderByDesc('id')
                    ->value('id');

                if ($sourceMutationId) {
                    app(StockBatchService::class)->restoreFromMutation(
                        sourceMutationId: (int) $sourceMutationId,
                        maxQuantity: abs($quantity),
                        reversalMutationId: (int) $mutationId,
                    );
                }
            }
        }

        return (object) [
            'id' => $mutationId,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'quantity_before' => $before,
            'quantity_after' => $after,
        ];
    }

    private function allowsNegativeStock(): bool
    {
        $metadata = MerchantContext::get()?->metadata ?? [];

        return (bool) data_get($metadata, 'inventory.allow_negative_stock', false);
    }

    /**
     * Resolusi harga modal fallback saat mutasi keluar terjadi pada stok 0 atau negatif (DEC-09).
     */
    private function resolveFallbackCost(int $merchantId, int $productVariantId): float
    {
        // 1. Mutasi masuk terakhir yang memiliki unit_cost > 0
        $lastCost = DB::table('stock_mutations')
            ->where('merchant_id', $merchantId)
            ->where('product_variant_id', $productVariantId)
            ->where('quantity', '>', 0)
            ->where('unit_cost', '>', 0)
            ->orderByDesc('id')
            ->value('unit_cost');

        if ($lastCost !== null && (float) $lastCost > 0) {
            return (float) $lastCost;
        }

        // 2. Harga modal standar (cost) pada satuan dasar (is_base = true)
        $masterCost = DB::table('product_variant_units')
            ->where('merchant_id', $merchantId)
            ->where('product_variant_id', $productVariantId)
            ->where('is_base', true)
            ->whereNull('deleted_at')
            ->value('cost');

        if ($masterCost !== null && (float) $masterCost > 0) {
            return (float) $masterCost;
        }

        // 3. Fallback jika tidak ada is_base = true, ambil unit lain yang memiliki cost > 0
        $anyUnit = DB::table('product_variant_units')
            ->where('merchant_id', $merchantId)
            ->where('product_variant_id', $productVariantId)
            ->where('cost', '>', 0)
            ->whereNull('deleted_at')
            ->first(['cost', 'conversion_value']);

        if ($anyUnit && (float) $anyUnit->conversion_value > 0) {
            return (float) $anyUnit->cost / (float) $anyUnit->conversion_value;
        }

        return 0.0;
    }
}
