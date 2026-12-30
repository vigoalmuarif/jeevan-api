<?php

declare(strict_types=1);

namespace Modules\Product\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Models\ProductVariantUnit;

class ProductVariantUnitService
{
    public function create(int $variantId, array $data): ProductVariantUnit
    {
        $merchantId = $this->merchantId();
        $variant = ProductVariant::query()->where('merchant_id', $merchantId)->findOrFail($variantId);
        $product = Product::query()->where('merchant_id', $merchantId)->findOrFail($variant->product_id);
        $validUnit = DB::table('units')->where('id', $data['unit_id'])->where('is_active', true)->whereNull('deleted_at')
            ->where(fn ($query) => $query->whereNull('merchant_id')->orWhere('merchant_id', $merchantId))->exists();
        if (! $validUnit) {
            throw ValidationException::withMessages(['unit_id' => 'Satuan tidak aktif atau bukan milik merchant ini.']);
        }

        return DB::transaction(function () use ($merchantId, $variant, $product, $data) {
            $product = Product::query()->where('merchant_id', $merchantId)->lockForUpdate()->findOrFail($product->id);
            $conversion = $product->unitConversions()->where('unit_id', $data['unit_id'])->first();
            if ($conversion?->is_base) {
                throw ValidationException::withMessages(['unit_id' => 'Satuan dasar sudah terdaftar pada produk.']);
            }

            if ($conversion) {
                throw ValidationException::withMessages(['unit_id' => 'Satuan tersebut sudah terdaftar pada produk ini.']);
            }

            $conversion = $product->unitConversions()->create([
                'merchant_id' => $merchantId,
                'unit_id' => $data['unit_id'],
                'conversion_value' => $data['conversion_value'],
                'is_base' => false,
            ]);
            $variants = $product->variants()->get(['id']);
            $variantIds = $variants->pluck('id')->all();

            $variantPricesById = collect();
            $incomingBarcodes = [];
            if (! empty($data['variant_prices']) && is_array($data['variant_prices'])) {
                $validVariantIdSet = array_flip($variantIds);
                foreach ($data['variant_prices'] as $idx => $entry) {
                    $entryVariantId = (int) ($entry['variant_id'] ?? 0);
                    if (! isset($validVariantIdSet[$entryVariantId])) {
                        throw ValidationException::withMessages([
                            "variant_prices.{$idx}.variant_id" => 'Varian tidak ditemukan pada produk ini.',
                        ]);
                    }
                    $barcode = isset($entry['barcode']) ? trim((string) $entry['barcode']) : '';
                    $barcode = $barcode === '' ? null : $barcode;
                    if ($barcode !== null) {
                        if (isset($incomingBarcodes[$barcode])) {
                            throw ValidationException::withMessages([
                                "variant_prices.{$idx}.barcode" => 'Barcode tidak boleh duplikat antar varian.',
                            ]);
                        }
                        $incomingBarcodes[$barcode] = $idx;
                    }
                    $variantPricesById->put($entryVariantId, [
                        'cost' => $entry['cost'] ?? 0,
                        'default_price' => $entry['default_price'] ?? 0,
                        'barcode' => $barcode,
                    ]);
                }

                if ($incomingBarcodes !== []) {
                    $existingActiveBarcodes = ProductVariantUnit::query()
                        ->where('merchant_id', $merchantId)
                        ->whereIn('barcode', array_keys($incomingBarcodes))
                        ->pluck('barcode')
                        ->all();

                    foreach ($existingActiveBarcodes as $usedBarcode) {
                        $idx = $incomingBarcodes[$usedBarcode];
                        throw ValidationException::withMessages([
                            "variant_prices.{$idx}.barcode" => 'Barcode sudah digunakan pada satuan produk lain.',
                        ]);
                    }
                }
            }

            $existingByVariant = $variantIds === []
                ? collect()
                : ProductVariantUnit::withTrashed()
                    ->where('merchant_id', $merchantId)
                    ->whereIn('product_variant_id', $variantIds)
                    ->where('unit_id', $conversion->unit_id)
                    ->get()
                    ->keyBy('product_variant_id');

            foreach ($existingByVariant as $existing) {
                if (! $existing->trashed()) {
                    throw ValidationException::withMessages(['unit_id' => 'Satuan ini sudah terdapat pada salah satu varian produk.']);
                }
            }

            $siblingBarcodes = $existingByVariant
                ->reject(fn ($existing): bool => (int) $existing->product_variant_id === (int) $variant->id || $existing->barcode === null || $variantPricesById->has((int) $existing->product_variant_id))
                ->pluck('barcode')
                ->unique()
                ->values()
                ->all();

            $collidingBarcodes = $siblingBarcodes === []
                ? []
                : ProductVariantUnit::query()
                    ->where('merchant_id', $merchantId)
                    ->whereIn('barcode', $siblingBarcodes)
                    ->pluck('barcode')
                    ->flip()
                    ->all();

            $targetUnit = null;
            $now = now();
            $rowsToInsert = [];

            foreach ($variants as $productVariant) {
                $existing = $existingByVariant->get($productVariant->id);
                $isTarget = (int) $productVariant->id === (int) $variant->id;
                $customEntry = $variantPricesById->get((int) $productVariant->id);

                $siblingBarcode = $existing?->barcode;
                if ($existing && ! $isTarget && $siblingBarcode !== null && (isset($collidingBarcodes[$siblingBarcode]) || isset($incomingBarcodes[$siblingBarcode]))) {
                    $siblingBarcode = null;
                }

                if ($customEntry !== null) {
                    $resolvedBarcode = $customEntry['barcode'];
                    $resolvedCost = $customEntry['cost'];
                    $resolvedPrice = $customEntry['default_price'];
                } else {
                    $resolvedBarcode = $isTarget ? ($data['barcode'] ?? null) : $siblingBarcode;
                    $resolvedCost = $isTarget ? ($data['cost'] ?? 0) : ($existing?->cost ?? 0);
                    $resolvedPrice = $isTarget ? ($data['default_price'] ?? 0) : ($existing?->default_price ?? 0);
                }

                $attributes = [
                    'merchant_id' => $merchantId,
                    'conversion_value' => $conversion->conversion_value,
                    'is_base' => false,
                    'is_active' => true,
                    'barcode' => $resolvedBarcode,
                    'cost' => $resolvedCost,
                    'default_price' => $resolvedPrice,
                ];

                if ($existing) {
                    $existing->fill($attributes);
                    $existing->restore();
                    $existing->save();
                    if ($isTarget) {
                        $targetUnit = $existing->refresh();
                    }
                } elseif ($isTarget) {
                    $targetUnit = $productVariant->units()->create([
                        ...$attributes,
                        'unit_id' => $conversion->unit_id,
                    ]);
                } else {
                    $rowsToInsert[] = [
                        ...$attributes,
                        'product_variant_id' => $productVariant->id,
                        'unit_id' => $conversion->unit_id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            if ($rowsToInsert !== []) {
                DB::table('product_variant_units')->insert($rowsToInsert);
            }

            return $targetUnit ?? throw new \LogicException('Varian tujuan tidak ditemukan pada produk.');
        });
    }

    public function update(int $id, array $data): ProductVariantUnit
    {
        $merchantId = $this->merchantId();

        return DB::transaction(function () use ($id, $data, $merchantId) {
            $unit = ProductVariantUnit::query()->where('merchant_id', $merchantId)->findOrFail($id);
            $variant = ProductVariant::query()->where('merchant_id', $merchantId)->findOrFail($unit->product_variant_id);
            $product = Product::query()->where('merchant_id', $merchantId)->lockForUpdate()->findOrFail($variant->product_id);
            $conversion = $product->unitConversions()->where('unit_id', $unit->unit_id)->firstOrFail();

            if ($conversion->is_base && isset($data['conversion_value']) && (float) $data['conversion_value'] !== 1.0) {
                throw ValidationException::withMessages(['conversion_value' => 'Konversi satuan dasar harus tetap 1.']);
            }

            if (array_key_exists('conversion_value', $data)) {
                $variantIds = $product->variants()->pluck('id')->all();
                $isConversionChanged = abs((float) $data['conversion_value'] - (float) $conversion->conversion_value) > 0.000001;

                $conversionLockReason = $isConversionChanged
                    ? $this->resolveConversionLockReason($merchantId, $variantIds)
                    : null;

                if ($conversionLockReason !== null) {
                    throw ValidationException::withMessages([
                        'conversion_value' => $conversionLockReason,
                    ]);
                }

                if ($isConversionChanged) {
                    $conversion->conversion_value = $data['conversion_value'];
                    $conversion->save();
                    ProductVariantUnit::query()
                        ->where('merchant_id', $merchantId)
                        ->whereIn('product_variant_id', $variantIds)
                        ->where('unit_id', $unit->unit_id)
                        ->update(['conversion_value' => $data['conversion_value']]);
                }
            }

            $unit->fill(array_intersect_key($data, array_flip(['barcode', 'cost', 'default_price', 'is_active'])))->save();

            return $unit->refresh();
        });
    }

    public function delete(int $id): void
    {
        $merchantId = $this->merchantId();
        DB::transaction(function () use ($id, $merchantId) {
            $unit = ProductVariantUnit::query()->where('merchant_id', $merchantId)->findOrFail($id);
            $variant = ProductVariant::query()->where('merchant_id', $merchantId)->findOrFail($unit->product_variant_id);
            $product = Product::query()->where('merchant_id', $merchantId)->lockForUpdate()->findOrFail($variant->product_id);
            $conversion = $product->unitConversions()->where('unit_id', $unit->unit_id)->firstOrFail();
            if ($conversion->is_base) {
                throw ValidationException::withMessages(['unit' => 'Satuan dasar tidak dapat dihapus.']);
            }

            $variantIds = $product->variants()->pluck('id')->all();
            $targetUnitIds = $variantIds === []
                ? []
                : ProductVariantUnit::query()
                    ->where('merchant_id', $merchantId)
                    ->whereIn('product_variant_id', $variantIds)
                    ->where('unit_id', $unit->unit_id)
                    ->pluck('id')
                    ->all();

            if ($targetUnitIds !== []) {
                if ($this->hasTable('product_recipe_items') && DB::table('product_recipe_items')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('ingredient_variant_unit_id', $targetUnitIds)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'unit' => 'Satuan tidak dapat dihapus karena masih digunakan sebagai bahan pada resep produk.',
                    ]);
                }

                if ($this->hasTable('modifier_option_recipes') && DB::table('modifier_option_recipes')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('ingredient_variant_unit_id', $targetUnitIds)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'unit' => 'Satuan tidak dapat dihapus karena masih digunakan pada resep opsi modifier.',
                    ]);
                }
            }

            $conversion->delete();
            if ($variantIds !== []) {
                ProductVariantUnit::query()
                    ->where('merchant_id', $merchantId)
                    ->whereIn('product_variant_id', $variantIds)
                    ->where('unit_id', $unit->unit_id)
                    ->delete();
            }
        });
    }

    /**
     * Cek apakah rasio konversi satuan produk masih boleh diubah.
     * Terkunci otomatis bila produk/varian sudah memiliki riwayat mutasi stok atau transaksi.
     *
     * @param  array<int, int>  $variantIds
     */
    public function resolveConversionLockReason(int $merchantId, array $variantIds): ?string
    {
        if ($variantIds === []) {
            return null;
        }

        if ($this->hasTable('stock_mutations') && DB::table('stock_mutations')
            ->where('merchant_id', $merchantId)
            ->whereIn('product_variant_id', $variantIds)
            ->exists()) {
            return 'Rasio konversi satuan tidak dapat diubah karena produk sudah memiliki riwayat mutasi stok. Tambahkan satuan baru jika diperlukan.';
        }

        if ($this->hasTable('sales_transaction_items') && DB::table('sales_transaction_items')
            ->where('merchant_id', $merchantId)
            ->whereIn('product_variant_id', $variantIds)
            ->exists()) {
            return 'Rasio konversi satuan tidak dapat diubah karena produk sudah tercatat pada transaksi penjualan. Tambahkan satuan baru jika diperlukan.';
        }

        foreach (['purchase_order_items', 'goods_receipt_items', 'purchase_request_items'] as $purchaseTable) {
            if ($this->hasTable($purchaseTable) && DB::table($purchaseTable)
                ->where('merchant_id', $merchantId)
                ->whereIn('product_variant_id', $variantIds)
                ->exists()) {
                return 'Rasio konversi satuan tidak dapat diubah karena produk sudah tercatat pada dokumen pembelian. Tambahkan satuan baru jika diperlukan.';
            }
        }

        foreach (['stock_adjustment_items', 'stock_transfer_items', 'stock_opname_items', 'stock_request_items'] as $invTable) {
            if ($this->hasTable($invTable) && DB::table($invTable)
                ->where('merchant_id', $merchantId)
                ->whereIn('product_variant_id', $variantIds)
                ->exists()) {
                return 'Rasio konversi satuan tidak dapat diubah karena produk sudah tercatat pada dokumen inventori. Tambahkan satuan baru jika diperlukan.';
            }
        }

        return null;
    }

    private function hasTable(string $table): bool
    {
        return ! app()->runningUnitTests() || Schema::hasTable($table);
    }

    private function merchantId(): int
    {
        abort_unless(MerchantContext::check(), 403, 'Merchant context is required.');

        return (int) MerchantContext::id();
    }
}
