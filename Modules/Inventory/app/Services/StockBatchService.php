<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Enums\MutationType;
use Modules\Inventory\Models\StockBatch;
use Modules\Inventory\Models\StockExpiryWriteoff;
use Modules\Inventory\Models\StockExpiryWriteoffItem;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Manajemen saldo stok per Batch/Lot & Expiry Date (tabel stock_batches),
 * audit traceability (stock_mutation_batches), pemotongan Smart FEFO,
 * propagasi batch saat transfer antar-gudang, serta pemusnahan kedaluwarsa (write-off).
 *
 * Kebijakan merge batch eksisting: unique(product_variant_id, warehouse_id, expiry_date).
 */
class StockBatchService
{
    private const SALES_MUTATION_TYPES = ['sales_out', 'pos_sale', 'recipe_out'];

    public function addBatch(
        int $warehouseId,
        int $productVariantId,
        string $batchNumber,
        ?string $expiryDate,
        float $baseQuantity,
        float $unitCost,
        ?int $goodsReceiptId = null,
        ?string $notes = null,
        ?int $stockMutationId = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
    ): ?StockBatch {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('addBatch harus dijalankan di dalam DB::transaction().');
        }

        // Tabel stock_batches eksisting mensyaratkan expiry_date NOT NULL (merge by expiry_date).
        if (empty($expiryDate)) {
            return null;
        }

        $qty = number_format(round($baseQuantity, 4), 4, '.', '');
        if (bccomp($qty, '0', 4) <= 0) {
            throw ValidationException::withMessages(['batches' => 'Kuantitas batch harus lebih besar dari 0.']);
        }

        $batchNo = trim($batchNumber) !== '' ? trim($batchNumber) : null;
        $incomingCost = round(max(0.0, $unitCost), 4);

        $existing = StockBatch::query()
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $productVariantId)
            ->whereDate('expiry_date', $expiryDate)
            ->lockForUpdate()
            ->first();

        if ($existing) {
            $oldRemaining = (string) $existing->qty_remaining;
            $oldCost = (float) ($existing->unit_cost ?? 0);
            $newRemaining = bcadd($oldRemaining, $qty, 4);

            // Weighted average cost terhadap qty_remaining agar valuasi batch tidak rusak saat merge.
            if (bccomp($oldRemaining, '0', 4) > 0 && (float) $newRemaining > 0) {
                $weightedCost = (((float) $oldRemaining * $oldCost) + ((float) $qty * $incomingCost)) / (float) $newRemaining;
            } else {
                $weightedCost = $incomingCost;
            }

            $existing->forceFill([
                'qty_received' => bcadd((string) $existing->qty_received, $qty, 4),
                'qty_remaining' => $newRemaining,
                'batch_number' => (bccomp($oldRemaining, '0', 4) > 0 && ! empty($existing->batch_number))
                    ? $existing->batch_number
                    : ($batchNo ?? $existing->batch_number),
                'unit_cost' => round(max(0.0, $weightedCost), 4),
                'notes' => $notes ?? $existing->notes,
            ])->save();

            $this->recordMutationBatchLink((int) $merchantId, $stockMutationId, (int) $existing->id, $qty);

            return $existing;
        }

        $resolvedSourceType = $sourceType ?? ($goodsReceiptId ? 'goods_receipt' : null);
        $resolvedSourceId = $sourceId ?? $goodsReceiptId;

        $batch = StockBatch::create([
            'warehouse_id' => $warehouseId,
            'product_variant_id' => $productVariantId,
            'batch_number' => $batchNo,
            'expiry_date' => $expiryDate,
            'qty_received' => $qty,
            'qty_remaining' => $qty,
            'unit_cost' => $incomingCost,
            'source_type' => $resolvedSourceType,
            'source_id' => $resolvedSourceId,
            'created_by' => auth('merchant')->id(),
            'notes' => $notes,
        ]);

        $this->recordMutationBatchLink((int) $merchantId, $stockMutationId, (int) $batch->id, $qty);

        return $batch;
    }

    /**
     * Kurangi batch spesifik berdasarkan expiry_date (atau fallback batch_number) saat Void GR.
     */
    public function deductSpecificBatch(
        int $warehouseId,
        int $productVariantId,
        string $batchNumber,
        float $baseQuantity,
        ?string $expiryDate = null,
        ?int $stockMutationId = null,
        ?float $reversedUnitCost = null,
    ): void {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('deductSpecificBatch harus dijalankan di dalam DB::transaction().');
        }

        if (empty($expiryDate) && trim($batchNumber) === '') {
            return;
        }

        $qty = number_format(round(abs($baseQuantity), 4), 4, '.', '');
        $query = StockBatch::query()
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $productVariantId);

        if (! empty($expiryDate)) {
            $query->whereDate('expiry_date', $expiryDate);
        } else {
            $query->where('batch_number', trim($batchNumber));
        }

        $batch = $query->lockForUpdate()->first();

        if (! $batch) {
            return;
        }

        $oldRemaining = number_format(round((float) $batch->qty_remaining, 4), 4, '.', '');
        if (bccomp($oldRemaining, $qty, 4) < 0) {
            $label = $batch->batch_number ?: ($batch->expiry_date?->toDateString() ?? '#'.$batch->id);
            throw ValidationException::withMessages([
                'batches' => "Stok batch {$label} tersisa {$batch->qty_remaining}, tidak mencukupi untuk membatalkan {$qty} (sebagian batch sudah terpakai/terjual).",
            ]);
        }

        $newRemaining = bcsub($oldRemaining, $qty, 4);
        $updates = [
            'qty_received' => bccomp((string) $batch->qty_received, $qty, 4) >= 0
                ? bcsub((string) $batch->qty_received, $qty, 4)
                : '0.0000',
            'qty_remaining' => $newRemaining,
        ];

        if ($reversedUnitCost !== null) {
            if (bccomp($newRemaining, '0', 4) > 0) {
                $oldCost = number_format(round(max(0.0, (float) ($batch->unit_cost ?? 0)), 4), 4, '.', '');
                $revCost = number_format(round(max(0.0, $reversedUnitCost), 4), 4, '.', '');
                $newValue = bcsub(bcmul($oldRemaining, $oldCost, 10), bcmul($qty, $revCost, 10), 10);
                $updates['unit_cost'] = bccomp($newValue, '0', 10) > 0
                    ? round((float) bcdiv($newValue, $newRemaining, 10), 4)
                    : round(max(0.0, (float) ($batch->unit_cost ?? 0)), 4);
            } else {
                $updates['unit_cost'] = 0.0;
            }
        }

        $batch->forceFill($updates)->save();

        $this->recordMutationBatchLink((int) $merchantId, $stockMutationId, (int) $batch->id, '-'.$qty);
    }

    /**
     * Pemotongan otomatis Smart FEFO (First Expired, First Out) saat terjadi mutasi keluar.
     * - Untuk penjualan/konsumsi resep: memprioritaskan batch belum kedaluwarsa (>= hari ini) dulu.
     * - Jika setting merchant inventory.block_expired_sale = true dan batch layak tidak mencukupi,
     *   transaksi ditolak (422) agar barang expired tidak pernah terjual ke pelanggan.
     * - Mencatat traceability ke stock_mutation_batches bila $stockMutationId tersedia.
     *
     * @return list<array{stock_batch_id:int,batch_number:?string,expiry_date:string,quantity:float,unit_cost:float}>
     */
    public function deductFefo(
        int $warehouseId,
        int $productVariantId,
        float $baseQuantity,
        ?int $stockMutationId = null,
        ?string $mutationType = null,
    ): array {
        $merchantId = MerchantContext::id();
        if (! $merchantId || $baseQuantity <= 0) {
            return [];
        }

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('deductFefo harus dijalankan di dalam DB::transaction().');
        }

        $batches = StockBatch::query()
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $productVariantId)
            ->where('qty_remaining', '>', 0)
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($batches->isEmpty()) {
            return [];
        }

        $todayStr = Carbon::today()->toDateString();
        $isSalesMutation = $mutationType !== null && in_array($mutationType, self::SALES_MUTATION_TYPES, true);
        $remaining = number_format(round($baseQuantity, 4), 4, '.', '');

        if ($isSalesMutation) {
            $nonExpired = $batches->filter(fn (StockBatch $b) => ($b->expiry_date?->toDateString() ?? '') >= $todayStr)->values();
            $expired = $batches->filter(fn (StockBatch $b) => ($b->expiry_date?->toDateString() ?? '') < $todayStr)->values();

            if ($this->blocksExpiredSale() && $expired->isNotEmpty()) {
                $eligibleQty = '0.0000';
                foreach ($nonExpired as $nb) {
                    $eligibleQty = bcadd($eligibleQty, (string) $nb->qty_remaining, 4);
                }
                if (bccomp($eligibleQty, $remaining, 4) < 0) {
                    throw ValidationException::withMessages([
                        'batches' => 'Stok batch yang belum kedaluwarsa tidak mencukupi. Penjualan barang kedaluwarsa diblokir oleh pengaturan merchant.',
                    ]);
                }
            }

            // Prioritaskan batch layak (>= hari ini) lebih dulu, baru fallback ke expired jika diizinkan.
            $orderedBatches = $nonExpired->concat($expired);
        } else {
            $orderedBatches = $batches;
        }

        $allocations = [];

        foreach ($orderedBatches as $batch) {
            if (bccomp($remaining, '0', 4) <= 0) {
                break;
            }

            $available = (string) $batch->qty_remaining;
            $take = bccomp($available, $remaining, 4) >= 0 ? $remaining : $available;

            $batch->forceFill([
                'qty_remaining' => bcsub($available, $take, 4),
            ])->save();

            $this->recordMutationBatchLink((int) $merchantId, $stockMutationId, (int) $batch->id, '-'.$take);

            $allocations[] = [
                'stock_batch_id' => (int) $batch->id,
                'batch_number' => $batch->batch_number,
                'expiry_date' => (string) ($batch->expiry_date?->toDateString() ?? ''),
                'quantity' => (float) $take,
                'unit_cost' => (float) ($batch->unit_cost ?? 0),
            ];

            $remaining = bcsub($remaining, $take, 4);
        }

        return $allocations;
    }

    /**
     * Memulihkan qty_remaining persis ke batch asal berdasarkan catatan stock_mutation_batches
     * dari mutasi keluar sebelumnya (dipakai saat Void Sales, Void Resep, atau Cancel Transfer).
     */
    public function restoreFromMutation(
        int $sourceMutationId,
        ?float $maxQuantity = null,
        ?int $reversalMutationId = null,
    ): void {
        $merchantId = MerchantContext::id();
        if (! $merchantId || ! $this->tableExists('stock_mutation_batches')) {
            return;
        }

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('restoreFromMutation harus dijalankan di dalam DB::transaction().');
        }

        $links = DB::table('stock_mutation_batches')
            ->where('merchant_id', $merchantId)
            ->where('stock_mutation_id', $sourceMutationId)
            ->where('quantity', '<', 0)
            ->orderBy('id')
            ->get(['stock_batch_id', 'quantity']);

        if ($links->isEmpty()) {
            return;
        }

        $remaining = $maxQuantity !== null
            ? number_format(round(abs($maxQuantity), 4), 4, '.', '')
            : null;

        foreach ($links as $link) {
            if ($remaining !== null && bccomp($remaining, '0', 4) <= 0) {
                break;
            }

            $taken = ltrim((string) $link->quantity, '-');
            $taken = number_format((float) $taken, 4, '.', '');
            $restore = ($remaining !== null && bccomp($remaining, $taken, 4) < 0) ? $remaining : $taken;

            if (bccomp($restore, '0', 4) <= 0) {
                continue;
            }

            $batch = StockBatch::query()
                ->where('merchant_id', $merchantId)
                ->where('id', (int) $link->stock_batch_id)
                ->lockForUpdate()
                ->first();

            if (! $batch) {
                continue;
            }

            $batch->forceFill([
                'qty_remaining' => bcadd((string) $batch->qty_remaining, $restore, 4),
            ])->save();

            $this->recordMutationBatchLink((int) $merchantId, $reversalMutationId, (int) $batch->id, $restore);

            if ($remaining !== null) {
                $remaining = bcsub($remaining, $restore, 4);
            }
        }
    }

    /**
     * Membalik penambahan batch yang sebelumnya dicatat oleh mutasi masuk (mis. Void Penyesuaian Stok masuk).
     * Mengurangi qty_remaining pada batch persis yang ditambahkan oleh mutasi sumber.
     */
    public function reverseIncomingMutation(
        int $sourceMutationId,
        ?int $reversalMutationId = null,
    ): void {
        $merchantId = MerchantContext::id();
        if (! $merchantId || ! $this->tableExists('stock_mutation_batches') || ! $this->tableExists('stock_batches')) {
            return;
        }

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('reverseIncomingMutation harus dijalankan di dalam DB::transaction().');
        }

        $links = DB::table('stock_mutation_batches')
            ->where('merchant_id', $merchantId)
            ->where('stock_mutation_id', $sourceMutationId)
            ->where('quantity', '>', 0)
            ->orderBy('id')
            ->get(['stock_batch_id', 'quantity']);

        if ($links->isEmpty()) {
            return;
        }

        foreach ($links as $link) {
            $added = number_format(round((float) $link->quantity, 4), 4, '.', '');
            if (bccomp($added, '0', 4) <= 0) {
                continue;
            }

            $batch = StockBatch::query()
                ->where('merchant_id', $merchantId)
                ->where('id', (int) $link->stock_batch_id)
                ->lockForUpdate()
                ->first();

            if (! $batch) {
                continue;
            }

            $currentRemaining = number_format((float) $batch->qty_remaining, 4, '.', '');
            $deduct = bccomp($currentRemaining, $added, 4) >= 0 ? $added : $currentRemaining;
            if (bccomp($deduct, '0', 4) <= 0) {
                continue;
            }

            $batch->forceFill([
                'qty_remaining' => bcsub($currentRemaining, $deduct, 4),
            ])->save();

            $this->recordMutationBatchLink((int) $merchantId, $reversalMutationId, (int) $batch->id, '-'.$deduct);
        }
    }

    /**
     * Propagasi batch & tanggal kedaluwarsa dari mutasi transfer_out gudang asal
     * ke gudang tujuan saat receive() atau quickInternalTransfer().
     */
    public function propagateFromTransferOut(
        int $transferId,
        int $toWarehouseId,
        int $productVariantId,
        float $receivedQuantity,
        float $incomingUnitCost,
        ?int $incomingMutationId = null,
        ?string $notes = null,
    ): void {
        $merchantId = MerchantContext::id();
        if (! $merchantId || $receivedQuantity <= 0) {
            return;
        }
        if (! $this->tableExists('stock_batches') || ! $this->tableExists('stock_mutation_batches')) {
            return;
        }

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('propagateFromTransferOut harus dijalankan di dalam DB::transaction().');
        }

        $outMutationIds = DB::table('stock_mutations')
            ->where('merchant_id', $merchantId)
            ->where('reference_type', 'stock_transfer')
            ->where('reference_id', $transferId)
            ->where('product_variant_id', $productVariantId)
            ->where('mutation_type', 'transfer_out')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        if ($outMutationIds === []) {
            return;
        }

        $sourceBatches = DB::table('stock_mutation_batches as smb')
            ->join('stock_batches as sb', 'sb.id', '=', 'smb.stock_batch_id')
            ->where('smb.merchant_id', $merchantId)
            ->whereIn('smb.stock_mutation_id', $outMutationIds)
            ->where('smb.quantity', '<', 0)
            ->orderBy('smb.id')
            ->get([
                'sb.batch_number',
                'sb.expiry_date',
                'sb.unit_cost',
                'smb.quantity',
            ]);

        if ($sourceBatches->isEmpty()) {
            return;
        }

        $remaining = number_format(round($receivedQuantity, 4), 4, '.', '');

        foreach ($sourceBatches as $sb) {
            if (bccomp($remaining, '0', 4) <= 0) {
                break;
            }

            $taken = number_format(abs((float) $sb->quantity), 4, '.', '');
            $allocate = bccomp($taken, $remaining, 4) >= 0 ? $remaining : $taken;

            if (bccomp($allocate, '0', 4) <= 0 || empty($sb->expiry_date)) {
                continue;
            }

            $costToCarry = $incomingUnitCost > 0 ? $incomingUnitCost : (float) ($sb->unit_cost ?? 0);

            $this->addBatch(
                warehouseId: $toWarehouseId,
                productVariantId: $productVariantId,
                batchNumber: (string) ($sb->batch_number ?? ''),
                expiryDate: Carbon::parse((string) $sb->expiry_date)->toDateString(),
                baseQuantity: (float) $allocate,
                unitCost: $costToCarry,
                notes: $notes,
                stockMutationId: $incomingMutationId,
                sourceType: 'stock_transfer',
                sourceId: $transferId,
            );

            $remaining = bcsub($remaining, $allocate, 4);
        }
    }

    /**
     * Memulihkan batch gudang asal saat transfer berstatus shipped dibatalkan.
     */
    public function restoreFromTransferOut(
        int $transferId,
        int $productVariantId,
        ?int $reversalMutationId = null,
    ): void {
        $merchantId = MerchantContext::id();
        if (! $merchantId || ! $this->tableExists('stock_mutation_batches')) {
            return;
        }

        $outMutationIds = DB::table('stock_mutations')
            ->where('merchant_id', $merchantId)
            ->where('reference_type', 'stock_transfer')
            ->where('reference_id', $transferId)
            ->where('product_variant_id', $productVariantId)
            ->where('mutation_type', 'transfer_out')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        foreach ($outMutationIds as $outMutationId) {
            $this->restoreFromMutation((int) $outMutationId, null, $reversalMutationId);
        }
    }

    /**
     * Pemusnahan batch spesifik (Expiry Write-Off) secara atomik:
     * Kunci warehouse_stocks dulu (via StockService::recordMutation), lalu kunci stock_batches
     * untuk menjaga urutan lock identik (anti-deadlock DEC-07).
     */
    public function writeOffBatch(
        int $batchId,
        float $quantity,
        string $note,
        ?string $referenceNo = null,
    ): array {
        $merchantId = $this->requireMerchant();
        $qty = round($quantity, 4);
        if ($qty <= 0.0) {
            throw ValidationException::withMessages(['quantity' => 'Jumlah pemusnahan harus lebih besar dari 0.']);
        }

        $preview = StockBatch::query()
            ->where('merchant_id', $merchantId)
            ->find($batchId);

        abort_if(! $preview, 404, 'Batch stok tidak ditemukan.');
        $this->assertCanAccessWarehouse($merchantId, (int) $preview->warehouse_id);

        return DB::transaction(function () use ($merchantId, $batchId, $preview, $qty, $note, $referenceNo): array {
            $cleanNote = trim($note);
            $refNo = trim((string) $referenceNo) !== ''
                ? trim((string) $referenceNo)
                : $this->nextWriteOffNumber($merchantId);

            // 1. Mutasi stok utama (mengunci warehouse_stocks dulu sesuai urutan lock sistem; skip auto-FEFO karena batch ditunjuk eksplisit)
            $writeoff = StockExpiryWriteoff::query()->create([
                'warehouse_id' => (int) $preview->warehouse_id,
                'reference_no' => $refNo,
                'note' => $cleanNote,
                'created_by' => auth('merchant')->id(),
            ]);

            $mutation = app(StockService::class)->recordMutation(
                warehouseId: (int) $preview->warehouse_id,
                productVariantId: (int) $preview->product_variant_id,
                baseQuantity: -$qty,
                mutationType: MutationType::ExpiryWriteoff->value,
                referenceType: 'stock_expiry_writeoff',
                referenceId: (int) $writeoff->id,
                referenceNumber: $refNo,
                notes: $cleanNote,
            );

            // 2. Kunci baris batch spesifik setelah warehouse_stocks
            $batch = StockBatch::query()
                ->where('merchant_id', $merchantId)
                ->where('id', $batchId)
                ->lockForUpdate()
                ->firstOrFail();

            $qtyStr = number_format($qty, 4, '.', '');
            if (bccomp((string) $batch->qty_remaining, $qtyStr, 4) < 0) {
                throw ValidationException::withMessages([
                    'quantity' => "Jumlah pemusnahan ({$qty}) melebihi sisa batch ({$batch->qty_remaining}).",
                ]);
            }

            $newRemaining = bcsub((string) $batch->qty_remaining, $qtyStr, 4);
            $batch->forceFill([
                'qty_remaining' => $newRemaining,
            ])->save();

            StockExpiryWriteoffItem::query()->create([
                'stock_expiry_writeoff_id' => (int) $writeoff->id,
                'stock_batch_id' => (int) $batch->id,
                'quantity' => $qtyStr,
            ]);

            $this->recordMutationBatchLink($merchantId, (int) $mutation->id, (int) $batch->id, '-'.$qtyStr);

            return [
                'writeoff_id' => (int) $writeoff->id,
                'reference_no' => $refNo,
                'batch_id' => (int) $batch->id,
                'quantity_written_off' => (float) $qtyStr,
                'qty_remaining' => (float) $newRemaining,
                'stock_mutation_id' => (int) $mutation->id,
            ];
        });
    }

    /**
     * Rekonsiliasi saldo batch spesifik saat posting Stock Opname (berbasis delta per expiry_date).
     * Wajib dijalankan di dalam DB::transaction() setelah warehouse_stocks dikunci.
     *
     * @param  list<array{stock_batch_id?:?int,batch_number?:?string,expiry_date:string,delta:float}>  $batchDeltas
     * @return array<string, int> Peta expiry_date (Y-m-d) => stock_batch_id
     */
    public function reconcileOpnameBatches(
        int $warehouseId,
        int $productVariantId,
        array $batchDeltas,
        float $unitCost,
        int $opnameId,
        ?int $stockMutationId = null,
        ?string $notes = null,
    ): array {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('reconcileOpnameBatches harus dijalankan di dalam DB::transaction().');
        }

        if (! $this->tableExists('stock_batches') || $batchDeltas === []) {
            return [];
        }

        usort($batchDeltas, static fn (array $a, array $b): int => strcmp((string) $a['expiry_date'], (string) $b['expiry_date']));

        $resolvedIds = [];

        foreach ($batchDeltas as $entry) {
            $expiryDate = Carbon::parse((string) $entry['expiry_date'])->toDateString();
            $delta = round((float) $entry['delta'], 4);
            $batchNumber = trim((string) ($entry['batch_number'] ?? ''));

            if ($delta == 0.0) {
                continue;
            }

            if ($delta > 0) {
                $batch = $this->addBatch(
                    warehouseId: $warehouseId,
                    productVariantId: $productVariantId,
                    batchNumber: $batchNumber,
                    expiryDate: $expiryDate,
                    baseQuantity: $delta,
                    unitCost: $unitCost,
                    notes: $notes,
                    stockMutationId: $stockMutationId,
                    sourceType: 'stock_opname',
                    sourceId: $opnameId,
                );

                if ($batch) {
                    $resolvedIds[$expiryDate] = (int) $batch->id;
                }

                continue;
            }

            $absDelta = number_format(abs($delta), 4, '.', '');
            $batchQuery = StockBatch::query()
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $productVariantId);

            if (! empty($entry['stock_batch_id'])) {
                $batchQuery->where('id', (int) $entry['stock_batch_id']);
            } else {
                $batchQuery->whereDate('expiry_date', $expiryDate);
            }

            $batch = $batchQuery->lockForUpdate()->first();

            if (! $batch) {
                throw ValidationException::withMessages([
                    'batches' => "Batch kedaluwarsa {$expiryDate} tidak ditemukan untuk pengurangan opname.",
                ]);
            }

            $currentRemaining = number_format(round((float) $batch->qty_remaining, 4), 4, '.', '');
            if (bccomp($currentRemaining, $absDelta, 4) < 0) {
                $label = $batch->batch_number ?: ($batch->expiry_date?->toDateString() ?? '#'.$batch->id);
                throw ValidationException::withMessages([
                    'batches' => "Stok batch {$label} tersisa {$batch->qty_remaining}, tidak mencukupi untuk pengurangan opname sebesar {$absDelta}.",
                ]);
            }

            $batch->forceFill([
                'qty_remaining' => bcsub($currentRemaining, $absDelta, 4),
            ])->save();

            $this->recordMutationBatchLink((int) $merchantId, $stockMutationId, (int) $batch->id, '-'.$absDelta);
            $resolvedIds[$expiryDate] = (int) $batch->id;
        }

        return $resolvedIds;
    }

    /**
     * Pemusnahan otomatis batch kedaluwarsa yang ditandai `write_off_on_post` saat Stock Opname diposting.
     * Wajib dipanggil di dalam DB::transaction() setelah mutasi opname selesai.
     *
     * @param  list<array{opname_item_batch_id:int,product_variant_id:int,stock_batch_id:?int,expiry_date:string,quantity:float}>  $targets
     * @return array{writeoff_id:int,reference_no:string,item_batch_ids:list<int>}|null
     */
    public function writeOffOpnameBatches(
        int $warehouseId,
        array $targets,
        int $opnameId,
        string $opnameDocumentNumber,
    ): ?array {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('writeOffOpnameBatches harus dijalankan di dalam DB::transaction().');
        }

        $validTargets = array_values(array_filter($targets, static fn (array $t): bool => round((float) $t['quantity'], 4) > 0.0));
        if ($validTargets === [] || ! $this->tableExists('stock_expiry_writeoffs') || ! $this->tableExists('stock_batches')) {
            return null;
        }

        usort($validTargets, static function (array $a, array $b): int {
            $cmp = ((int) $a['product_variant_id']) <=> ((int) $b['product_variant_id']);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmpDate = strcmp((string) $a['expiry_date'], (string) $b['expiry_date']);
            if ($cmpDate !== 0) {
                return $cmpDate;
            }

            return ((int) $a['opname_item_batch_id']) <=> ((int) $b['opname_item_batch_id']);
        });

        $refNo = $this->nextWriteOffNumber((int) $merchantId);
        $note = "Pemusnahan otomatis barang kedaluwarsa dari Stock Opname {$opnameDocumentNumber}";

        $writeoff = StockExpiryWriteoff::query()->create([
            'warehouse_id' => $warehouseId,
            'reference_no' => $refNo,
            'note' => $note,
            'created_by' => auth('merchant')->id(),
        ]);

        // Kelompokkan per varian untuk mencatat 1 mutasi expiry_writeoff per varian secara deterministik (DEC-07)
        $byVariant = [];
        foreach ($validTargets as $target) {
            $byVariant[(int) $target['product_variant_id']][] = $target;
        }
        ksort($byVariant);

        $stockService = app(StockService::class);
        $affectedItemBatchIds = [];

        foreach ($byVariant as $variantId => $variantTargets) {
            $totalVariantQty = 0.0;
            foreach ($variantTargets as $t) {
                $totalVariantQty = round($totalVariantQty + (float) $t['quantity'], 4);
            }

            $mutation = $stockService->recordMutation(
                warehouseId: $warehouseId,
                productVariantId: $variantId,
                baseQuantity: -$totalVariantQty,
                mutationType: MutationType::ExpiryWriteoff->value,
                referenceType: 'stock_expiry_writeoff',
                referenceId: (int) $writeoff->id,
                referenceNumber: $refNo,
                notes: $note,
                skipAutoFefo: true,
            );

            foreach ($variantTargets as $t) {
                $expiryDate = Carbon::parse((string) $t['expiry_date'])->toDateString();
                $qtyStr = number_format(round((float) $t['quantity'], 4), 4, '.', '');

                $batchQuery = StockBatch::query()
                    ->where('merchant_id', $merchantId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('product_variant_id', $variantId);

                if (! empty($t['stock_batch_id'])) {
                    $batchQuery->where('id', (int) $t['stock_batch_id']);
                } else {
                    $batchQuery->whereDate('expiry_date', $expiryDate);
                }

                $batch = $batchQuery->lockForUpdate()->first();
                if (! $batch) {
                    throw ValidationException::withMessages([
                        'batches' => "Batch kedaluwarsa {$expiryDate} tidak ditemukan untuk pemusnahan otomatis.",
                    ]);
                }

                $currentRemaining = number_format(round((float) $batch->qty_remaining, 4), 4, '.', '');
                if (bccomp($currentRemaining, $qtyStr, 4) < 0) {
                    $label = $batch->batch_number ?: $expiryDate;
                    throw ValidationException::withMessages([
                        'batches' => "Sisa batch {$label} ({$batch->qty_remaining}) tidak mencukupi untuk pemusnahan otomatis ({$qtyStr}).",
                    ]);
                }

                $batch->forceFill([
                    'qty_remaining' => bcsub($currentRemaining, $qtyStr, 4),
                ])->save();

                StockExpiryWriteoffItem::query()->create([
                    'stock_expiry_writeoff_id' => (int) $writeoff->id,
                    'stock_batch_id' => (int) $batch->id,
                    'quantity' => $qtyStr,
                ]);

                $this->recordMutationBatchLink((int) $merchantId, (int) $mutation->id, (int) $batch->id, '-'.$qtyStr);
                $affectedItemBatchIds[] = (int) $t['opname_item_batch_id'];
            }
        }

        return [
            'writeoff_id' => (int) $writeoff->id,
            'reference_no' => $refNo,
            'item_batch_ids' => $affectedItemBatchIds,
        ];
    }

    /**
     * Memulihkan qty_remaining pada batch saat Void Retur Pembelian.
     *
     * @param  list<string>  $preferredExpiryDates
     */
    public function restoreForReturnVoid(
        int $warehouseId,
        int $productVariantId,
        float $baseQuantity,
        array $preferredExpiryDates = [],
        ?int $stockMutationId = null,
    ): void {
        $merchantId = MerchantContext::id();
        if (! $merchantId || $baseQuantity <= 0) {
            return;
        }

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('restoreForReturnVoid harus dijalankan di dalam DB::transaction().');
        }

        $remaining = number_format(round($baseQuantity, 4), 4, '.', '');

        $applyRestore = function ($batches) use (&$remaining, $merchantId, $stockMutationId): void {
            foreach ($batches as $batch) {
                if (bccomp($remaining, '0', 4) <= 0) {
                    break;
                }

                $room = bcsub((string) $batch->qty_received, (string) $batch->qty_remaining, 4);
                if (bccomp($room, '0', 4) <= 0) {
                    continue;
                }

                $add = bccomp($room, $remaining, 4) >= 0 ? $remaining : $room;
                $batch->forceFill([
                    'qty_remaining' => bcadd((string) $batch->qty_remaining, $add, 4),
                ])->save();

                $this->recordMutationBatchLink((int) $merchantId, $stockMutationId, (int) $batch->id, $add);

                $remaining = bcsub($remaining, $add, 4);
            }
        };

        $preferred = array_values(array_unique(array_filter($preferredExpiryDates)));
        if ($preferred !== []) {
            $preferredBatches = StockBatch::query()
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $productVariantId)
                ->whereIn('expiry_date', $preferred)
                ->orderByDesc('expiry_date')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            $applyRestore($preferredBatches);
        }

        if (bccomp($remaining, '0', 4) > 0) {
            $fallbackBatches = StockBatch::query()
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $productVariantId)
                ->whereColumn('qty_remaining', '<', 'qty_received')
                ->orderByDesc('expiry_date')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            $applyRestore($fallbackBatches);
        }
    }

    /**
     * Pemotongan batch saat Post Retur Pembelian: memprioritaskan expiry_date milik GR asal,
     * lalu fallback ke FEFO bila masih ada sisa.
     *
     * @param  list<string>  $preferredExpiryDates
     */
    public function deductForReturn(
        int $warehouseId,
        int $productVariantId,
        float $baseQuantity,
        array $preferredExpiryDates = [],
        ?int $stockMutationId = null,
    ): void {
        $merchantId = MerchantContext::id();
        if (! $merchantId || $baseQuantity <= 0) {
            return;
        }

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('deductForReturn harus dijalankan di dalam DB::transaction().');
        }

        $remaining = number_format(round($baseQuantity, 4), 4, '.', '');
        $preferred = array_values(array_unique(array_filter($preferredExpiryDates)));

        if ($preferred !== []) {
            $preferredBatches = StockBatch::query()
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $productVariantId)
                ->whereIn('expiry_date', $preferred)
                ->where('qty_remaining', '>', 0)
                ->orderBy('expiry_date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($preferredBatches as $batch) {
                if (bccomp($remaining, '0', 4) <= 0) {
                    break;
                }

                $available = (string) $batch->qty_remaining;
                $take = bccomp($available, $remaining, 4) >= 0 ? $remaining : $available;

                $batch->forceFill([
                    'qty_remaining' => bcsub($available, $take, 4),
                ])->save();

                $this->recordMutationBatchLink((int) $merchantId, $stockMutationId, (int) $batch->id, '-'.$take);

                $remaining = bcsub($remaining, $take, 4);
            }
        }

        if (bccomp($remaining, '0', 4) > 0) {
            $this->deductFefo($warehouseId, $productVariantId, (float) $remaining, $stockMutationId, MutationType::PurchaseReturn->value);
        }
    }

    public function getOptions(): array
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        [$criticalDays, $warningDays] = $this->expiryThresholds();

        $branchesQuery = Branch::query()
            ->where('branches.merchant_id', $merchantId)
            ->where('branches.is_active', true)
            ->whereNull('branches.deleted_at')
            ->whereExists(function ($sub) use ($merchantId) {
                $sub->selectRaw('1')
                    ->from('branch_warehouses as bw')
                    ->join('warehouses as w', 'w.id', '=', 'bw.warehouse_id')
                    ->whereColumn('bw.branch_id', 'branches.id')
                    ->where('bw.merchant_id', $merchantId)
                    ->where('bw.is_active', true)
                    ->where('w.merchant_id', $merchantId)
                    ->where('w.is_active', true)
                    ->whereNull('w.deleted_at');
            });

        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $branchesQuery->whereRaw('1 = 0');
            } else {
                $branchesQuery->whereIn('branches.id', $accessibleBranchIds);
            }
        }

        $branches = $branchesQuery
            ->select('branches.id', 'branches.name', 'branches.code')
            ->orderBy('branches.name')
            ->get()
            ->map(fn ($b) => ['id' => (int) $b->id, 'name' => (string) $b->name, 'code' => (string) ($b->code ?? '')])
            ->values()
            ->all();

        $warehousesQuery = Warehouse::query()
            ->where('warehouses.merchant_id', $merchantId)
            ->where('warehouses.is_active', true)
            ->whereNull('warehouses.deleted_at');

        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $warehousesQuery->whereRaw('1 = 0');
            } else {
                $warehousesQuery->whereExists(function ($sub) use ($merchantId, $accessibleBranchIds) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as bw')
                        ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                        ->whereColumn('bw.warehouse_id', 'warehouses.id')
                        ->where('bw.merchant_id', $merchantId)
                        ->where('bw.is_active', true)
                        ->where('b.merchant_id', $merchantId)
                        ->where('b.is_active', true)
                        ->whereNull('b.deleted_at')
                        ->whereIn('b.id', $accessibleBranchIds);
                });
            }
        }

        $rawWarehouses = $warehousesQuery
            ->select(['warehouses.id', 'warehouses.name', 'warehouses.code', 'warehouses.type'])
            ->orderBy('warehouses.name')
            ->get();

        $warehouseIds = $rawWarehouses->pluck('id')->all();
        $linksByWh = collect();
        if (! empty($warehouseIds)) {
            $linkQuery = DB::table('branch_warehouses as bw')
                ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                ->where('bw.merchant_id', $merchantId)
                ->where('bw.is_active', true)
                ->where('b.merchant_id', $merchantId)
                ->where('b.is_active', true)
                ->whereNull('b.deleted_at')
                ->whereIn('bw.warehouse_id', $warehouseIds);

            if ($accessibleBranchIds !== null && $accessibleBranchIds !== []) {
                $linkQuery->whereIn('b.id', $accessibleBranchIds);
            }

            $linksByWh = $linkQuery
                ->orderByDesc('bw.is_primary')
                ->orderBy('b.name')
                ->get(['bw.warehouse_id', 'b.id as branch_id', 'bw.is_primary'])
                ->groupBy('warehouse_id');
        }

        $warehouses = $rawWarehouses->map(function ($w) use ($linksByWh) {
            $links = $linksByWh->get($w->id) ?? collect();
            $branchIds = $links->pluck('branch_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            $hasPrimary = $links->contains(fn ($l) => (bool) $l->is_primary);
            $whType = (string) ($w->type ?? 'storage');

            $role = $hasPrimary
                ? 'pos_primary'
                : (($whType === 'distribution_center' || $branchIds === []) ? 'distribution_center' : 'backroom');

            return [
                'id' => (int) $w->id,
                'name' => (string) $w->name,
                'code' => (string) ($w->code ?? ''),
                'type' => $whType,
                'warehouse_role' => $role,
                'branch_id' => $branchIds[0] ?? null,
                'branch_ids' => $branchIds,
            ];
        })->values()->all();

        return [
            'branches' => $branches,
            'warehouses' => $warehouses,
            'thresholds' => [
                'critical_days' => $criticalDays,
                'warning_days' => $warningDays,
            ],
        ];
    }

    /**
     * Monitoring Batch & Kedaluwarsa terpaginasi dengan SQL KPI Aggregation,
     * isolasi cabang, masking HPP, filter peran lokasi, dan deteksi drift.
     */
    public function monitoring(array $filters = []): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        [$criticalDays, $warningDays] = $this->expiryThresholds();

        $today = Carbon::today();
        $todayStr = $today->toDateString();
        $criticalDate = $today->copy()->addDays($criticalDays)->toDateString();
        $warningDate = $today->copy()->addDays($warningDays)->toDateString();

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min((int) ($filters['per_page'] ?? 20), 100));
        $status = (string) ($filters['status'] ?? 'all');
        $sortParam = (string) ($filters['sort'] ?? 'expiry_date');
        $selectedBranchId = ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;

        $baseQuery = $this->buildBaseMonitoringQuery($merchantId, $accessibleBranchIds, $filters);

        // 1. KPI Summary dalam 1 query SQL agregasi (0 full-table PHP memory load)
        $agg = (clone $baseQuery)
            ->selectRaw('COUNT(*) as total_batches')
            ->selectRaw('SUM(CASE WHEN sb.expiry_date < ? THEN 1 ELSE 0 END) as expired_count', [$todayStr])
            ->selectRaw('SUM(CASE WHEN sb.expiry_date >= ? AND sb.expiry_date <= ? THEN 1 ELSE 0 END) as expiring_30_count', [$todayStr, $criticalDate])
            ->selectRaw('SUM(CASE WHEN sb.expiry_date > ? AND sb.expiry_date <= ? THEN 1 ELSE 0 END) as expiring_90_count', [$criticalDate, $warningDate])
            ->selectRaw('SUM(CASE WHEN sb.expiry_date > ? THEN 1 ELSE 0 END) as safe_count', [$warningDate])
            ->selectRaw('COALESCE(SUM(CASE WHEN sb.expiry_date < ? THEN sb.qty_remaining * COALESCE(sb.unit_cost, 0) ELSE 0 END), 0) as expired_value', [$todayStr])
            ->selectRaw('COALESCE(SUM(CASE WHEN sb.expiry_date >= ? AND sb.expiry_date <= ? THEN sb.qty_remaining * COALESCE(sb.unit_cost, 0) ELSE 0 END), 0) as expiring_30_value', [$todayStr, $criticalDate])
            ->first();

        $summary = [
            'total_batches' => (int) ($agg->total_batches ?? 0),
            'expired_count' => (int) ($agg->expired_count ?? 0),
            'expiring_30_count' => (int) ($agg->expiring_30_count ?? 0),
            'expiring_90_count' => (int) ($agg->expiring_90_count ?? 0),
            'safe_count' => (int) ($agg->safe_count ?? 0),
            'expired_value' => $canViewCost ? number_format((float) ($agg->expired_value ?? 0), 2, '.', '') : null,
            'expiring_30_value' => $canViewCost ? number_format((float) ($agg->expiring_30_value ?? 0), 2, '.', '') : null,
            'can_view_cost' => $canViewCost,
            'critical_days' => $criticalDays,
            'warning_days' => $warningDays,
        ];

        // 2. Daftar terfilter & terpaginasi
        $listQuery = clone $baseQuery;
        match ($status) {
            'expired' => $listQuery->where('sb.expiry_date', '<', $todayStr),
            'expiring_30' => $listQuery->where('sb.expiry_date', '>=', $todayStr)->where('sb.expiry_date', '<=', $criticalDate),
            'expiring_90' => $listQuery->where('sb.expiry_date', '>', $criticalDate)->where('sb.expiry_date', '<=', $warningDate),
            'safe' => $listQuery->where('sb.expiry_date', '>', $warningDate),
            default => null,
        };

        $total = (clone $listQuery)->count();
        $this->applySorting($listQuery, $sortParam, $canViewCost);

        $rawRows = $listQuery
            ->forPage($page, $perPage)
            ->get([
                'sb.id',
                'sb.warehouse_id',
                'w.name as warehouse_name',
                'w.code as warehouse_code',
                'w.type as warehouse_type',
                'sb.product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'base_unit.name as base_unit_name',
                'base_unit.code as base_unit_code',
                'sb.batch_number',
                'sb.expiry_date',
                'sb.qty_received',
                'sb.qty_remaining',
                'sb.unit_cost',
                'sb.source_type',
                'sb.source_id',
                'sb.created_at',
                'sb.notes',
            ]);

        $items = $this->hydrateMonitoringRows(
            $rawRows,
            $merchantId,
            $canViewCost,
            $today,
            $todayStr,
            $criticalDate,
            $warningDate,
            $selectedBranchId,
        );

        return [
            'summary' => $summary,
            'items' => $items,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    /**
     * Detail 1 batch + Lot Traceability (riwayat mutasi batch dari stock_mutation_batches)
     * + perbandingan total saldo batch vs saldo warehouse_stocks (deteksi drift).
     */
    public function getDetail(int $batchId): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        [$criticalDays, $warningDays] = $this->expiryThresholds();

        $today = Carbon::today();
        $todayStr = $today->toDateString();
        $criticalDate = $today->copy()->addDays($criticalDays)->toDateString();
        $warningDate = $today->copy()->addDays($warningDays)->toDateString();

        $row = $this->buildBaseMonitoringQuery($merchantId, $accessibleBranchIds, ['include_empty' => true])
            ->where('sb.id', $batchId)
            ->first([
                'sb.id',
                'sb.warehouse_id',
                'w.name as warehouse_name',
                'w.code as warehouse_code',
                'w.type as warehouse_type',
                'sb.product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'base_unit.name as base_unit_name',
                'base_unit.code as base_unit_code',
                'sb.batch_number',
                'sb.expiry_date',
                'sb.qty_received',
                'sb.qty_remaining',
                'sb.unit_cost',
                'sb.source_type',
                'sb.source_id',
                'sb.created_at',
                'sb.notes',
            ]);

        abort_if(! $row, 404, 'Batch stok tidak ditemukan.');

        $hydrated = $this->hydrateMonitoringRows(
            collect([$row]),
            $merchantId,
            $canViewCost,
            $today,
            $todayStr,
            $criticalDate,
            $warningDate,
            null,
        )[0];

        $mutations = [];
        if ($this->tableExists('stock_mutation_batches') && $this->tableExists('stock_mutations')) {
            $mutations = DB::table('stock_mutation_batches as smb')
                ->join('stock_mutations as sm', 'sm.id', '=', 'smb.stock_mutation_id')
                ->where('smb.merchant_id', $merchantId)
                ->where('smb.stock_batch_id', $batchId)
                ->orderByDesc('sm.mutated_at')
                ->orderByDesc('smb.id')
                ->limit(50)
                ->get([
                    'smb.id',
                    'smb.stock_mutation_id',
                    'smb.quantity as batch_quantity',
                    'sm.mutation_type',
                    'sm.unit_cost',
                    'sm.reference_type',
                    'sm.reference_number',
                    'sm.notes',
                    'sm.mutated_at',
                ])
                ->map(fn ($m) => [
                    'id' => (int) $m->id,
                    'stock_mutation_id' => (int) $m->stock_mutation_id,
                    'mutation_type' => $m->mutation_type,
                    'quantity' => (float) $m->batch_quantity,
                    'unit_cost' => $canViewCost ? (float) $m->unit_cost : null,
                    'reference_type' => $m->reference_type,
                    'reference_number' => $m->reference_number,
                    'notes' => $m->notes,
                    'mutated_at' => $m->mutated_at ? Carbon::parse($m->mutated_at)->toIso8601String() : null,
                ])
                ->values()
                ->all();
        }

        return [
            'batch' => $hydrated,
            'mutations' => $mutations,
        ];
    }

    public function streamExportCsv(array $filters = []): StreamedResponse
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        [$criticalDays, $warningDays] = $this->expiryThresholds();

        $today = Carbon::today();
        $todayStr = $today->toDateString();
        $criticalDate = $today->copy()->addDays($criticalDays)->toDateString();
        $warningDate = $today->copy()->addDays($warningDays)->toDateString();
        $status = (string) ($filters['status'] ?? 'all');
        $sortParam = (string) ($filters['sort'] ?? 'expiry_date');
        $selectedBranchId = ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;

        $query = $this->buildBaseMonitoringQuery($merchantId, $accessibleBranchIds, $filters);
        match ($status) {
            'expired' => $query->where('sb.expiry_date', '<', $todayStr),
            'expiring_30' => $query->where('sb.expiry_date', '>=', $todayStr)->where('sb.expiry_date', '<=', $criticalDate),
            'expiring_90' => $query->where('sb.expiry_date', '>', $criticalDate)->where('sb.expiry_date', '<=', $warningDate),
            'safe' => $query->where('sb.expiry_date', '>', $warningDate),
            default => null,
        };
        $this->applySorting($query, $sortParam, $canViewCost);

        $filename = 'batch-kedaluwarsa-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use (
            $query,
            $merchantId,
            $canViewCost,
            $today,
            $todayStr,
            $criticalDate,
            $warningDate,
            $selectedBranchId,
        ) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");

            $headers = [
                'Produk', 'Varian', 'SKU', 'Gudang', 'Peran Lokasi', 'Cabang',
                'No. Batch', 'Tanggal Kedaluwarsa', 'Sisa Hari', 'Status Kedaluwarsa',
                'Qty Diterima', 'Sisa Qty', 'Satuan',
            ];
            if ($canViewCost) {
                $headers[] = 'HPP Batch';
                $headers[] = 'Nilai Persediaan';
            }
            $headers[] = 'Catatan';
            fputcsv($out, $headers);

            $roleLabels = [
                'pos_primary' => 'Stok Outlet (POS)',
                'backroom' => 'Gudang Cabang',
                'distribution_center' => 'Gudang Pusat (DC)',
            ];
            $statusLabels = [
                'expired' => 'Sudah Expired',
                'expiring_30' => 'Kritis',
                'expiring_90' => 'Peringatan',
                'safe' => 'Aman',
            ];

            $query->select([
                'sb.id',
                'sb.warehouse_id',
                'w.name as warehouse_name',
                'w.code as warehouse_code',
                'w.type as warehouse_type',
                'sb.product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'base_unit.name as base_unit_name',
                'base_unit.code as base_unit_code',
                'sb.batch_number',
                'sb.expiry_date',
                'sb.qty_received',
                'sb.qty_remaining',
                'sb.unit_cost',
                'sb.source_type',
                'sb.source_id',
                'sb.created_at',
                'sb.notes',
            ])->chunk(500, function (Collection $chunk) use (
                $out,
                $merchantId,
                $canViewCost,
                $today,
                $todayStr,
                $criticalDate,
                $warningDate,
                $selectedBranchId,
                $roleLabels,
                $statusLabels,
            ) {
                $items = $this->hydrateMonitoringRows(
                    $chunk,
                    $merchantId,
                    $canViewCost,
                    $today,
                    $todayStr,
                    $criticalDate,
                    $warningDate,
                    $selectedBranchId,
                );

                foreach ($items as $item) {
                    $branchNames = collect($item['branches'])->pluck('name')->implode(', ');
                    if ($branchNames === '') {
                        $branchNames = 'Gudang Pusat / Independen';
                    }

                    $row = [
                        $this->sanitizeCsvCell($item['product_name']),
                        $this->sanitizeCsvCell((string) ($item['variant_name'] ?: 'Default')),
                        $this->sanitizeCsvCell($item['sku']),
                        $this->sanitizeCsvCell($item['warehouse_name']),
                        $roleLabels[$item['warehouse_role']] ?? 'Gudang Cabang',
                        $this->sanitizeCsvCell($branchNames),
                        $this->sanitizeCsvCell($item['batch_number']),
                        $item['expiry_date'],
                        (string) $item['days_until_expiry'],
                        $statusLabels[$item['expiry_status']] ?? $item['expiry_status'],
                        $item['qty_received'],
                        $item['quantity'],
                        $this->sanitizeCsvCell($item['base_unit_code'] ?: $item['base_unit_name']),
                    ];

                    if ($canViewCost) {
                        $row[] = (string) ($item['unit_cost'] ?? '0.0000');
                        $row[] = (string) ($item['stock_value'] ?? '0.00');
                    }

                    $row[] = $this->sanitizeCsvCell((string) ($item['notes'] ?? ''));
                    fputcsv($out, $row);
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    // -------------------------------------------------------
    // Internal Helpers
    // -------------------------------------------------------

    private function buildBaseMonitoringQuery(int $merchantId, ?array $accessibleBranchIds, array $filters): Builder
    {
        $branchId = ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        $warehouseId = ! empty($filters['warehouse_id']) ? (int) $filters['warehouse_id'] : null;
        $warehouseRole = ! empty($filters['warehouse_role']) ? (string) $filters['warehouse_role'] : null;
        $search = trim((string) ($filters['search'] ?? ''));
        $includeEmpty = filter_var($filters['include_empty'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $query = DB::table('stock_batches as sb')
            ->join('warehouses as w', 'w.id', '=', 'sb.warehouse_id')
            ->join('product_variants as pv', 'pv.id', '=', 'sb.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('product_variant_units as base_units', function ($join) use ($merchantId) {
                $join->on('base_units.product_variant_id', '=', 'pv.id')
                    ->where('base_units.merchant_id', '=', $merchantId)
                    ->where('base_units.is_base', '=', true)
                    ->whereNull('base_units.deleted_at');
            })
            ->leftJoin('units as base_unit', 'base_unit.id', '=', 'base_units.unit_id')
            ->where('sb.merchant_id', $merchantId)
            ->where('w.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->whereNull('w.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at');

        if (! $includeEmpty) {
            $query->where('sb.qty_remaining', '>', 0);
        }

        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereExists(function ($sub) use ($merchantId, $accessibleBranchIds) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as ubw')
                        ->join('branches as ub', 'ub.id', '=', 'ubw.branch_id')
                        ->whereColumn('ubw.warehouse_id', 'sb.warehouse_id')
                        ->where('ubw.merchant_id', $merchantId)
                        ->where('ubw.is_active', true)
                        ->where('ub.merchant_id', $merchantId)
                        ->whereNull('ub.deleted_at')
                        ->whereIn('ub.id', $accessibleBranchIds);
                });
            }
        }

        if ($branchId !== null) {
            $query->whereExists(function ($sub) use ($merchantId, $branchId) {
                $sub->selectRaw('1')
                    ->from('branch_warehouses as fbw')
                    ->join('branches as fb', 'fb.id', '=', 'fbw.branch_id')
                    ->whereColumn('fbw.warehouse_id', 'sb.warehouse_id')
                    ->where('fbw.merchant_id', $merchantId)
                    ->where('fbw.is_active', true)
                    ->where('fb.merchant_id', $merchantId)
                    ->whereNull('fb.deleted_at')
                    ->where('fb.id', $branchId);
            });
        }

        if ($warehouseId !== null) {
            $query->where('sb.warehouse_id', $warehouseId);
        }

        if ($warehouseRole === 'pos_primary') {
            $query->whereExists(function ($sub) use ($merchantId) {
                $sub->selectRaw('1')
                    ->from('branch_warehouses as rbw')
                    ->join('branches as rb', 'rb.id', '=', 'rbw.branch_id')
                    ->whereColumn('rbw.warehouse_id', 'sb.warehouse_id')
                    ->where('rbw.merchant_id', $merchantId)
                    ->where('rbw.is_active', true)
                    ->where('rbw.is_primary', true)
                    ->where('rb.merchant_id', $merchantId)
                    ->whereNull('rb.deleted_at');
            });
        } elseif ($warehouseRole === 'backroom') {
            $query->where('w.type', '<>', 'distribution_center')
                ->whereExists(function ($sub) use ($merchantId) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as rbw')
                        ->join('branches as rb', 'rb.id', '=', 'rbw.branch_id')
                        ->whereColumn('rbw.warehouse_id', 'sb.warehouse_id')
                        ->where('rbw.merchant_id', $merchantId)
                        ->where('rbw.is_active', true)
                        ->where('rb.merchant_id', $merchantId)
                        ->whereNull('rb.deleted_at');
                })
                ->whereNotExists(function ($sub) use ($merchantId) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as rbw_p')
                        ->join('branches as rb_p', 'rb_p.id', '=', 'rbw_p.branch_id')
                        ->whereColumn('rbw_p.warehouse_id', 'sb.warehouse_id')
                        ->where('rbw_p.merchant_id', $merchantId)
                        ->where('rbw_p.is_active', true)
                        ->where('rbw_p.is_primary', true)
                        ->where('rb_p.merchant_id', $merchantId)
                        ->whereNull('rb_p.deleted_at');
                });
        } elseif ($warehouseRole === 'distribution_center') {
            $query->where(function ($q) use ($merchantId) {
                $q->where('w.type', 'distribution_center')
                    ->orWhereNotExists(function ($sub) use ($merchantId) {
                        $sub->selectRaw('1')
                            ->from('branch_warehouses as rbw_dc')
                            ->join('branches as rb_dc', 'rb_dc.id', '=', 'rbw_dc.branch_id')
                            ->whereColumn('rbw_dc.warehouse_id', 'sb.warehouse_id')
                            ->where('rbw_dc.merchant_id', $merchantId)
                            ->where('rbw_dc.is_active', true)
                            ->where('rb_dc.merchant_id', $merchantId)
                            ->whereNull('rb_dc.deleted_at');
                    });
            })->whereNotExists(function ($sub) use ($merchantId) {
                $sub->selectRaw('1')
                    ->from('branch_warehouses as rbw_p2')
                    ->join('branches as rb_p2', 'rb_p2.id', '=', 'rbw_p2.branch_id')
                    ->whereColumn('rbw_p2.warehouse_id', 'sb.warehouse_id')
                    ->where('rbw_p2.merchant_id', $merchantId)
                    ->where('rbw_p2.is_active', true)
                    ->where('rbw_p2.is_primary', true)
                    ->where('rb_p2.merchant_id', $merchantId)
                    ->whereNull('rb_p2.deleted_at');
            });
        }

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $keyword = '%'.$escaped.'%';
            $operator = DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $grammar = $query->getGrammar();

            $query->where(function ($q) use ($keyword, $operator, $grammar, $merchantId) {
                foreach (['sb.batch_number', 'p.name', 'pv.name', 'pv.sku', 'w.name'] as $column) {
                    $wrapped = $grammar->wrap($column);
                    $q->orWhereRaw("{$wrapped} {$operator} ? ESCAPE '\\'", [$keyword]);
                }

                $q->orWhereExists(function ($sub) use ($merchantId, $keyword, $operator, $grammar) {
                    $barcodeCol = $grammar->wrap('search_pvu.barcode');
                    $sub->selectRaw('1')
                        ->from('product_variant_units as search_pvu')
                        ->whereColumn('search_pvu.product_variant_id', 'pv.id')
                        ->where('search_pvu.merchant_id', $merchantId)
                        ->whereNull('search_pvu.deleted_at')
                        ->whereNotNull('search_pvu.barcode')
                        ->whereRaw("{$barcodeCol} {$operator} ? ESCAPE '\\'", [$keyword]);
                });
            });
        }

        return $query;
    }

    private function applySorting(Builder $query, string $sortParam, bool $canViewCost): void
    {
        $descending = str_starts_with($sortParam, '-');
        $key = ltrim($sortParam, '-');
        $dir = $descending ? 'desc' : 'asc';

        match ($key) {
            'product_name' => $query->orderBy('p.name', $dir),
            'qty_remaining' => $query->orderBy('sb.qty_remaining', $dir),
            'stock_value' => $canViewCost
                ? $query->orderByRaw("(sb.qty_remaining * COALESCE(sb.unit_cost, 0)) {$dir}")
                : $query->orderBy('sb.expiry_date', 'asc'),
            default => $query->orderBy('sb.expiry_date', $dir),
        };

        $query->orderBy('sb.id', 'asc');
    }

    /**
     * Batch hydration (0 N+1): branches, warehouse_role, dan perbandingan drift terhadap warehouse_stocks.
     *
     * @return list<array<string,mixed>>
     */
    private function hydrateMonitoringRows(
        Collection $rawRows,
        int $merchantId,
        bool $canViewCost,
        Carbon $today,
        string $todayStr,
        string $criticalDate,
        string $warningDate,
        ?int $selectedBranchId,
    ): array {
        if ($rawRows->isEmpty()) {
            return [];
        }

        $warehouseIds = $rawRows->pluck('warehouse_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $variantIds = $rawRows->pluck('product_variant_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        // 1. Affiliated branches (1 batch query)
        $branchesByWh = DB::table('branch_warehouses as bw')
            ->join('branches as b', 'b.id', '=', 'bw.branch_id')
            ->where('bw.merchant_id', $merchantId)
            ->where('bw.is_active', true)
            ->where('b.merchant_id', $merchantId)
            ->whereNull('b.deleted_at')
            ->whereIn('bw.warehouse_id', $warehouseIds)
            ->orderByDesc('bw.is_primary')
            ->orderBy('b.name')
            ->get(['bw.warehouse_id', 'b.id', 'b.name', 'b.code', 'bw.is_primary'])
            ->groupBy('warehouse_id');

        // 2. Saldo warehouse_stocks saat ini untuk deteksi drift (1 batch query)
        $onHandMap = [];
        if ($this->tableExists('warehouse_stocks')) {
            $wsRows = DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->whereIn('warehouse_id', $warehouseIds)
                ->whereIn('product_variant_id', $variantIds)
                ->get(['warehouse_id', 'product_variant_id', 'quantity']);
            foreach ($wsRows as $ws) {
                $onHandMap["{$ws->warehouse_id}:{$ws->product_variant_id}"] = (float) $ws->quantity;
            }
        }

        // 3. Total saldo seluruh batch aktif per (warehouse, variant) untuk deteksi drift (1 batch query)
        $batchSumMap = [];
        $sumRows = DB::table('stock_batches')
            ->where('merchant_id', $merchantId)
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereIn('product_variant_id', $variantIds)
            ->where('qty_remaining', '>', 0)
            ->groupBy('warehouse_id', 'product_variant_id')
            ->select(['warehouse_id', 'product_variant_id', DB::raw('SUM(qty_remaining) as total_qty')])
            ->get();
        foreach ($sumRows as $sr) {
            $batchSumMap["{$sr->warehouse_id}:{$sr->product_variant_id}"] = (float) $sr->total_qty;
        }

        return $rawRows->map(function ($r) use (
            $branchesByWh,
            $onHandMap,
            $batchSumMap,
            $canViewCost,
            $today,
            $todayStr,
            $criticalDate,
            $warningDate,
            $selectedBranchId,
        ) {
            $whId = (int) $r->warehouse_id;
            $varId = (int) $r->product_variant_id;
            $pairKey = "{$whId}:{$varId}";

            $whBranches = ($branchesByWh->get($whId) ?? collect())
                ->map(fn ($b) => [
                    'id' => (int) $b->id,
                    'name' => (string) $b->name,
                    'code' => (string) ($b->code ?? ''),
                    'is_primary' => (bool) $b->is_primary,
                ])
                ->values()
                ->all();

            $isPrimary = false;
            if ($selectedBranchId !== null) {
                foreach ($whBranches as $b) {
                    if ($b['id'] === $selectedBranchId && $b['is_primary']) {
                        $isPrimary = true;
                        break;
                    }
                }
            } else {
                foreach ($whBranches as $b) {
                    if ($b['is_primary']) {
                        $isPrimary = true;
                        break;
                    }
                }
            }

            $whType = (string) ($r->warehouse_type ?? 'storage');
            $role = $isPrimary
                ? 'pos_primary'
                : (($whType === 'distribution_center' || $whBranches === []) ? 'distribution_center' : 'backroom');

            $expiryDateStr = Carbon::parse($r->expiry_date)->toDateString();
            $daysLeft = (int) $today->diffInDays(Carbon::parse($expiryDateStr)->startOfDay(), false);
            $expiryStatus = match (true) {
                $expiryDateStr < $todayStr => 'expired',
                $expiryDateStr <= $criticalDate => 'expiring_30',
                $expiryDateStr <= $warningDate => 'expiring_90',
                default => 'safe',
            };

            $onHand = $onHandMap[$pairKey] ?? 0.0;
            $batchTotal = $batchSumMap[$pairKey] ?? 0.0;
            $hasDrift = abs($batchTotal - $onHand) > 0.0001;

            return [
                'id' => (int) $r->id,
                'warehouse_id' => $whId,
                'warehouse_name' => (string) $r->warehouse_name,
                'warehouse_code' => $r->warehouse_code,
                'warehouse_role' => $role,
                'branches' => $whBranches,
                'product_id' => (int) $r->product_id,
                'product_variant_id' => $varId,
                'product_name' => (string) $r->product_name,
                'variant_name' => $r->variant_name,
                'sku' => (string) $r->sku,
                'base_unit_name' => (string) ($r->base_unit_name ?? ''),
                'base_unit_code' => (string) ($r->base_unit_code ?? ''),
                'batch_number' => (string) ($r->batch_number ?? '—'),
                'expiry_date' => $expiryDateStr,
                'days_until_expiry' => $daysLeft,
                'expiry_status' => $expiryStatus,
                'qty_received' => (string) $r->qty_received,
                'quantity' => (string) $r->qty_remaining,
                'can_view_cost' => $canViewCost,
                'unit_cost' => $canViewCost ? (string) ($r->unit_cost ?? '0.0000') : null,
                'stock_value' => $canViewCost ? bcmul((string) $r->qty_remaining, (string) ($r->unit_cost ?? 0), 2) : null,
                'warehouse_on_hand' => round($onHand, 4),
                'variant_batches_total' => round($batchTotal, 4),
                'has_drift' => $hasDrift,
                'received_at' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null,
                'notes' => $r->notes,
            ];
        })->values()->all();
    }

    private function recordMutationBatchLink(int $merchantId, ?int $stockMutationId, int $stockBatchId, string $signedQuantity): void
    {
        if ($stockMutationId === null || $stockMutationId <= 0 || ! $this->tableExists('stock_mutation_batches')) {
            return;
        }

        DB::table('stock_mutation_batches')->insert([
            'merchant_id' => $merchantId,
            'stock_mutation_id' => $stockMutationId,
            'stock_batch_id' => $stockBatchId,
            'quantity' => $signedQuantity,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function nextWriteOffNumber(int $merchantId): string
    {
        DB::table('merchants')->where('id', $merchantId)->lockForUpdate()->first();
        $prefix = 'WOF-'.now()->format('Ymd').'-';
        $previous = DB::table('stock_expiry_writeoffs')
            ->where('merchant_id', $merchantId)
            ->where('reference_no', 'like', $prefix.'%')
            ->orderByDesc('reference_no')
            ->value('reference_no');

        $seq = $previous && preg_match('/-(\d+)$/', $previous, $matches)
            ? ((int) $matches[1]) + 1
            : 1;

        return $prefix.str_pad((string) $seq, 6, '0', STR_PAD_LEFT);
    }

    /** @return array{0:int,1:int} */
    private function expiryThresholds(): array
    {
        $metadata = MerchantContext::get()?->metadata ?? [];
        $critical = max(1, (int) data_get($metadata, 'inventory.expiry_critical_days', 30));
        $warning = max($critical, (int) data_get($metadata, 'inventory.expiry_warning_days', 90));

        return [$critical, $warning];
    }

    private function blocksExpiredSale(): bool
    {
        $metadata = MerchantContext::get()?->metadata ?? [];

        return (bool) data_get($metadata, 'inventory.block_expired_sale', false);
    }

    private function requireMerchant(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return (int) $merchantId;
    }

    public function canViewCost(?Authenticatable $user = null): bool
    {
        $user ??= auth('merchant')->user();
        if (! $user) {
            return false;
        }
        try {
            if (method_exists($user, 'hasRole') && $user->hasRole('owner')) {
                return true;
            }
            if (method_exists($user, 'can') && $user->can('inventory.report')) {
                return true;
            }
        } catch (QueryException) {
            return false;
        }

        return false;
    }

    private function accessibleBranchIds(int $merchantId, ?Authenticatable $user = null): ?array
    {
        $user ??= auth('merchant')->user();
        if (! $user) {
            return null;
        }
        if ((bool) ($user->is_all_branches ?? false)) {
            return null;
        }
        try {
            if (method_exists($user, 'hasRole') && $user->hasRole('owner')) {
                return null;
            }
        } catch (QueryException) {
            // Abaikan bila tabel Spatie roles tidak tersedia pada schema test parsial.
        }
        if (! $this->tableExists('user_branches')) {
            return [];
        }

        return DB::table('user_branches')
            ->where('merchant_id', $merchantId)
            ->where('user_id', $user->getAuthIdentifier())
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function assertCanAccessWarehouse(int $merchantId, int $warehouseId): void
    {
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        if ($accessibleBranchIds === null) {
            return;
        }
        if ($accessibleBranchIds === []) {
            abort(403, 'Anda tidak memiliki akses ke gudang ini.');
        }

        $allowed = DB::table('branch_warehouses as bw')
            ->join('branches as b', 'b.id', '=', 'bw.branch_id')
            ->where('bw.merchant_id', $merchantId)
            ->where('bw.warehouse_id', $warehouseId)
            ->where('bw.is_active', true)
            ->where('b.merchant_id', $merchantId)
            ->whereNull('b.deleted_at')
            ->whereIn('b.id', $accessibleBranchIds)
            ->exists();

        abort_unless($allowed, 403, 'Anda tidak memiliki akses ke gudang ini.');
    }

    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'pgsql') {
            return true;
        }

        return Schema::hasTable($table);
    }

    private function sanitizeCsvCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
