<?php

declare(strict_types=1);

namespace Modules\Sales\Services\Pricing;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Sales\Enums\PromotionType;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Enums\SalesOrderType;
use Modules\Sales\Enums\TransactionDiscountSource;
use Modules\Sales\Enums\VoucherCodeStatus;
use Modules\Sales\Enums\VoucherCodeType;
use Modules\Sales\Enums\VoucherRedemptionStatus;
use Modules\Sales\Models\Promotion;
use Modules\Sales\Models\PromotionTarget;
use Modules\Sales\Models\Voucher;
use Modules\Sales\Models\VoucherCode;

/**
 * Mesin validasi & kalkulasi Voucher / Kupon (Fase 3).
 * Mendukung Kode Umum (public_single) & Kode Unik Massal (unique_batch),
 * memakai ulang cakupan (promotion_scopes) & target produk/kategori/brand (promotion_targets) dari Fase 2.
 */
class VoucherRuleEvaluator
{
    /**
     * Resolusi & validasi kelayakan kode voucher (status, periode, scope, kuota, batas pelanggan).
     *
     * @return array{
     *   valid: bool,
     *   code: string,
     *   message: ?string,
     *   voucher: ?Voucher,
     *   voucher_code: ?VoucherCode,
     *   promotion: ?Promotion,
     *   allow_promo_stacking: bool,
     * }
     */
    public function resolveVoucher(
        int $merchantId,
        string $rawCode,
        int $branchId,
        SalesOrderType $orderType,
        ?int $priceListId,
        ?int $customerId,
        ?Carbon $evaluatedAt = null,
    ): array {
        $code = strtoupper(trim($rawCode));
        if ($code === '') {
            return $this->invalid($code, 'Kode voucher tidak boleh kosong.');
        }

        if (! Schema::hasTable('vouchers')) {
            return $this->invalid($code, 'Fitur voucher belum tersedia.');
        }

        $voucher = Voucher::query()
            ->where('merchant_id', $merchantId)
            ->where('code_type', VoucherCodeType::PublicSingle->value)
            ->whereRaw('UPPER(COALESCE(public_code, \'\')) = ?', [$code])
            ->with(['promotion.scopes', 'promotion.targets'])
            ->first();

        $voucherCodeModel = null;

        if (! $voucher && Schema::hasTable('voucher_codes')) {
            $voucherCodeModel = VoucherCode::query()
                ->where('merchant_id', $merchantId)
                ->whereRaw('UPPER(code) = ?', [$code])
                ->with(['voucher.promotion.scopes', 'voucher.promotion.targets'])
                ->first();

            $voucher = $voucherCodeModel?->voucher;
        }

        if (! $voucher || ! $voucher->promotion) {
            return $this->invalid($code, "Kode voucher '{$code}' tidak ditemukan.");
        }

        if (! $voucher->is_active || ! $voucher->promotion->is_active) {
            return $this->invalid($code, "Voucher '{$voucher->name}' sedang tidak aktif.", $voucher, $voucherCodeModel);
        }

        if ($voucherCodeModel !== null) {
            if ($voucherCodeModel->status === VoucherCodeStatus::Redeemed) {
                return $this->invalid($code, "Kode voucher '{$code}' sudah pernah digunakan.", $voucher, $voucherCodeModel);
            }
            if ($voucherCodeModel->status === VoucherCodeStatus::Voided) {
                return $this->invalid($code, "Kode voucher '{$code}' sudah dinonaktifkan.", $voucher, $voucherCodeModel);
            }
        }

        $nowUtc = ($evaluatedAt ?? now())->copy()->utc();
        if ($voucher->starts_at !== null && $nowUtc->lt($voucher->starts_at)) {
            return $this->invalid($code, "Voucher '{$voucher->name}' belum mulai berlaku.", $voucher, $voucherCodeModel);
        }
        if ($voucher->ends_at !== null && $nowUtc->gt($voucher->ends_at)) {
            return $this->invalid($code, "Masa berlaku voucher '{$voucher->name}' sudah berakhir.", $voucher, $voucherCodeModel);
        }

        $scopeError = $this->validateScopes($voucher->promotion, $voucher->name, $branchId, $orderType, $priceListId);
        if ($scopeError !== null) {
            return $this->invalid($code, $scopeError, $voucher, $voucherCodeModel);
        }

        if ($voucher->total_quota !== null && (int) $voucher->used_count >= (int) $voucher->total_quota) {
            return $this->invalid($code, "Kuota voucher '{$voucher->name}' sudah habis.", $voucher, $voucherCodeModel);
        }

        if ($voucher->per_customer_limit !== null) {
            if ($customerId === null) {
                return $this->invalid(
                    $code,
                    "Pilih pelanggan terlebih dahulu untuk memakai voucher '{$voucher->name}'.",
                    $voucher,
                    $voucherCodeModel,
                );
            }

            if (Schema::hasTable('voucher_redemptions')) {
                $usedByCustomer = DB::table('voucher_redemptions')
                    ->where('merchant_id', $merchantId)
                    ->where('voucher_id', $voucher->id)
                    ->where('customer_id', $customerId)
                    ->where('status', VoucherRedemptionStatus::Redeemed->value)
                    ->count();

                if ($usedByCustomer >= (int) $voucher->per_customer_limit) {
                    return $this->invalid(
                        $code,
                        "Pelanggan ini sudah mencapai batas pemakaian voucher '{$voucher->name}'.",
                        $voucher,
                        $voucherCodeModel,
                    );
                }
            }
        }

        return [
            'valid' => true,
            'code' => $code,
            'message' => null,
            'voucher' => $voucher,
            'voucher_code' => $voucherCodeModel,
            'promotion' => $voucher->promotion,
            'allow_promo_stacking' => (bool) $voucher->allow_promo_stacking,
        ];
    }

    /**
     * Pastikan map kategori & brand produk terisi (ZERO N+1) bila promo otomatis sedang kosong.
     *
     * @param  array<int, int>  $productIds
     * @param  array<int, array<int, int>>  $existingCategories
     * @param  array<int, ?int>  $existingBrands
     * @return array{product_categories: array<int, array<int, int>>, product_brands: array<int, ?int>}
     */
    public function ensureProductTaxonomy(
        int $merchantId,
        array $productIds,
        array $existingCategories,
        array $existingBrands,
    ): array {
        if (! empty($existingCategories) || ! empty($existingBrands)) {
            return [
                'product_categories' => $existingCategories,
                'product_brands' => $existingBrands,
            ];
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $productIds), fn (int $id) => $id > 0)));
        if (empty($cleanIds)) {
            return ['product_categories' => [], 'product_brands' => []];
        }

        $productCategories = [];
        $productBrands = [];

        if (Schema::hasTable('product_categories')) {
            $catRows = DB::table('product_categories')
                ->whereIn('product_id', $cleanIds)
                ->get(['product_id', 'category_id']);
            foreach ($catRows as $row) {
                $productCategories[(int) $row->product_id][] = (int) $row->category_id;
            }
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'brand_id')) {
            $brandRows = DB::table('products')
                ->where('merchant_id', $merchantId)
                ->whereIn('id', $cleanIds)
                ->get(['id', 'brand_id']);
            foreach ($brandRows as $row) {
                $productBrands[(int) $row->id] = $row->brand_id !== null ? (int) $row->brand_id : null;
            }
        }

        return [
            'product_categories' => $productCategories,
            'product_brands' => $productBrands,
        ];
    }

    /**
     * Evaluasi voucher tipe item_discount pada baris keranjang.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, float>  $remainingByLine
     * @param  array<int, array<int, int>>  $productCategories
     * @param  array<int, ?int>  $productBrands
     * @return array{
     *   total_amount: float,
     *   line_amounts: array<int, float>,
     *   applied_discounts: array<int, array<string, mixed>>,
     *   error: ?string,
     * }
     */
    public function evaluateItemVoucher(
        Voucher $voucher,
        ?VoucherCode $voucherCode,
        string $code,
        array $lines,
        array $remainingByLine,
        array $productCategories,
        array $productBrands,
    ): array {
        $promo = $voucher->promotion;
        if (! $promo || $promo->promo_type !== PromotionType::ItemDiscount) {
            return ['total_amount' => 0.0, 'line_amounts' => [], 'applied_discounts' => [], 'error' => null];
        }

        $targets = $promo->targets->where('role', 'buy_condition')->values();
        $discType = $promo->discount_type?->value ?? SalesDiscountType::Percentage->value;
        $discValue = round((float) $promo->discount_value, 2);
        $maxCap = $promo->max_discount_amount !== null ? (float) $promo->max_discount_amount : null;

        $lineAmounts = [];
        $matchedAny = false;

        foreach ($lines as $idx => $line) {
            if (! $this->lineMatchesTargets($line, $targets, $productCategories, $productBrands)) {
                continue;
            }
            $matchedAny = true;

            $rem = $remainingByLine[$idx] ?? 0.0;
            if ($rem <= 0.0) {
                continue;
            }

            if ($discType === SalesDiscountType::Fixed->value) {
                $raw = round(min($rem, $discValue * (float) $line['quantity']), 2);
            } else {
                $raw = round(min($rem, $rem * (min($discValue, 100.0) / 100)), 2);
            }

            if ($raw > 0.0) {
                $lineAmounts[$idx] = $raw;
            }
        }

        if (! $matchedAny) {
            return [
                'total_amount' => 0.0,
                'line_amounts' => [],
                'applied_discounts' => [],
                'error' => "Belum ada produk di keranjang yang cocok untuk voucher '{$voucher->name}'.",
            ];
        }

        $total = round(array_sum($lineAmounts), 2);
        if ($total <= 0.0) {
            return [
                'total_amount' => 0.0,
                'line_amounts' => [],
                'applied_discounts' => [],
                'error' => "Voucher '{$voucher->name}' tidak dapat memotong nilai tersisa pada keranjang.",
            ];
        }

        if ($maxCap !== null && $maxCap > 0.0 && $total > $maxCap) {
            $lineAmounts = $this->capAmountsProportionally($lineAmounts, $maxCap);
            $total = round(array_sum($lineAmounts), 2);
        }

        $applied = [];
        foreach ($lineAmounts as $idx => $amt) {
            if ($amt <= 0.0) {
                continue;
            }
            $applied[] = [
                'line_index' => (int) $lines[$idx]['line_index'],
                'source_type' => TransactionDiscountSource::Voucher->value,
                'source_id' => (int) $voucher->id,
                'source_code' => $code,
                'name' => (string) $voucher->name,
                'scope' => 'item',
                'discount_type' => $discType,
                'discount_value' => $discValue,
                'discount_amount' => $amt,
                'metadata' => [
                    'voucher_id' => (int) $voucher->id,
                    'voucher_code_id' => $voucherCode?->id,
                    'code_type' => $voucher->code_type->value,
                    'promo_type' => $promo->promo_type->value,
                    'product_name' => (string) $lines[$idx]['product_name'],
                ],
            ];
        }

        return [
            'total_amount' => $total,
            'line_amounts' => $lineAmounts,
            'applied_discounts' => $applied,
            'error' => null,
        ];
    }

    /**
     * Evaluasi voucher tipe order_discount pada tingkat nota.
     *
     * @return array{
     *   order_discount_amount: float,
     *   applied_discounts: array<int, array<string, mixed>>,
     *   error: ?string,
     * }
     */
    public function evaluateOrderVoucher(
        Voucher $voucher,
        ?VoucherCode $voucherCode,
        string $code,
        float $netBeforeOrderDiscount,
        float $totalQty,
        float $remainingForVoucher,
    ): array {
        $promo = $voucher->promotion;
        if (! $promo || $promo->promo_type !== PromotionType::OrderDiscount) {
            return ['order_discount_amount' => 0.0, 'applied_discounts' => [], 'error' => null];
        }

        $minAmount = $promo->min_order_amount !== null ? (float) $promo->min_order_amount : 0.0;
        if ($minAmount > 0.0 && $netBeforeOrderDiscount < $minAmount) {
            $diff = round($minAmount - $netBeforeOrderDiscount, 2);

            return [
                'order_discount_amount' => 0.0,
                'applied_discounts' => [],
                'error' => 'Minimal belanja Rp '.number_format($minAmount, 0, ',', '.').' (kurang Rp '.number_format($diff, 0, ',', '.')." lagi) untuk voucher '{$voucher->name}'.",
            ];
        }

        $minQty = $promo->min_order_qty !== null ? (float) $promo->min_order_qty : 0.0;
        if ($minQty > 0.0 && $totalQty < $minQty) {
            $qtyDiff = round($minQty - $totalQty, 2);

            return [
                'order_discount_amount' => 0.0,
                'applied_discounts' => [],
                'error' => "Minimal {$minQty} item (kurang {$qtyDiff} item lagi) untuk voucher '{$voucher->name}'.",
            ];
        }

        $discType = $promo->discount_type?->value ?? SalesDiscountType::Percentage->value;
        $discValue = round((float) $promo->discount_value, 2);
        $maxCap = $promo->max_discount_amount !== null ? (float) $promo->max_discount_amount : null;

        $amount = $this->calculateDiscount($remainingForVoucher, $discType, $discValue, $maxCap);
        if ($amount <= 0.0) {
            return [
                'order_discount_amount' => 0.0,
                'applied_discounts' => [],
                'error' => "Voucher '{$voucher->name}' tidak dapat memotong nilai tersisa pada tagihan.",
            ];
        }

        return [
            'order_discount_amount' => $amount,
            'applied_discounts' => [
                [
                    'line_index' => null,
                    'source_type' => TransactionDiscountSource::Voucher->value,
                    'source_id' => (int) $voucher->id,
                    'source_code' => $code,
                    'name' => (string) $voucher->name,
                    'scope' => 'order',
                    'discount_type' => $discType,
                    'discount_value' => $discValue,
                    'discount_amount' => $amount,
                    'metadata' => [
                        'voucher_id' => (int) $voucher->id,
                        'voucher_code_id' => $voucherCode?->id,
                        'code_type' => $voucher->code_type->value,
                        'promo_type' => $promo->promo_type->value,
                        'min_order_amount' => $minAmount > 0 ? $minAmount : null,
                    ],
                ],
            ],
            'error' => null,
        ];
    }

    private function validateScopes(
        Promotion $promo,
        string $voucherName,
        int $branchId,
        SalesOrderType $orderType,
        ?int $priceListId,
    ): ?string {
        if ($promo->scopes->isEmpty()) {
            return null;
        }

        $contextValues = [
            'branch' => (string) $branchId,
            'order_type' => $orderType->value,
            'price_list' => $priceListId !== null ? (string) $priceListId : '',
        ];

        $messages = [
            'branch' => "Voucher '{$voucherName}' tidak berlaku di cabang ini.",
            'order_type' => "Voucher '{$voucherName}' tidak berlaku untuk tipe pesanan ini.",
            'price_list' => "Voucher '{$voucherName}' tidak berlaku untuk daftar harga yang dipilih.",
        ];

        $grouped = $promo->scopes->groupBy('scope_type');
        foreach ($grouped as $scopeType => $rows) {
            $typeStr = (string) $scopeType;
            $ctxVal = $contextValues[$typeStr] ?? '';
            $excludes = $rows->where('mode', 'exclude')->pluck('scope_value')->map(fn ($v) => (string) $v)->all();
            if ($ctxVal !== '' && in_array($ctxVal, $excludes, true)) {
                return $messages[$typeStr] ?? "Voucher '{$voucherName}' tidak memenuhi syarat transaksi.";
            }

            $includes = $rows->where('mode', 'include')->pluck('scope_value')->map(fn ($v) => (string) $v)->all();
            if (! empty($includes) && ($ctxVal === '' || ! in_array($ctxVal, $includes, true))) {
                return $messages[$typeStr] ?? "Voucher '{$voucherName}' tidak memenuhi syarat transaksi.";
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  Collection<int, PromotionTarget>  $targets
     * @param  array<int, array<int, int>>  $productCategories
     * @param  array<int, ?int>  $productBrands
     */
    private function lineMatchesTargets(
        array $line,
        Collection $targets,
        array $productCategories,
        array $productBrands,
    ): bool {
        if ($targets->isEmpty()) {
            return true;
        }

        $productId = (int) $line['product_id'];
        $variantId = (int) $line['product_variant_id'];
        $catIds = $productCategories[$productId] ?? [];
        $brandId = $productBrands[$productId] ?? null;

        foreach ($targets as $target) {
            $type = (string) $target->target_type;
            $targetId = $target->target_id !== null ? (int) $target->target_id : null;

            if ($type === 'all') {
                return true;
            }
            if ($type === 'product' && $targetId === $productId) {
                return true;
            }
            if ($type === 'product_variant' && $targetId === $variantId) {
                return true;
            }
            if ($type === 'category' && $targetId !== null && in_array($targetId, $catIds, true)) {
                return true;
            }
            if ($type === 'brand' && $targetId !== null && $brandId === $targetId) {
                return true;
            }
        }

        return false;
    }

    private function calculateDiscount(float $baseAmount, string $type, float $value, ?float $maxCap = null): float
    {
        if ($baseAmount <= 0.0 || $value <= 0.0) {
            return 0.0;
        }

        $amount = match ($type) {
            SalesDiscountType::Percentage->value => round(min($baseAmount, $baseAmount * (min($value, 100.0) / 100)), 2),
            SalesDiscountType::Fixed->value => round(min($baseAmount, $value), 2),
            default => 0.0,
        };

        if ($maxCap !== null && $maxCap > 0.0 && $amount > $maxCap) {
            $amount = round(min($baseAmount, $maxCap), 2);
        }

        return $amount;
    }

    /**
     * @param  array<int, float>  $weightsByKey
     * @return array<int, float>
     */
    private function capAmountsProportionally(array $weightsByKey, float $cap): array
    {
        $sum = round(array_sum($weightsByKey), 2);
        if ($sum <= 0.0 || $cap <= 0.0) {
            return [];
        }

        $result = [];
        $allocated = 0.0;
        $largestKey = null;
        $largestWeight = -1.0;

        foreach ($weightsByKey as $key => $weight) {
            if ($weight > $largestWeight) {
                $largestWeight = $weight;
                $largestKey = $key;
            }
            $share = round($cap * ($weight / $sum), 2);
            $result[$key] = $share;
            $allocated = round($allocated + $share, 2);
        }

        $residual = round($cap - $allocated, 2);
        if ($largestKey !== null && abs($residual) >= 0.01) {
            $result[$largestKey] = round(max(0.0, $result[$largestKey] + $residual), 2);
        }

        return $result;
    }

    /**
     * @return array{
     *   valid: bool,
     *   code: string,
     *   message: ?string,
     *   voucher: ?Voucher,
     *   voucher_code: ?VoucherCode,
     *   promotion: ?Promotion,
     *   allow_promo_stacking: bool,
     * }
     */
    private function invalid(
        string $code,
        string $message,
        ?Voucher $voucher = null,
        ?VoucherCode $voucherCode = null,
    ): array {
        return [
            'valid' => false,
            'code' => $code,
            'message' => $message,
            'voucher' => $voucher,
            'voucher_code' => $voucherCode,
            'promotion' => $voucher?->promotion,
            'allow_promo_stacking' => false,
        ];
    }
}
