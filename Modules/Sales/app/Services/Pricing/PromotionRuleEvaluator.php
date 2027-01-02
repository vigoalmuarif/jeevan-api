<?php

declare(strict_types=1);

namespace Modules\Sales\Services\Pricing;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Helpers\SchemaCache;
use Modules\Sales\Enums\PromotionStackingMode;
use Modules\Sales\Enums\PromotionTriggerMode;
use Modules\Sales\Enums\PromotionType;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Enums\SalesOrderType;
use Modules\Sales\Enums\TransactionDiscountSource;
use Modules\Sales\Models\Promotion;
use Modules\Sales\Models\PromotionTarget;

/**
 * Mesin evaluasi Promo Otomatis (Fase 2).
 * Mendukung item_discount, order_discount, bxgy, mix_match, jadwal timezone merchant (DEC-06),
 * scope include/exclude (branch, order_type, price_list), kuota global/pelanggan,
 * resolusi konflik Best-Deal vs Stacking, dan Upsell Hints untuk POS.
 */
class PromotionRuleEvaluator
{
    /**
     * Muat & saring seluruh promo otomatis yang eligible untuk konteks transaksi saat ini (ZERO N+1).
     *
     * @param  array<int, int>  $productIds
     * @return array{
     *   line_promotions: Collection<int, Promotion>,
     *   order_promotions: Collection<int, Promotion>,
     *   product_categories: array<int, array<int, int>>,
     *   product_brands: array<int, ?int>,
     * }
     */
    public function prepareContext(
        int $merchantId,
        int $branchId,
        SalesOrderType $orderType,
        ?int $priceListId,
        ?int $customerId,
        array $productIds,
        ?Carbon $evaluatedAt = null,
    ): array {
        if (! SchemaCache::hasTable('promotions')) {
            return [
                'line_promotions' => collect(),
                'order_promotions' => collect(),
                'product_categories' => [],
                'product_brands' => [],
            ];
        }

        $nowUtc = ($evaluatedAt ?? now())->copy()->utc();
        $timezone = $this->resolveMerchantTimezone($merchantId);
        $localNow = $nowUtc->copy()->setTimezone($timezone);

        $candidates = Promotion::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->where('trigger_mode', PromotionTriggerMode::Automatic->value)
            ->with(['scopes', 'targets'])
            ->orderByDesc('priority')
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            return [
                'line_promotions' => collect(),
                'order_promotions' => collect(),
                'product_categories' => [],
                'product_brands' => [],
            ];
        }

        // Batch-load customer usage counts jika ada promo dengan max_uses_per_customer.
        $customerUsageByPromo = [];
        $perCustomerPromoIds = $candidates
            ->filter(fn (Promotion $p) => $p->max_uses_per_customer !== null)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($customerId !== null && ! empty($perCustomerPromoIds) && SchemaCache::hasTable('sales_transaction_discounts')) {
            $customerUsageByPromo = DB::table('sales_transaction_discounts')
                ->join('sales_transactions', 'sales_transactions.id', '=', 'sales_transaction_discounts.sales_transaction_id')
                ->where('sales_transaction_discounts.merchant_id', $merchantId)
                ->where('sales_transaction_discounts.source_type', TransactionDiscountSource::Promotion->value)
                ->whereIn('sales_transaction_discounts.source_id', $perCustomerPromoIds)
                ->where('sales_transactions.merchant_id', $merchantId)
                ->where('sales_transactions.customer_id', $customerId)
                ->where('sales_transactions.status', 'completed')
                ->whereNull('sales_transactions.deleted_at')
                ->groupBy('sales_transaction_discounts.source_id')
                ->selectRaw('sales_transaction_discounts.source_id, COUNT(DISTINCT sales_transaction_discounts.sales_transaction_id) as uses_count')
                ->pluck('uses_count', 'source_id')
                ->map(fn ($v) => (int) $v)
                ->all();
        }

        $eligible = $candidates->filter(function (Promotion $promo) use (
            $nowUtc,
            $localNow,
            $branchId,
            $orderType,
            $priceListId,
            $customerId,
            $customerUsageByPromo
        ) {
            if (! $this->matchesSchedule($promo, $nowUtc, $localNow)) {
                return false;
            }
            if (! $this->matchesScopes($promo, $branchId, $orderType, $priceListId)) {
                return false;
            }
            if ($promo->max_uses_total !== null && (int) $promo->used_count >= (int) $promo->max_uses_total) {
                return false;
            }
            if ($promo->max_uses_per_customer !== null) {
                if ($customerId === null) {
                    return false;
                }
                $usedByCustomer = $customerUsageByPromo[(int) $promo->id] ?? 0;
                if ($usedByCustomer >= (int) $promo->max_uses_per_customer) {
                    return false;
                }
            }

            return true;
        })->values();

        if ($eligible->isEmpty()) {
            return [
                'line_promotions' => collect(),
                'order_promotions' => collect(),
                'product_categories' => [],
                'product_brands' => [],
            ];
        }

        // Batch-load kategori & brand produk keranjang (ZERO N+1).
        $productCategories = [];
        $productBrands = [];
        $cleanProductIds = array_values(array_unique(array_filter(array_map('intval', $productIds), fn (int $id) => $id > 0)));

        if (! empty($cleanProductIds)) {
            if (SchemaCache::hasTable('product_categories')) {
                $catRows = DB::table('product_categories')
                    ->whereIn('product_id', $cleanProductIds)
                    ->get(['product_id', 'category_id']);
                foreach ($catRows as $row) {
                    $productCategories[(int) $row->product_id][] = (int) $row->category_id;
                }
            }

            if (SchemaCache::hasTable('products') && SchemaCache::hasColumn('products', 'brand_id')) {
                $brandRows = DB::table('products')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('id', $cleanProductIds)
                    ->get(['id', 'brand_id']);
                foreach ($brandRows as $row) {
                    $productBrands[(int) $row->id] = $row->brand_id !== null ? (int) $row->brand_id : null;
                }
            }
        }

        return [
            'line_promotions' => $eligible->filter(fn (Promotion $p) => $p->promo_type->isLineLevel())->values(),
            'order_promotions' => $eligible->filter(fn (Promotion $p) => ! $p->promo_type->isLineLevel())->values(),
            'product_categories' => $productCategories,
            'product_brands' => $productBrands,
        ];
    }

    /**
     * Evaluasi promo level baris (item_discount, bxgy, mix_match) dengan Best-Deal vs Stacking.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<string, mixed>  $promoContext
     * @return array{
     *   line_amounts: array<int, float>,
     *   applied_discounts: array<int, array<string, mixed>>,
     *   applied_promotion_ids: array<int, int>,
     *   promo_hints: array<int, string>,
     * }
     */
    public function evaluateLinePromotions(array $lines, array $promoContext): array
    {
        /** @var Collection<int, Promotion> $promotions */
        $promotions = $promoContext['line_promotions'] ?? collect();
        if ($promotions->isEmpty() || empty($lines)) {
            return [
                'line_amounts' => [],
                'applied_discounts' => [],
                'applied_promotion_ids' => [],
                'promo_hints' => [],
            ];
        }

        $productCategories = $promoContext['product_categories'] ?? [];
        $productBrands = $promoContext['product_brands'] ?? [];
        $hints = [];

        $baseRemaining = [];
        foreach ($lines as $idx => $line) {
            $baseRemaining[$idx] = round(max(0.0, (float) $line['subtotal']), 2);
        }

        $exclusiveBest = null;
        $stackableLineAmounts = [];
        $stackableApplied = [];
        $stackablePromoIds = [];
        $stackableRemaining = $baseRemaining;

        foreach ($promotions as $promo) {
            if ($promo->stacking_mode === PromotionStackingMode::Exclusive) {
                $sim = $this->simulateLinePromotion($promo, $lines, $baseRemaining, $productCategories, $productBrands);
                if ($sim['hint'] !== null) {
                    $hints[] = $sim['hint'];
                }
                if ($sim['total_amount'] <= 0.0) {
                    continue;
                }
                if (
                    $exclusiveBest === null
                    || $sim['total_amount'] > $exclusiveBest['total_amount']
                    || ($sim['total_amount'] === $exclusiveBest['total_amount'] && (int) $promo->priority > $exclusiveBest['priority'])
                ) {
                    $exclusiveBest = [
                        'total_amount' => $sim['total_amount'],
                        'priority' => (int) $promo->priority,
                        'line_amounts' => $sim['line_amounts'],
                        'applied_discounts' => $sim['applied_discounts'],
                        'promo_id' => (int) $promo->id,
                    ];
                }
            } else {
                $sim = $this->simulateLinePromotion($promo, $lines, $stackableRemaining, $productCategories, $productBrands);
                if ($sim['hint'] !== null) {
                    $hints[] = $sim['hint'];
                }
                if ($sim['total_amount'] <= 0.0) {
                    continue;
                }
                foreach ($sim['line_amounts'] as $idx => $amt) {
                    $stackableLineAmounts[$idx] = round(($stackableLineAmounts[$idx] ?? 0.0) + $amt, 2);
                    $stackableRemaining[$idx] = round(max(0.0, ($stackableRemaining[$idx] ?? 0.0) - $amt), 2);
                }
                foreach ($sim['applied_discounts'] as $row) {
                    $stackableApplied[] = $row;
                }
                $stackablePromoIds[] = (int) $promo->id;
            }
        }

        $stackableTotal = round(array_sum($stackableLineAmounts), 2);
        $exclusiveTotal = $exclusiveBest !== null ? $exclusiveBest['total_amount'] : 0.0;

        if ($exclusiveTotal > 0.0 && $exclusiveTotal >= $stackableTotal) {
            return [
                'line_amounts' => $exclusiveBest['line_amounts'],
                'applied_discounts' => $exclusiveBest['applied_discounts'],
                'applied_promotion_ids' => [$exclusiveBest['promo_id']],
                'promo_hints' => array_values(array_unique($hints)),
            ];
        }

        if ($stackableTotal > 0.0) {
            return [
                'line_amounts' => $stackableLineAmounts,
                'applied_discounts' => $stackableApplied,
                'applied_promotion_ids' => array_values(array_unique($stackablePromoIds)),
                'promo_hints' => array_values(array_unique($hints)),
            ];
        }

        return [
            'line_amounts' => [],
            'applied_discounts' => [],
            'applied_promotion_ids' => [],
            'promo_hints' => array_values(array_unique($hints)),
        ];
    }

    /**
     * Evaluasi promo level nota (order_discount) dengan Best-Deal vs Stacking + Upsell Hints.
     *
     * @param  array<string, mixed>  $promoContext
     * @return array{
     *   order_discount_amount: float,
     *   applied_discounts: array<int, array<string, mixed>>,
     *   applied_promotion_ids: array<int, int>,
     *   promo_hints: array<int, string>,
     * }
     */
    public function evaluateOrderPromotions(
        float $netBeforeOrderDiscount,
        float $totalQty,
        bool $hasManualOrderDiscount,
        array $promoContext,
    ): array {
        /** @var Collection<int, Promotion> $promotions */
        $promotions = $promoContext['order_promotions'] ?? collect();
        if ($promotions->isEmpty() || $netBeforeOrderDiscount <= 0.0) {
            return [
                'order_discount_amount' => 0.0,
                'applied_discounts' => [],
                'applied_promotion_ids' => [],
                'promo_hints' => [],
            ];
        }

        $hints = [];
        $exclusiveBest = null;
        $stackableTotal = 0.0;
        $stackableRemaining = $netBeforeOrderDiscount;
        $stackableApplied = [];
        $stackablePromoIds = [];

        foreach ($promotions as $promo) {
            if ($hasManualOrderDiscount && ! $promo->allow_manual_discount_stacking) {
                continue;
            }

            $minAmount = $promo->min_order_amount !== null ? (float) $promo->min_order_amount : 0.0;
            $minQty = $promo->min_order_qty !== null ? (float) $promo->min_order_qty : 0.0;

            if ($minAmount > 0.0 && $netBeforeOrderDiscount < $minAmount) {
                if ($netBeforeOrderDiscount >= $minAmount * 0.5) {
                    $diff = round($minAmount - $netBeforeOrderDiscount, 2);
                    $hints[] = 'Tambah belanja Rp '.number_format($diff, 0, ',', '.')." lagi untuk promo {$promo->name}.";
                }

                continue;
            }

            if ($minQty > 0.0 && $totalQty < $minQty) {
                $qtyDiff = round($minQty - $totalQty, 2);
                if ($qtyDiff <= 2) {
                    $hints[] = "Tambah {$qtyDiff} item lagi untuk promo {$promo->name}.";
                }

                continue;
            }

            $discType = $promo->discount_type?->value ?? SalesDiscountType::Percentage->value;
            $discValue = round((float) $promo->discount_value, 2);
            $maxCap = $promo->max_discount_amount !== null ? (float) $promo->max_discount_amount : null;

            if ($promo->stacking_mode === PromotionStackingMode::Exclusive) {
                $amount = $this->calculateDiscount($netBeforeOrderDiscount, $discType, $discValue, $maxCap);
                if ($amount <= 0.0) {
                    continue;
                }
                if (
                    $exclusiveBest === null
                    || $amount > $exclusiveBest['amount']
                    || ($amount === $exclusiveBest['amount'] && (int) $promo->priority > $exclusiveBest['priority'])
                ) {
                    $exclusiveBest = [
                        'amount' => $amount,
                        'priority' => (int) $promo->priority,
                        'promo' => $promo,
                        'disc_type' => $discType,
                        'disc_value' => $discValue,
                    ];
                }
            } else {
                $amount = $this->calculateDiscount($stackableRemaining, $discType, $discValue, $maxCap);
                if ($amount <= 0.0) {
                    continue;
                }
                $stackableTotal = round($stackableTotal + $amount, 2);
                $stackableRemaining = round(max(0.0, $stackableRemaining - $amount), 2);
                $stackablePromoIds[] = (int) $promo->id;
                $stackableApplied[] = $this->buildOrderPromoAuditRow($promo, $discType, $discValue, $amount);
            }
        }

        $exclusiveAmount = $exclusiveBest !== null ? $exclusiveBest['amount'] : 0.0;

        if ($exclusiveAmount > 0.0 && $exclusiveAmount >= $stackableTotal) {
            /** @var Promotion $winPromo */
            $winPromo = $exclusiveBest['promo'];

            return [
                'order_discount_amount' => $exclusiveAmount,
                'applied_discounts' => [
                    $this->buildOrderPromoAuditRow($winPromo, $exclusiveBest['disc_type'], $exclusiveBest['disc_value'], $exclusiveAmount),
                ],
                'applied_promotion_ids' => [(int) $winPromo->id],
                'promo_hints' => array_values(array_unique($hints)),
            ];
        }

        if ($stackableTotal > 0.0) {
            return [
                'order_discount_amount' => $stackableTotal,
                'applied_discounts' => $stackableApplied,
                'applied_promotion_ids' => array_values(array_unique($stackablePromoIds)),
                'promo_hints' => array_values(array_unique($hints)),
            ];
        }

        return [
            'order_discount_amount' => 0.0,
            'applied_discounts' => [],
            'applied_promotion_ids' => [],
            'promo_hints' => array_values(array_unique($hints)),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, float>  $remainingByLine
     * @param  array<int, array<int, int>>  $productCategories
     * @param  array<int, ?int>  $productBrands
     * @return array{
     *   total_amount: float,
     *   line_amounts: array<int, float>,
     *   applied_discounts: array<int, array<string, mixed>>,
     *   hint: ?string,
     * }
     */
    private function simulateLinePromotion(
        Promotion $promo,
        array $lines,
        array $remainingByLine,
        array $productCategories,
        array $productBrands,
    ): array {
        return match ($promo->promo_type) {
            PromotionType::ItemDiscount => $this->simulateItemDiscount($promo, $lines, $remainingByLine, $productCategories, $productBrands),
            PromotionType::Bxgy => $this->simulateBxgy($promo, $lines, $remainingByLine, $productCategories, $productBrands),
            PromotionType::MixMatch => $this->simulateMixMatch($promo, $lines, $remainingByLine, $productCategories, $productBrands),
            default => ['total_amount' => 0.0, 'line_amounts' => [], 'applied_discounts' => [], 'hint' => null],
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, float>  $remainingByLine
     * @param  array<int, array<int, int>>  $productCategories
     * @param  array<int, ?int>  $productBrands
     */
    private function simulateItemDiscount(
        Promotion $promo,
        array $lines,
        array $remainingByLine,
        array $productCategories,
        array $productBrands,
    ): array {
        $targets = $promo->targets->where('role', 'buy_condition')->values();
        $discType = $promo->discount_type?->value ?? SalesDiscountType::Percentage->value;
        $discValue = round((float) $promo->discount_value, 2);
        $maxCap = $promo->max_discount_amount !== null ? (float) $promo->max_discount_amount : null;

        $lineAmounts = [];
        foreach ($lines as $idx => $line) {
            $rem = $remainingByLine[$idx] ?? 0.0;
            if ($rem <= 0.0) {
                continue;
            }
            if (! $promo->allow_manual_discount_stacking && $this->lineHasManualDiscount($line)) {
                continue;
            }
            if (! $this->lineMatchesTargets($line, $targets, $productCategories, $productBrands)) {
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

        $total = round(array_sum($lineAmounts), 2);
        if ($total <= 0.0) {
            return ['total_amount' => 0.0, 'line_amounts' => [], 'applied_discounts' => [], 'hint' => null];
        }

        if ($maxCap !== null && $maxCap > 0.0 && $total > $maxCap) {
            $lineAmounts = $this->capAmountsProportionally($lineAmounts, $maxCap);
            $total = round(array_sum($lineAmounts), 2);
        }

        $applied = [];
        foreach ($lineAmounts as $idx => $amt) {
            $applied[] = [
                'line_index' => (int) $lines[$idx]['line_index'],
                'source_type' => TransactionDiscountSource::Promotion->value,
                'source_id' => (int) $promo->id,
                'source_code' => (string) $promo->code,
                'name' => (string) $promo->name,
                'scope' => 'item',
                'discount_type' => $discType,
                'discount_value' => $discValue,
                'discount_amount' => $amt,
                'metadata' => [
                    'promo_type' => $promo->promo_type->value,
                    'product_name' => (string) $lines[$idx]['product_name'],
                ],
            ];
        }

        return [
            'total_amount' => $total,
            'line_amounts' => $lineAmounts,
            'applied_discounts' => $applied,
            'hint' => null,
        ];
    }

    /**
     * Buy X Get Y: mendukung Same-Pool (beli X gratis Y item termurah) & Cross-Pool (beli X dari pool A gratis Y dari pool B).
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, float>  $remainingByLine
     * @param  array<int, array<int, int>>  $productCategories
     * @param  array<int, ?int>  $productBrands
     */
    private function simulateBxgy(
        Promotion $promo,
        array $lines,
        array $remainingByLine,
        array $productCategories,
        array $productBrands,
    ): array {
        $rules = is_array($promo->rules) ? $promo->rules : [];
        $buyQty = max(1, (int) ($rules['buy_qty'] ?? 1));
        $getQty = max(1, (int) ($rules['get_qty'] ?? 1));
        $getPercent = round(max(0.0, min(100.0, (float) ($rules['get_discount_percent'] ?? 100.0))), 2);
        $maxCycles = isset($rules['max_cycles']) && (int) $rules['max_cycles'] > 0 ? (int) $rules['max_cycles'] : null;

        if ($getPercent <= 0.0) {
            return ['total_amount' => 0.0, 'line_amounts' => [], 'applied_discounts' => [], 'hint' => null];
        }

        $buyTargets = $promo->targets->where('role', 'buy_condition')->values();
        $getTargets = $promo->targets->where('role', 'get_reward')->values();
        $isSamePool = $getTargets->isEmpty();

        $buyUnits = [];
        $getUnits = [];

        foreach ($lines as $idx => $line) {
            $rem = $remainingByLine[$idx] ?? 0.0;
            $wholeQty = (int) floor((float) $line['quantity']);
            if ($rem <= 0.0 || $wholeQty <= 0) {
                continue;
            }
            if (! $promo->allow_manual_discount_stacking && $this->lineHasManualDiscount($line)) {
                continue;
            }

            $effectiveUnit = round($rem / max(1.0, (float) $line['quantity']), 2);
            $matchesBuy = $this->lineMatchesTargets($line, $buyTargets, $productCategories, $productBrands);
            $matchesGet = $isSamePool
                ? $matchesBuy
                : $this->lineMatchesTargets($line, $getTargets, $productCategories, $productBrands);

            for ($u = 0; $u < $wholeQty; $u++) {
                $unitRef = ['line_idx' => $idx, 'unit_price' => $effectiveUnit, 'uid' => "{$idx}:{$u}"];
                if ($matchesBuy) {
                    $buyUnits[] = $unitRef;
                }
                if ($matchesGet) {
                    $getUnits[] = $unitRef;
                }
            }
        }

        $hint = null;
        $rewardUnits = [];

        if ($isSamePool) {
            $totalUnits = count($buyUnits);
            $groupSize = $buyQty + $getQty;
            $cycles = intdiv($totalUnits, $groupSize);
            if ($maxCycles !== null) {
                $cycles = min($cycles, $maxCycles);
            }

            if ($cycles === 0) {
                if ($totalUnits >= $buyQty && $totalUnits < $groupSize) {
                    $needed = $groupSize - $totalUnits;
                    $hint = "Tambah {$needed} item lagi untuk menikmati promo {$promo->name}.";
                } elseif ($totalUnits > 0 && ($groupSize - $totalUnits) <= 2) {
                    $needed = $groupSize - $totalUnits;
                    $hint = "Tambah {$needed} item lagi untuk promo {$promo->name}.";
                }

                return ['total_amount' => 0.0, 'line_amounts' => [], 'applied_discounts' => [], 'hint' => $hint];
            }

            // Urutkan termurah dulu agar unit termurah yang gratis/didiskon.
            usort($buyUnits, fn (array $a, array $b) => $a['unit_price'] <=> $b['unit_price']);
            $rewardUnits = array_slice($buyUnits, 0, $cycles * $getQty);
        } else {
            // Cross-pool: jika ada unit yang cocok kedua pool, cadangkan unit termahal sebagai trigger buy dulu.
            $buyPool = $buyUnits;
            usort($buyPool, fn (array $a, array $b) => $b['unit_price'] <=> $a['unit_price']);

            $buyCount = count($buyPool);
            $possibleBuyCycles = intdiv($buyCount, $buyQty);

            if ($possibleBuyCycles === 0) {
                if ($buyCount > 0 && ($buyQty - $buyCount) <= 2) {
                    $needed = $buyQty - $buyCount;
                    $hint = "Tambah {$needed} item lagi untuk promo {$promo->name}.";
                }

                return ['total_amount' => 0.0, 'line_amounts' => [], 'applied_discounts' => [], 'hint' => $hint];
            }

            // Simulasikan jumlah siklus maksimum tanpa memakai unit yang sama untuk buy & get sekaligus.
            $cycles = 0;
            $usedBuyUids = [];
            $remainingGet = $getUnits;
            usort($remainingGet, fn (array $a, array $b) => $a['unit_price'] <=> $b['unit_price']);

            while (true) {
                if ($maxCycles !== null && $cycles >= $maxCycles) {
                    break;
                }
                // Ambil $buyQty unit dari $buyPool yang belum terpakai
                $pickedBuy = [];
                foreach ($buyPool as $bu) {
                    if (! isset($usedBuyUids[$bu['uid']])) {
                        $pickedBuy[] = $bu['uid'];
                        if (count($pickedBuy) === $buyQty) {
                            break;
                        }
                    }
                }
                if (count($pickedBuy) < $buyQty) {
                    break;
                }

                // Ambil $getQty unit termurah dari $remainingGet yang tidak bentrok dengan $pickedBuy
                $pickedGet = [];
                $pickedGetIndices = [];
                foreach ($remainingGet as $gi => $gu) {
                    if (! isset($usedBuyUids[$gu['uid']]) && ! in_array($gu['uid'], $pickedBuy, true)) {
                        $pickedGet[] = $gu;
                        $pickedGetIndices[] = $gi;
                        if (count($pickedGet) === $getQty) {
                            break;
                        }
                    }
                }
                if (count($pickedGet) < $getQty) {
                    break;
                }

                foreach ($pickedBuy as $uid) {
                    $usedBuyUids[$uid] = true;
                }
                foreach ($pickedGet as $gu) {
                    $usedBuyUids[$gu['uid']] = true;
                    $rewardUnits[] = $gu;
                }
                foreach (array_reverse($pickedGetIndices) as $gi) {
                    unset($remainingGet[$gi]);
                }
                $remainingGet = array_values($remainingGet);
                $cycles++;
            }

            if ($cycles === 0) {
                $hint = "Tambahkan item hadiah untuk menikmati promo {$promo->name}.";

                return ['total_amount' => 0.0, 'line_amounts' => [], 'applied_discounts' => [], 'hint' => $hint];
            }
        }

        $lineAmounts = [];
        foreach ($rewardUnits as $ru) {
            $idx = (int) $ru['line_idx'];
            $unitDisc = round($ru['unit_price'] * ($getPercent / 100), 2);
            $cur = $lineAmounts[$idx] ?? 0.0;
            $rem = $remainingByLine[$idx] ?? 0.0;
            $next = round(min($rem, $cur + $unitDisc), 2);
            if ($next > 0.0) {
                $lineAmounts[$idx] = $next;
            }
        }

        $total = round(array_sum($lineAmounts), 2);
        if ($total <= 0.0) {
            return ['total_amount' => 0.0, 'line_amounts' => [], 'applied_discounts' => [], 'hint' => $hint];
        }

        $maxCap = $promo->max_discount_amount !== null ? (float) $promo->max_discount_amount : null;
        if ($maxCap !== null && $maxCap > 0.0 && $total > $maxCap) {
            $lineAmounts = $this->capAmountsProportionally($lineAmounts, $maxCap);
            $total = round(array_sum($lineAmounts), 2);
        }

        $applied = [];
        foreach ($lineAmounts as $idx => $amt) {
            $applied[] = [
                'line_index' => (int) $lines[$idx]['line_index'],
                'source_type' => TransactionDiscountSource::Promotion->value,
                'source_id' => (int) $promo->id,
                'source_code' => (string) $promo->code,
                'name' => (string) $promo->name,
                'scope' => 'item',
                'discount_type' => SalesDiscountType::Percentage->value,
                'discount_value' => $getPercent,
                'discount_amount' => $amt,
                'metadata' => [
                    'promo_type' => PromotionType::Bxgy->value,
                    'buy_qty' => $buyQty,
                    'get_qty' => $getQty,
                    'product_name' => (string) $lines[$idx]['product_name'],
                ],
            ];
        }

        return [
            'total_amount' => $total,
            'line_amounts' => $lineAmounts,
            'applied_discounts' => $applied,
            'hint' => null,
        ];
    }

    /**
     * Mix & Match: Beli N item campur dari pool target dengan harga spesial `bundle_price`.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, float>  $remainingByLine
     * @param  array<int, array<int, int>>  $productCategories
     * @param  array<int, ?int>  $productBrands
     */
    private function simulateMixMatch(
        Promotion $promo,
        array $lines,
        array $remainingByLine,
        array $productCategories,
        array $productBrands,
    ): array {
        $rules = is_array($promo->rules) ? $promo->rules : [];
        $bundleQty = max(2, (int) ($rules['bundle_qty'] ?? 2));
        $bundlePrice = round(max(0.0, (float) ($rules['bundle_price'] ?? 0)), 2);
        $maxCycles = isset($rules['max_cycles']) && (int) $rules['max_cycles'] > 0 ? (int) $rules['max_cycles'] : null;

        $targets = $promo->targets->where('role', 'buy_condition')->values();
        $units = [];

        foreach ($lines as $idx => $line) {
            $rem = $remainingByLine[$idx] ?? 0.0;
            $wholeQty = (int) floor((float) $line['quantity']);
            if ($rem <= 0.0 || $wholeQty <= 0) {
                continue;
            }
            if (! $promo->allow_manual_discount_stacking && $this->lineHasManualDiscount($line)) {
                continue;
            }
            if (! $this->lineMatchesTargets($line, $targets, $productCategories, $productBrands)) {
                continue;
            }

            $effectiveUnit = round($rem / max(1.0, (float) $line['quantity']), 2);
            for ($u = 0; $u < $wholeQty; $u++) {
                $units[] = ['line_idx' => $idx, 'unit_price' => $effectiveUnit];
            }
        }

        $totalUnits = count($units);
        $cycles = intdiv($totalUnits, $bundleQty);
        if ($maxCycles !== null) {
            $cycles = min($cycles, $maxCycles);
        }

        if ($cycles === 0) {
            $hint = null;
            if ($totalUnits > 0 && ($bundleQty - $totalUnits) <= 2) {
                $needed = $bundleQty - $totalUnits;
                $hint = "Tambah {$needed} item lagi untuk {$promo->name} (Rp ".number_format($bundlePrice, 0, ',', '.').').';
            }

            return ['total_amount' => 0.0, 'line_amounts' => [], 'applied_discounts' => [], 'hint' => $hint];
        }

        // Ambil unit dengan harga tertinggi terlebih dahulu agar hemat pelanggan maksimal.
        usort($units, fn (array $a, array $b) => $b['unit_price'] <=> $a['unit_price']);
        $selectedUnits = array_slice($units, 0, $cycles * $bundleQty);

        $lineNormalByIdx = [];
        $normalSum = 0.0;
        foreach ($selectedUnits as $su) {
            $idx = (int) $su['line_idx'];
            $lineNormalByIdx[$idx] = round(($lineNormalByIdx[$idx] ?? 0.0) + $su['unit_price'], 2);
            $normalSum = round($normalSum + $su['unit_price'], 2);
        }

        $targetTotalPrice = round($cycles * $bundlePrice, 2);
        $saving = round(max(0.0, $normalSum - $targetTotalPrice), 2);
        if ($saving <= 0.0) {
            return ['total_amount' => 0.0, 'line_amounts' => [], 'applied_discounts' => [], 'hint' => null];
        }

        $maxCap = $promo->max_discount_amount !== null ? (float) $promo->max_discount_amount : null;
        if ($maxCap !== null && $maxCap > 0.0 && $saving > $maxCap) {
            $saving = $maxCap;
        }

        $lineAmounts = $this->capAmountsProportionally($lineNormalByIdx, $saving);
        // Pastikan tidak melebihi sisa nilai masing-masing baris
        foreach ($lineAmounts as $idx => $amt) {
            $lineAmounts[$idx] = round(min($remainingByLine[$idx] ?? 0.0, $amt), 2);
        }
        $total = round(array_sum($lineAmounts), 2);

        $applied = [];
        foreach ($lineAmounts as $idx => $amt) {
            if ($amt <= 0.0) {
                continue;
            }
            $applied[] = [
                'line_index' => (int) $lines[$idx]['line_index'],
                'source_type' => TransactionDiscountSource::Promotion->value,
                'source_id' => (int) $promo->id,
                'source_code' => (string) $promo->code,
                'name' => (string) $promo->name,
                'scope' => 'item',
                'discount_type' => SalesDiscountType::Fixed->value,
                'discount_value' => $amt,
                'discount_amount' => $amt,
                'metadata' => [
                    'promo_type' => PromotionType::MixMatch->value,
                    'bundle_qty' => $bundleQty,
                    'bundle_price' => $bundlePrice,
                    'cycles' => $cycles,
                    'product_name' => (string) $lines[$idx]['product_name'],
                ],
            ];
        }

        return [
            'total_amount' => $total,
            'line_amounts' => $lineAmounts,
            'applied_discounts' => $applied,
            'hint' => null,
        ];
    }

    private function matchesSchedule(Promotion $promo, Carbon $nowUtc, Carbon $localNow): bool
    {
        if ($promo->starts_at !== null && $nowUtc->lt($promo->starts_at)) {
            return false;
        }
        if ($promo->ends_at !== null && $nowUtc->gt($promo->ends_at)) {
            return false;
        }

        $activeDays = $promo->active_days;
        if (is_array($activeDays) && ! empty($activeDays)) {
            $allowedDays = array_map('intval', $activeDays);
            if (! in_array((int) $localNow->dayOfWeekIso, $allowedDays, true)) {
                return false;
            }
        }

        $startHm = $promo->active_time_start;
        $endHm = $promo->active_time_end;
        if (is_string($startHm) && $startHm !== '' && is_string($endHm) && $endHm !== '') {
            $curHm = $localNow->format('H:i');
            if ($startHm <= $endHm) {
                if ($curHm < $startHm || $curHm > $endHm) {
                    return false;
                }
            } else {
                // Jadwal lintas tengah malam (mis. 22:00 - 02:00)
                if ($curHm < $startHm && $curHm > $endHm) {
                    return false;
                }
            }
        }

        return true;
    }

    private function matchesScopes(
        Promotion $promo,
        int $branchId,
        SalesOrderType $orderType,
        ?int $priceListId,
    ): bool {
        if ($promo->scopes->isEmpty()) {
            return true;
        }

        $contextValues = [
            'branch' => (string) $branchId,
            'order_type' => $orderType->value,
            'price_list' => $priceListId !== null ? (string) $priceListId : '',
        ];

        $grouped = $promo->scopes->groupBy('scope_type');
        foreach ($grouped as $scopeType => $rows) {
            $ctxVal = $contextValues[(string) $scopeType] ?? '';
            $excludes = $rows->where('mode', 'exclude')->pluck('scope_value')->map(fn ($v) => (string) $v)->all();
            if ($ctxVal !== '' && in_array($ctxVal, $excludes, true)) {
                return false;
            }

            $includes = $rows->where('mode', 'include')->pluck('scope_value')->map(fn ($v) => (string) $v)->all();
            if (! empty($includes)) {
                if ($ctxVal === '' || ! in_array($ctxVal, $includes, true)) {
                    return false;
                }
            }
        }

        return true;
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

    /**
     * @param  array<string, mixed>  $line
     */
    private function lineHasManualDiscount(array $line): bool
    {
        return ! empty($line['sales_discount_id'])
            || (((string) ($line['manual_discount_type'] ?? 'none')) !== 'none' && (float) ($line['manual_discount_value'] ?? 0) > 0);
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

    private function buildOrderPromoAuditRow(Promotion $promo, string $discType, float $discValue, float $amount): array
    {
        return [
            'line_index' => null,
            'source_type' => TransactionDiscountSource::Promotion->value,
            'source_id' => (int) $promo->id,
            'source_code' => (string) $promo->code,
            'name' => (string) $promo->name,
            'scope' => 'order',
            'discount_type' => $discType,
            'discount_value' => $discValue,
            'discount_amount' => $amount,
            'metadata' => [
                'promo_type' => $promo->promo_type->value,
                'min_order_amount' => $promo->min_order_amount !== null ? (float) $promo->min_order_amount : null,
            ],
        ];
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

    private function resolveMerchantTimezone(int $merchantId): string
    {
        $merchant = MerchantContext::get();
        if ($merchant && (int) $merchant->id === $merchantId && ! empty($merchant->timezone)) {
            return (string) $merchant->timezone;
        }

        if (SchemaCache::hasTable('merchants') && SchemaCache::hasColumn('merchants', 'timezone')) {
            $tz = DB::table('merchants')->where('id', $merchantId)->value('timezone');
            if (is_string($tz) && trim($tz) !== '') {
                return trim($tz);
            }
        }

        return 'Asia/Jakarta';
    }
}
