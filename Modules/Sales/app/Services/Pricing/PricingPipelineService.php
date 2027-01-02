<?php

declare(strict_types=1);

namespace Modules\Sales\Services\Pricing;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Enums\ReasonCategory;
use Modules\Core\Helpers\SchemaCache;
use Modules\Product\Enums\BundlePricingMode;
use Modules\Product\Enums\BundleType;
use Modules\Product\Models\ModifierOption;
use Modules\Product\Models\ProductBundle;
use Modules\Product\Models\ProductVariantUnit;
use Modules\Product\Services\PriceResolverService;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Enums\SalesOrderType;
use Modules\Sales\Enums\TransactionDiscountSource;
use Modules\Sales\Models\SalesDiscount;
use Modules\Sales\Services\PosPinService;
use Modules\User\Models\User;

/**
 * Server-Authoritative Pricing & Promotion Waterfall Pipeline (Fase 1–4).
 *
 * Urutan kalkulasi standar enterprise:
 * 1. Base Price Resolution (PriceResolverService + Modifiers + [F4: Bundle])
 * 2. Line-Level Adjustments ([F2: Auto Item Promo] -> Preset/Manual Item Discount)
 * 3. Order-Level Adjustments ([F2: Auto Order Promo] -> [F3: Promo Voucher] -> Preset/Manual Order Discount)
 * 4. Pro-Rata Allocation diskon nota ke tiap baris item (Pre-Tax)
 * 5. Service Charge & Pajak (PB1/PPN Exclusive & Inclusive)
 * 6. Grand Total + Evaluasi Guardrail Kebijakan Diskon & Otorisasi PIN Supervisor
 */
class PricingPipelineService
{
    public function __construct(
        private readonly PriceResolverService $priceResolver,
        private readonly PosPinService $posPinService,
        private readonly ?PromotionRuleEvaluator $promotionEvaluator = null,
        private readonly ?VoucherRuleEvaluator $voucherEvaluator = null,
    ) {}

    /**
     * Evaluasi seluruh item, diskon, pro-rata pajak, service charge, dan guardrail kebijakan diskon.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function evaluate(array $context): array
    {
        $merchantId = (int) $context['merchant_id'];
        $branchId = (int) $context['branch_id'];
        $customerId = ! empty($context['customer_id']) ? (int) $context['customer_id'] : null;
        $rawItems = is_array($context['raw_items'] ?? null) ? $context['raw_items'] : [];
        $orderDiscountId = ! empty($context['order_discount_id']) ? (int) $context['order_discount_id'] : null;
        $orderDiscountType = (string) ($context['order_discount_type'] ?? SalesDiscountType::None->value);
        $orderDiscountValue = (float) ($context['order_discount_value'] ?? 0.0);
        $priceListId = ! empty($context['price_list_id']) ? (int) $context['price_list_id'] : null;
        $orderType = ($context['order_type'] ?? null) instanceof SalesOrderType
            ? $context['order_type']
            : (SalesOrderType::tryFrom((string) ($context['order_type'] ?? '')) ?? SalesOrderType::Retail);
        $serviceChargeRate = (float) ($context['service_charge_rate'] ?? 0.0);
        $checkSoldOut = (bool) ($context['check_sold_out'] ?? false);
        $enforceGuardrails = (bool) ($context['enforce_guardrails'] ?? false);
        $discountPolicy = is_array($context['discount_policy'] ?? null) ? $context['discount_policy'] : [];
        $reasonCodeId = ! empty($context['discount_reason_code_id']) ? (int) $context['discount_reason_code_id'] : null;
        $reasonNote = isset($context['discount_reason_note']) && trim((string) $context['discount_reason_note']) !== ''
            ? trim((string) $context['discount_reason_note'])
            : null;
        $supervisorPin = isset($context['supervisor_pin']) ? (string) $context['supervisor_pin'] : null;
        $voucherCodeInput = isset($context['voucher_code']) && trim((string) $context['voucher_code']) !== ''
            ? strtoupper(trim((string) $context['voucher_code']))
            : null;
        $enforceVoucher = (bool) ($context['enforce_voucher'] ?? false);
        /** @var User|null $actingUser */
        $actingUser = ($context['acting_user'] ?? null) instanceof User ? $context['acting_user'] : null;

        if (empty($rawItems)) {
            throw ValidationException::withMessages([
                'items' => 'Minimal harus ada satu item produk dalam transaksi.',
            ]);
        }

        // 1. Batch-load variant units, sold-out 86, branch active products, prices, modifiers, and preset discounts (ZERO N+1).
        $unitIds = collect($rawItems)->pluck('product_variant_unit_id')->map(fn ($id) => (int) $id)->unique()->all();

        $hasTaxSchema = SchemaCache::hasTable('taxes') && SchemaCache::hasColumn('products', 'tax_id');
        $hasSendToKitchenCol = SchemaCache::hasColumn('products', 'send_to_kitchen');
        $productSelectCols = 'id,name,track_stock,can_be_sold,is_taxable,'.($hasTaxSchema ? 'tax_id,' : '').'tax_rate,is_active'.($hasSendToKitchenCol ? ',send_to_kitchen' : '');
        $productWith = [
            'unit:id,name,code',
            'variant:id,product_id,name,sku,is_active',
            'variant.product:'.$productSelectCols,
        ];
        if ($hasTaxSchema) {
            $productWith[] = 'variant.product.tax:id,type,rate';
        }

        $variantUnits = ProductVariantUnit::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereIn('id', $unitIds)
            ->with($productWith)
            ->get()
            ->keyBy('id');

        $variantIds = $variantUnits
            ->map(fn (ProductVariantUnit $vu) => (int) $vu->product_variant_id)
            ->unique()
            ->values()
            ->all();

        if ($checkSoldOut && ! empty($variantIds) && SchemaCache::hasTable('branch_sold_out_items')) {
            $today = now()->toDateString();
            $soldOutVariantIds = DB::table('branch_sold_out_items')
                ->where('merchant_id', $merchantId)
                ->where('branch_id', $branchId)
                ->whereIn('product_variant_id', $variantIds)
                ->where(function ($q) use ($today) {
                    $q->whereNull('sold_out_date')
                        ->orWhere('sold_out_date', '>=', $today);
                })
                ->pluck('product_variant_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if (! empty($soldOutVariantIds)) {
                $firstBlocked = $variantUnits->first(
                    fn (ProductVariantUnit $vu) => in_array((int) $vu->product_variant_id, $soldOutVariantIds, true),
                );
                $blockedName = $firstBlocked?->variant?->product?->name ?? 'Produk';
                throw ValidationException::withMessages([
                    'items' => "Menu \"{$blockedName}\" sedang ditandai Habis Hari Ini (86) pada cabang ini.",
                ]);
            }
        }

        $assignedVariantIds = empty($variantIds)
            ? []
            : DB::table('branch_active_products')
                ->where('merchant_id', $merchantId)
                ->where('branch_id', $branchId)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('product_variant_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
                ->all();

        // Batch-load seluruh preset diskon yang direferensikan (item & order).
        $requestedDiscountIds = collect($rawItems)
            ->pluck('sales_discount_id')
            ->push($orderDiscountId)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $presetsById = collect();
        if (! empty($requestedDiscountIds) && SchemaCache::hasTable('sales_discounts')) {
            $presetsById = SalesDiscount::query()
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereIn('id', $requestedDiscountIds)
                ->get()
                ->keyBy('id');
        }

        $validatedRows = [];
        $priceLines = [];

        foreach ($rawItems as $index => $row) {
            $unitId = (int) ($row['product_variant_unit_id'] ?? 0);
            /** @var ProductVariantUnit|null $vu */
            $vu = $variantUnits->get($unitId);

            if (! $vu || ! $vu->variant || ! $vu->variant->is_active || ! $vu->variant->product || ! $vu->variant->product->is_active) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_variant_unit_id" => 'Produk atau satuan jual tidak ditemukan atau tidak aktif.',
                ]);
            }

            if (! $vu->variant->product->can_be_sold) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_variant_unit_id" => "Produk '{$vu->variant->product->name}' tidak diaktifkan untuk dijual.",
                ]);
            }

            if (! array_key_exists((int) $vu->product_variant_id, $assignedVariantIds)) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_variant_unit_id" => "Produk '{$vu->variant->product->name}' tidak tersedia untuk dijual pada cabang ini.",
                ]);
            }

            $quantity = round((float) ($row['quantity'] ?? 0), 4);
            if ($quantity <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => 'Kuantitas item harus lebih dari nol.',
                ]);
            }

            $validatedRows[$index] = [
                'row' => $row,
                'vu' => $vu,
                'quantity' => $quantity,
            ];
            $priceLines[$index] = [
                'unit' => $vu,
                'quantity' => $quantity,
            ];
        }

        $resolvedPrices = $this->priceResolver->resolveManyForLines(
            lines: $priceLines,
            priceListId: $priceListId,
            branchId: $branchId,
            skipScopeValidation: $priceListId === null,
        );

        // Batch-load modifier options & rules.
        $productIds = collect($validatedRows)
            ->map(fn (array $entry) => (int) $entry['vu']->variant->product_id)
            ->unique()
            ->values()
            ->all();

        $allModifierOptionIds = collect($validatedRows)
            ->flatMap(fn (array $entry) => collect($entry['row']['modifiers'] ?? [])->pluck('modifier_option_id'))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $modifierOptionsById = collect();
        $productModifierRules = [];

        if (SchemaCache::hasTable('modifier_options') && SchemaCache::hasTable('modifier_groups') && SchemaCache::hasTable('product_modifier_groups')) {
            if (! empty($allModifierOptionIds)) {
                $modifierOptionsById = ModifierOption::query()
                    ->where('merchant_id', $merchantId)
                    ->where('is_active', true)
                    ->whereIn('id', $allModifierOptionIds)
                    ->with(['group:id,name,selection_type,is_required,min_select,max_select,is_active'])
                    ->get()
                    ->keyBy('id');
            }

            if (! empty($productIds)) {
                $groupLinks = DB::table('product_modifier_groups')
                    ->join('modifier_groups', 'modifier_groups.id', '=', 'product_modifier_groups.modifier_group_id')
                    ->where('product_modifier_groups.merchant_id', $merchantId)
                    ->whereIn('product_modifier_groups.product_id', $productIds)
                    ->where('modifier_groups.merchant_id', $merchantId)
                    ->where('modifier_groups.is_active', true)
                    ->whereNull('modifier_groups.deleted_at')
                    ->get([
                        'product_modifier_groups.product_id',
                        'modifier_groups.id as group_id',
                        'modifier_groups.name',
                        'modifier_groups.selection_type',
                        'modifier_groups.is_required',
                        'modifier_groups.min_select',
                        'modifier_groups.max_select',
                    ]);

                foreach ($groupLinks as $link) {
                    $productModifierRules[(int) $link->product_id][(int) $link->group_id] = $link;
                }
            }
        }

        // Batch-load Product Bundles (Fase 4) & harga/Quick-86 komponennya secara ZERO N+1.
        $bundlesByProduct = collect();
        $componentPricesByUnitId = [];
        $componentSoldOutVariantMap = [];
        if (! empty($productIds) && SchemaCache::hasTable('product_bundles') && SchemaCache::hasTable('product_bundle_items')) {
            $bundlesByProduct = ProductBundle::query()
                ->where('merchant_id', $merchantId)
                ->whereIn('product_id', $productIds)
                ->where('is_active', true)
                ->with([
                    'groups' => fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
                    'items' => fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
                    'items.variant:id,product_id,name,sku,is_active',
                    'items.variant.product:id,name,track_stock,is_active',
                    'items.variantUnit:id,product_variant_id,unit_id,conversion_value,default_price,is_active',
                    'items.variantUnit.unit:id,name,code',
                ])
                ->get()
                ->keyBy('product_id');

            if ($bundlesByProduct->isNotEmpty()) {
                $allBundleCompUnits = $bundlesByProduct
                    ->flatMap(fn (ProductBundle $b) => $b->items->map(fn ($i) => $i->variantUnit)->filter())
                    ->unique('id')
                    ->values();

                if ($allBundleCompUnits->isNotEmpty()) {
                    $componentPricesByUnitId = $this->priceResolver->resolveMany(
                        units: $allBundleCompUnits,
                        quantity: 1.0,
                        priceListId: $priceListId,
                        branchId: $branchId,
                        skipScopeValidation: $priceListId === null,
                    );
                }

                if ($checkSoldOut && SchemaCache::hasTable('branch_sold_out_items')) {
                    $allCompVarIds = $bundlesByProduct
                        ->flatMap(fn (ProductBundle $b) => $b->items->pluck('product_variant_id'))
                        ->map(fn ($id) => (int) $id)
                        ->unique()
                        ->values()
                        ->all();

                    if (! empty($allCompVarIds)) {
                        $today = now()->toDateString();
                        $soldCompIds = DB::table('branch_sold_out_items')
                            ->where('merchant_id', $merchantId)
                            ->where('branch_id', $branchId)
                            ->whereIn('product_variant_id', $allCompVarIds)
                            ->where(function ($q) use ($today) {
                                $q->whereNull('sold_out_date')
                                    ->orWhere('sold_out_date', '>=', $today);
                            })
                            ->pluck('product_variant_id')
                            ->all();
                        foreach ($soldCompIds as $scId) {
                            $componentSoldOutVariantMap[(int) $scId] = true;
                        }
                    }
                }
            }
        }

        // 2. Bangun baris dasar (harga + modifier) terlebih dahulu agar Promo Engine dapat mengevaluasi line-level promos.
        $lines = [];
        $appliedDiscounts = [];
        $policyWarnings = [];
        $subtotalSum = 0.0;
        $totalQtySum = 0.0;
        $manualItemDiscountSum = 0.0;
        $hasAdHocDiscount = false;
        $hasAnyManualDiscount = false;
        $presetRequiresPin = false;
        $presetRequiresReason = false;

        foreach ($validatedRows as $index => $entry) {
            $row = $entry['row'];
            /** @var ProductVariantUnit $vu */
            $vu = $entry['vu'];
            $quantity = $entry['quantity'];

            $conversion = (float) $vu->conversion_value;
            $baseQuantity = round($quantity * $conversion, 4);

            $resolved = $resolvedPrices[$index] ?? ['price' => (float) $vu->default_price];
            $unitPrice = round((float) $resolved['price'], 2);

            $product = $vu->variant->product;
            $productId = (int) $product->id;

            // Resolusi Paket / Combo (Fase 4): validasi pilihan grup, Quick 86 komponen, & hitung harga paket.
            $bundleId = null;
            $bundleComponents = [];
            /** @var ProductBundle|null $bundle */
            $bundle = $bundlesByProduct->get($productId);
            if ($bundle !== null) {
                $bundleId = (int) $bundle->id;
                $resolvedBundle = $this->resolveBundleLine(
                    bundle: $bundle,
                    productName: (string) $product->name,
                    lineIndex: $index,
                    lineQuantity: $quantity,
                    baseBundleUnitPrice: $unitPrice,
                    rawSelections: is_array($row['bundle_selections'] ?? null) ? $row['bundle_selections'] : [],
                    componentPricesByUnitId: $componentPricesByUnitId,
                    checkSoldOut: $checkSoldOut,
                    componentSoldOutVariantMap: $componentSoldOutVariantMap,
                );
                $unitPrice = $resolvedBundle['unit_price'];
                $bundleComponents = $resolvedBundle['components'];
            }
            $allowedGroups = $productModifierRules[$productId] ?? [];
            $selectedModifiers = [];
            $selectedCountByGroup = [];
            $modifiersUnitTotal = 0.0;

            foreach (($row['modifiers'] ?? []) as $modIndex => $modRow) {
                $optionId = (int) ($modRow['modifier_option_id'] ?? 0);
                /** @var ModifierOption|null $option */
                $option = $modifierOptionsById->get($optionId);
                if (! $option || ! $option->group || ! $option->group->is_active) {
                    throw ValidationException::withMessages([
                        "items.{$index}.modifiers.{$modIndex}.modifier_option_id" => 'Opsi modifier tidak ditemukan atau tidak aktif.',
                    ]);
                }

                $groupId = (int) $option->modifier_group_id;
                if (! empty($allowedGroups) && ! array_key_exists($groupId, $allowedGroups)) {
                    throw ValidationException::withMessages([
                        "items.{$index}.modifiers.{$modIndex}.modifier_option_id" => "Modifier '{$option->name}' tidak tersedia untuk produk '{$product->name}'.",
                    ]);
                }

                $modQty = max(1, (int) ($modRow['quantity'] ?? 1));
                $priceAdj = round((float) $option->price_adjustment, 2);
                $modSub = round($priceAdj * $modQty, 2);
                $modifiersUnitTotal += $modSub;
                $selectedCountByGroup[$groupId] = ($selectedCountByGroup[$groupId] ?? 0) + 1;

                $selectedModifiers[] = [
                    'modifier_group_id' => $groupId,
                    'modifier_option_id' => $optionId,
                    'modifier_group_name' => (string) $option->group->name,
                    'modifier_option_name' => (string) $option->name,
                    'price_adjustment' => $priceAdj,
                    'quantity' => $modQty,
                    'subtotal' => $modSub,
                ];
            }

            foreach ($allowedGroups as $groupId => $groupRule) {
                $picked = (int) ($selectedCountByGroup[$groupId] ?? 0);
                $minReq = $groupRule->is_required ? max(1, (int) $groupRule->min_select) : (int) $groupRule->min_select;
                if ($picked < $minReq) {
                    throw ValidationException::withMessages([
                        "items.{$index}.modifiers" => "Grup modifier '{$groupRule->name}' wajib dipilih minimal {$minReq} opsi untuk produk '{$product->name}'.",
                    ]);
                }
                if ($groupRule->max_select !== null && $picked > (int) $groupRule->max_select) {
                    throw ValidationException::withMessages([
                        "items.{$index}.modifiers" => "Grup modifier '{$groupRule->name}' maksimal {$groupRule->max_select} opsi untuk produk '{$product->name}'.",
                    ]);
                }
            }

            $modifiersUnitTotal = round($modifiersUnitTotal, 2);
            $effectiveUnitPrice = round($unitPrice + $modifiersUnitTotal, 2);
            $lineSubtotal = round($quantity * $effectiveUnitPrice, 2);

            $taxRate = $product->is_taxable ? round((float) $product->tax_rate, 2) : 0.0;
            $taxType = ($hasTaxSchema && $product->relationLoaded('tax') && $product->tax !== null)
                ? (string) $product->tax->type
                : 'exclusive';

            $subtotalSum += $lineSubtotal;
            $totalQtySum += $quantity;

            $lines[] = [
                'line_index' => count($lines),
                'raw_index' => $index,
                'product_id' => $productId,
                'product_variant_id' => (int) $vu->variant->id,
                'product_variant_unit_id' => (int) $vu->id,
                'product_name' => (string) $product->name,
                'variant_name' => $vu->variant->name,
                'sku' => $vu->variant->sku,
                'unit_name' => (string) ($vu->unit?->name ?? 'Pcs'),
                'unit_code' => $vu->unit?->code,
                'conversion_value' => $conversion,
                'quantity' => $quantity,
                'base_quantity' => $baseQuantity,
                'unit_price' => $unitPrice,
                'modifiers_total' => $modifiersUnitTotal,
                'modifiers' => $selectedModifiers,
                'bundle_id' => $bundleId,
                'bundle_components' => $bundleComponents,
                'sales_discount_id' => ! empty($row['sales_discount_id']) ? (int) $row['sales_discount_id'] : null,
                'manual_discount_type' => (string) ($row['discount_type'] ?? SalesDiscountType::None->value),
                'manual_discount_value' => round(max(0.0, (float) ($row['discount_value'] ?? 0)), 2),
                'discount_type' => SalesDiscountType::None->value,
                'discount_value' => 0.0,
                'promo_discount_amount' => 0.0,
                'discount_amount' => 0.0,
                'order_discount_allocated' => 0.0,
                'tax_type' => $taxType,
                'tax_rate' => $taxRate,
                'tax_amount' => 0.0,
                'subtotal' => $lineSubtotal,
                'total' => 0.0,
                'track_stock' => (bool) $product->track_stock,
                'notes' => $row['notes'] ?? null,
                'course_number' => max(1, min(3, (int) ($row['course_number'] ?? 1))),
                'is_held_for_kitchen' => (bool) ($row['is_held_for_kitchen'] ?? false),
                'send_to_kitchen' => array_key_exists('send_to_kitchen', $row) && $row['send_to_kitchen'] !== null
                    ? (bool) $row['send_to_kitchen']
                    : (bool) ($product->send_to_kitchen ?? true),
            ];
        }

        // 2b. Resolusi Voucher (Fase 3) + Evaluasi Promo Otomatis Level Item (item_discount, bxgy, mix_match).
        $promoEvaluator = $this->promotionEvaluator ?? app(PromotionRuleEvaluator::class);
        $voucherEvaluator = $this->voucherEvaluator ?? app(VoucherRuleEvaluator::class);
        $evaluatedAt = $context['evaluated_at'] ?? null;

        $promoContext = $promoEvaluator->prepareContext(
            merchantId: $merchantId,
            branchId: $branchId,
            orderType: $orderType,
            priceListId: $priceListId,
            customerId: $customerId,
            productIds: $productIds,
            evaluatedAt: $evaluatedAt,
        );

        $resolvedVoucher = null;
        $voucherFeedback = null;
        $appliedVoucher = null;
        $skipAutoPromotions = false;

        if ($voucherCodeInput !== null) {
            $resolvedVoucher = $voucherEvaluator->resolveVoucher(
                merchantId: $merchantId,
                rawCode: $voucherCodeInput,
                branchId: $branchId,
                orderType: $orderType,
                priceListId: $priceListId,
                customerId: $customerId,
                evaluatedAt: $evaluatedAt,
            );

            if (! $resolvedVoucher['valid']) {
                if ($enforceVoucher) {
                    throw ValidationException::withMessages([
                        'voucher_code' => (string) $resolvedVoucher['message'],
                    ]);
                }
                $voucherFeedback = [
                    'valid' => false,
                    'code' => $resolvedVoucher['code'],
                    'voucher_id' => $resolvedVoucher['voucher']?->id,
                    'voucher_code_id' => $resolvedVoucher['voucher_code']?->id,
                    'name' => $resolvedVoucher['voucher']?->name,
                    'discount_amount' => 0.0,
                    'message' => (string) $resolvedVoucher['message'],
                ];
                $resolvedVoucher = null;
            } elseif (! $resolvedVoucher['allow_promo_stacking']) {
                $skipAutoPromotions = true;
            }
        }

        // Hitung simulasi promo otomatis item (dipakai normal jika tidak di-skip, atau sebagai fallback bila voucher gagal syarat keranjang).
        $autoLinePromoResult = $promoEvaluator->evaluateLinePromotions($lines, $promoContext);

        $linePromoResult = $skipAutoPromotions
            ? ['line_amounts' => [], 'applied_discounts' => [], 'applied_promotion_ids' => [], 'promo_hints' => []]
            : $autoLinePromoResult;

        $promoHints = $linePromoResult['promo_hints'];
        $appliedPromotionIds = $linePromoResult['applied_promotion_ids'];
        $linePromoSum = 0.0;
        $lineVoucherSum = 0.0;

        foreach ($linePromoResult['line_amounts'] as $idx => $promoAmt) {
            $lines[$idx]['promo_discount_amount'] = round($promoAmt, 2);
            $linePromoSum = round($linePromoSum + $promoAmt, 2);
        }
        foreach ($linePromoResult['applied_discounts'] as $promoAudit) {
            $appliedDiscounts[] = $promoAudit;
        }

        // 2b-ii. Evaluasi Voucher Level Item (jika voucher bertipe item_discount).
        $itemVoucherError = null;
        if (
            $resolvedVoucher !== null
            && $resolvedVoucher['promotion'] !== null
            && $resolvedVoucher['promotion']->promo_type->isLineLevel()
        ) {
            $taxonomy = $voucherEvaluator->ensureProductTaxonomy(
                $merchantId,
                $productIds,
                $promoContext['product_categories'] ?? [],
                $promoContext['product_brands'] ?? [],
            );

            $remainingForItemVoucher = [];
            foreach ($lines as $idx => $l) {
                $remainingForItemVoucher[$idx] = round(max(0.0, (float) $l['subtotal'] - (float) $l['promo_discount_amount']), 2);
            }

            $itemVoucherRes = $voucherEvaluator->evaluateItemVoucher(
                voucher: $resolvedVoucher['voucher'],
                voucherCode: $resolvedVoucher['voucher_code'],
                code: $resolvedVoucher['code'],
                lines: $lines,
                remainingByLine: $remainingForItemVoucher,
                productCategories: $taxonomy['product_categories'],
                productBrands: $taxonomy['product_brands'],
            );

            if ($itemVoucherRes['error'] !== null) {
                if ($enforceVoucher) {
                    throw ValidationException::withMessages([
                        'voucher_code' => $itemVoucherRes['error'],
                    ]);
                }
                $failedFeedback = [
                    'valid' => false,
                    'code' => $resolvedVoucher['code'],
                    'voucher_id' => (int) $resolvedVoucher['voucher']->id,
                    'voucher_code_id' => $resolvedVoucher['voucher_code']?->id,
                    'name' => (string) $resolvedVoucher['voucher']->name,
                    'discount_amount' => 0.0,
                    'message' => $itemVoucherRes['error'],
                ];
                if ($skipAutoPromotions) {
                    $fallback = $this->evaluate(array_merge($context, [
                        'voucher_code' => null,
                        'enforce_voucher' => false,
                    ]));
                    $fallback['voucher_feedback'] = $failedFeedback;

                    return $fallback;
                }
                $voucherFeedback = $failedFeedback;
                $resolvedVoucher = null;
            } else {
                foreach ($itemVoucherRes['line_amounts'] as $idx => $vAmt) {
                    $lines[$idx]['promo_discount_amount'] = round((float) $lines[$idx]['promo_discount_amount'] + $vAmt, 2);
                    $lineVoucherSum = round($lineVoucherSum + $vAmt, 2);
                }
                foreach ($itemVoucherRes['applied_discounts'] as $vAudit) {
                    $appliedDiscounts[] = $vAudit;
                }
                $appliedVoucher = [
                    'voucher_id' => (int) $resolvedVoucher['voucher']->id,
                    'voucher_code_id' => $resolvedVoucher['voucher_code']?->id,
                    'code_used' => $resolvedVoucher['code'],
                    'discount_amount' => $lineVoucherSum,
                ];
                $voucherFeedback = [
                    'valid' => true,
                    'code' => $resolvedVoucher['code'],
                    'voucher_id' => (int) $resolvedVoucher['voucher']->id,
                    'voucher_code_id' => $resolvedVoucher['voucher_code']?->id,
                    'name' => (string) $resolvedVoucher['voucher']->name,
                    'discount_amount' => $lineVoucherSum,
                    'message' => "Voucher '{$resolvedVoucher['voucher']->name}' berhasil diterapkan.",
                ];
            }
        }

        // 2c. Evaluasi Diskon Manual/Preset Level Item (berjalan di atas sisa nilai setelah promo item).
        $itemDiscountSum = 0.0;
        foreach ($lines as $idx => $line) {
            $rawIndex = (int) $line['raw_index'];
            $lineSubtotal = (float) $line['subtotal'];
            $linePromoAmt = (float) $line['promo_discount_amount'];
            $remainingAfterPromo = round(max(0.0, $lineSubtotal - $linePromoAmt), 2);

            $itemPresetId = $line['sales_discount_id'];
            $itemDiscountType = SalesDiscountType::None->value;
            $itemDiscountValue = 0.0;
            $manualItemDiscountAmount = 0.0;

            if ($itemPresetId !== null) {
                /** @var SalesDiscount|null $preset */
                $preset = $presetsById->get($itemPresetId);
                if (! $preset) {
                    throw ValidationException::withMessages([
                        "items.{$rawIndex}.sales_discount_id" => 'Preset diskon item tidak ditemukan atau tidak aktif.',
                    ]);
                }
                if (! $preset->scope->supportsItem()) {
                    throw ValidationException::withMessages([
                        "items.{$rawIndex}.sales_discount_id" => "Preset diskon '{$preset->name}' hanya berlaku untuk tingkat nota, bukan per item.",
                    ]);
                }
                if (! $preset->appliesToBranch($branchId)) {
                    throw ValidationException::withMessages([
                        "items.{$rawIndex}.sales_discount_id" => "Preset diskon '{$preset->name}' tidak berlaku pada cabang ini.",
                    ]);
                }
                if (! $preset->appliesToOrderType($orderType->value)) {
                    throw ValidationException::withMessages([
                        "items.{$rawIndex}.sales_discount_id" => "Preset diskon '{$preset->name}' tidak berlaku untuk tipe pesanan ini.",
                    ]);
                }

                $itemDiscountType = $preset->discount_type->value;
                $itemDiscountValue = round((float) $preset->discount_value, 2);
                $manualItemDiscountAmount = $this->calculateDiscount(
                    $remainingAfterPromo,
                    $itemDiscountType,
                    $itemDiscountValue,
                    $preset->max_discount_amount !== null ? (float) $preset->max_discount_amount : null,
                );

                if ($manualItemDiscountAmount > 0) {
                    $hasAnyManualDiscount = true;
                    if ($preset->requires_pin) {
                        $presetRequiresPin = true;
                    }
                    if ($preset->requires_reason) {
                        $presetRequiresReason = true;
                    }
                    $appliedDiscounts[] = [
                        'line_index' => (int) $line['line_index'],
                        'source_type' => TransactionDiscountSource::ManualPreset->value,
                        'source_id' => (int) $preset->id,
                        'source_code' => (string) $preset->code,
                        'name' => (string) $preset->name,
                        'scope' => 'item',
                        'discount_type' => $itemDiscountType,
                        'discount_value' => $itemDiscountValue,
                        'discount_amount' => $manualItemDiscountAmount,
                        'metadata' => [
                            'product_name' => (string) $line['product_name'],
                            'max_discount_amount' => $preset->max_discount_amount !== null ? (float) $preset->max_discount_amount : null,
                        ],
                    ];
                }
            } else {
                $itemDiscountType = (string) $line['manual_discount_type'];
                $itemDiscountValue = (float) $line['manual_discount_value'];
                if ($itemDiscountType === SalesDiscountType::Percentage->value) {
                    $itemDiscountValue = min($itemDiscountValue, 100.0);
                }
                $manualItemDiscountAmount = $this->calculateDiscount($remainingAfterPromo, $itemDiscountType, $itemDiscountValue);

                if ($manualItemDiscountAmount > 0) {
                    $hasAdHocDiscount = true;
                    $hasAnyManualDiscount = true;
                    $appliedDiscounts[] = [
                        'line_index' => (int) $line['line_index'],
                        'source_type' => TransactionDiscountSource::ManualAdHoc->value,
                        'source_id' => null,
                        'source_code' => null,
                        'name' => 'Diskon Manual Item — '.(string) $line['product_name'],
                        'scope' => 'item',
                        'discount_type' => $itemDiscountType,
                        'discount_value' => $itemDiscountValue,
                        'discount_amount' => $manualItemDiscountAmount,
                        'metadata' => [
                            'product_name' => (string) $line['product_name'],
                        ],
                    ];
                }
            }

            $totalLineDisc = round(min($lineSubtotal, $linePromoAmt + $manualItemDiscountAmount), 2);
            $lines[$idx]['discount_type'] = $manualItemDiscountAmount > 0
                ? $itemDiscountType
                : ($linePromoAmt > 0 ? SalesDiscountType::Fixed->value : SalesDiscountType::None->value);
            $lines[$idx]['discount_value'] = $manualItemDiscountAmount > 0
                ? $itemDiscountValue
                : ($linePromoAmt > 0 ? $linePromoAmt : 0.0);
            $lines[$idx]['discount_amount'] = $totalLineDisc;

            $manualItemDiscountSum = round($manualItemDiscountSum + $manualItemDiscountAmount, 2);
            $itemDiscountSum = round($itemDiscountSum + $totalLineDisc, 2);
        }

        $subtotalSum = round($subtotalSum, 2);
        $itemDiscountSum = round($itemDiscountSum, 2);
        $netBeforeOrderDiscount = round(max(0.0, $subtotalSum - $itemDiscountSum), 2);

        // 3a. Evaluasi Promo Otomatis Level Nota (order_discount) & Voucher Level Nota (Fase 3).
        $hasManualOrderIntent = $orderDiscountId !== null
            || ($orderDiscountType !== SalesDiscountType::None->value && $orderDiscountValue > 0);
        $orderPromoResult = $skipAutoPromotions
            ? ['order_discount_amount' => 0.0, 'applied_discounts' => [], 'applied_promotion_ids' => [], 'promo_hints' => []]
            : $promoEvaluator->evaluateOrderPromotions(
                netBeforeOrderDiscount: $netBeforeOrderDiscount,
                totalQty: $totalQtySum,
                hasManualOrderDiscount: $hasManualOrderIntent,
                promoContext: $promoContext,
            );
        $orderPromoDiscountAmount = round($orderPromoResult['order_discount_amount'], 2);

        $orderVoucherDiscountAmount = 0.0;
        if (
            $resolvedVoucher !== null
            && $resolvedVoucher['promotion'] !== null
            && ! $resolvedVoucher['promotion']->promo_type->isLineLevel()
        ) {
            $remainingForOrderVoucher = round(max(0.0, $netBeforeOrderDiscount - $orderPromoDiscountAmount), 2);
            $orderVoucherRes = $voucherEvaluator->evaluateOrderVoucher(
                voucher: $resolvedVoucher['voucher'],
                voucherCode: $resolvedVoucher['voucher_code'],
                code: $resolvedVoucher['code'],
                netBeforeOrderDiscount: $netBeforeOrderDiscount,
                totalQty: $totalQtySum,
                remainingForVoucher: $remainingForOrderVoucher,
            );

            if ($orderVoucherRes['error'] !== null) {
                if ($enforceVoucher) {
                    throw ValidationException::withMessages([
                        'voucher_code' => $orderVoucherRes['error'],
                    ]);
                }
                $failedFeedback = [
                    'valid' => false,
                    'code' => $resolvedVoucher['code'],
                    'voucher_id' => (int) $resolvedVoucher['voucher']->id,
                    'voucher_code_id' => $resolvedVoucher['voucher_code']?->id,
                    'name' => (string) $resolvedVoucher['voucher']->name,
                    'discount_amount' => 0.0,
                    'message' => $orderVoucherRes['error'],
                ];
                // Jika voucher nota gagal syarat pada preview dan promo otomatis sempat di-skip, evaluasi ulang penuh tanpa voucher.
                if ($skipAutoPromotions) {
                    $fallback = $this->evaluate(array_merge($context, [
                        'voucher_code' => null,
                        'enforce_voucher' => false,
                    ]));
                    $fallback['voucher_feedback'] = $failedFeedback;

                    return $fallback;
                }
                $voucherFeedback = $failedFeedback;
            } else {
                $orderVoucherDiscountAmount = round($orderVoucherRes['order_discount_amount'], 2);
                foreach ($orderVoucherRes['applied_discounts'] as $vAudit) {
                    $appliedDiscounts[] = $vAudit;
                }
                $appliedVoucher = [
                    'voucher_id' => (int) $resolvedVoucher['voucher']->id,
                    'voucher_code_id' => $resolvedVoucher['voucher_code']?->id,
                    'code_used' => $resolvedVoucher['code'],
                    'discount_amount' => $orderVoucherDiscountAmount,
                ];
                $voucherFeedback = [
                    'valid' => true,
                    'code' => $resolvedVoucher['code'],
                    'voucher_id' => (int) $resolvedVoucher['voucher']->id,
                    'voucher_code_id' => $resolvedVoucher['voucher_code']?->id,
                    'name' => (string) $resolvedVoucher['voucher']->name,
                    'discount_amount' => $orderVoucherDiscountAmount,
                    'message' => "Voucher '{$resolvedVoucher['voucher']->name}' berhasil diterapkan.",
                ];
            }
        }

        // Jika voucher non-stacking aktif, beri info ramah bila promo otomatis yang dilewati sebenarnya lebih besar.
        if ($skipAutoPromotions && $appliedVoucher !== null) {
            $shadowAutoLine = round(array_sum($autoLinePromoResult['line_amounts'] ?? []), 2);
            $shadowOrderEval = $promoEvaluator->evaluateOrderPromotions(
                netBeforeOrderDiscount: round(max(0.0, $subtotalSum - $shadowAutoLine), 2),
                totalQty: $totalQtySum,
                hasManualOrderDiscount: $hasManualOrderIntent,
                promoContext: $promoContext,
            );
            $shadowAutoTotal = round($shadowAutoLine + (float) $shadowOrderEval['order_discount_amount'], 2);
            if ($shadowAutoTotal > (float) $appliedVoucher['discount_amount']) {
                $policyWarnings[] = 'Info: Promo otomatis yang sedang aktif sebenarnya memberi potongan lebih besar (Rp '.number_format($shadowAutoTotal, 0, ',', '.').').';
            }
        }

        foreach ($orderPromoResult['applied_discounts'] as $orderPromoAudit) {
            $appliedDiscounts[] = $orderPromoAudit;
        }
        foreach ($orderPromoResult['applied_promotion_ids'] as $pid) {
            $appliedPromotionIds[] = $pid;
        }
        foreach ($orderPromoResult['promo_hints'] as $hint) {
            $promoHints[] = $hint;
        }
        $appliedPromotionIds = array_values(array_unique($appliedPromotionIds));
        $promoHints = array_slice(array_values(array_unique($promoHints)), 0, 2);

        // 3b. Evaluasi Diskon Manual/Preset Level Nota (berjalan di atas sisa setelah promo nota & voucher nota).
        $netBeforeManualOrderDiscount = round(max(0.0, $netBeforeOrderDiscount - $orderPromoDiscountAmount - $orderVoucherDiscountAmount), 2);
        $resolvedOrderDiscountType = SalesDiscountType::None->value;
        $resolvedOrderDiscountValue = 0.0;
        $manualOrderDiscountAmount = 0.0;

        if ($orderDiscountId !== null) {
            /** @var SalesDiscount|null $orderPreset */
            $orderPreset = $presetsById->get($orderDiscountId);
            if (! $orderPreset) {
                throw ValidationException::withMessages([
                    'order_discount_id' => 'Preset diskon nota tidak ditemukan atau tidak aktif.',
                ]);
            }
            if (! $orderPreset->scope->supportsOrder()) {
                throw ValidationException::withMessages([
                    'order_discount_id' => "Preset diskon '{$orderPreset->name}' hanya berlaku untuk per item, bukan tingkat nota.",
                ]);
            }
            if (! $orderPreset->appliesToBranch($branchId)) {
                throw ValidationException::withMessages([
                    'order_discount_id' => "Preset diskon '{$orderPreset->name}' tidak berlaku pada cabang ini.",
                ]);
            }
            if (! $orderPreset->appliesToOrderType($orderType->value)) {
                throw ValidationException::withMessages([
                    'order_discount_id' => "Preset diskon '{$orderPreset->name}' tidak berlaku untuk tipe pesanan ini.",
                ]);
            }

            $minOrder = $orderPreset->min_order_amount !== null ? (float) $orderPreset->min_order_amount : 0.0;
            if ($minOrder > 0 && $netBeforeOrderDiscount < $minOrder) {
                $formattedMin = number_format($minOrder, 0, ',', '.');
                $msg = "Preset diskon '{$orderPreset->name}' memerlukan minimal belanja Rp {$formattedMin}.";
                if ($enforceGuardrails) {
                    throw ValidationException::withMessages(['order_discount_id' => $msg]);
                }
                $policyWarnings[] = $msg;
            } else {
                $resolvedOrderDiscountType = $orderPreset->discount_type->value;
                $resolvedOrderDiscountValue = round((float) $orderPreset->discount_value, 2);
                $manualOrderDiscountAmount = $this->calculateDiscount(
                    $netBeforeManualOrderDiscount,
                    $resolvedOrderDiscountType,
                    $resolvedOrderDiscountValue,
                    $orderPreset->max_discount_amount !== null ? (float) $orderPreset->max_discount_amount : null,
                );

                if ($manualOrderDiscountAmount > 0) {
                    $hasAnyManualDiscount = true;
                    if ($orderPreset->requires_pin) {
                        $presetRequiresPin = true;
                    }
                    if ($orderPreset->requires_reason) {
                        $presetRequiresReason = true;
                    }
                    $appliedDiscounts[] = [
                        'line_index' => null,
                        'source_type' => TransactionDiscountSource::ManualPreset->value,
                        'source_id' => (int) $orderPreset->id,
                        'source_code' => (string) $orderPreset->code,
                        'name' => (string) $orderPreset->name,
                        'scope' => 'order',
                        'discount_type' => $resolvedOrderDiscountType,
                        'discount_value' => $resolvedOrderDiscountValue,
                        'discount_amount' => $manualOrderDiscountAmount,
                        'metadata' => [
                            'max_discount_amount' => $orderPreset->max_discount_amount !== null ? (float) $orderPreset->max_discount_amount : null,
                            'min_order_amount' => $orderPreset->min_order_amount !== null ? (float) $orderPreset->min_order_amount : null,
                        ],
                    ];
                }
            }
        } else {
            $resolvedOrderDiscountType = $orderDiscountType;
            $resolvedOrderDiscountValue = round(max(0.0, $orderDiscountValue), 2);
            if ($resolvedOrderDiscountType === SalesDiscountType::Percentage->value) {
                $resolvedOrderDiscountValue = min($resolvedOrderDiscountValue, 100.0);
            }
            $manualOrderDiscountAmount = $this->calculateDiscount($netBeforeManualOrderDiscount, $resolvedOrderDiscountType, $resolvedOrderDiscountValue);

            if ($manualOrderDiscountAmount > 0) {
                $hasAdHocDiscount = true;
                $hasAnyManualDiscount = true;
                $appliedDiscounts[] = [
                    'line_index' => null,
                    'source_type' => TransactionDiscountSource::ManualAdHoc->value,
                    'source_id' => null,
                    'source_code' => null,
                    'name' => 'Diskon Manual Nota',
                    'scope' => 'order',
                    'discount_type' => $resolvedOrderDiscountType,
                    'discount_value' => $resolvedOrderDiscountValue,
                    'discount_amount' => $manualOrderDiscountAmount,
                    'metadata' => null,
                ];
            }
        }

        $orderDiscountAmount = round($orderPromoDiscountAmount + $orderVoucherDiscountAmount + $manualOrderDiscountAmount, 2);
        $promoDiscountTotal = round($linePromoSum + $orderPromoDiscountAmount, 2);
        $voucherDiscountTotal = round($lineVoucherSum + $orderVoucherDiscountAmount, 2);
        $manualDiscountTotal = round($manualItemDiscountSum + $manualOrderDiscountAmount, 2);
        $totalDiscountAmount = round($itemDiscountSum + $orderDiscountAmount, 2);

        // 4. Alokasi Pro-Rata Diskon Nota ke setiap baris item sebelum hitung pajak (Pre-Tax DPP akurat).
        $this->allocateOrderDiscountProRata($lines, $netBeforeOrderDiscount, $orderDiscountAmount);

        // 5. Hitung Pajak per item & Service Charge.
        $exclusiveTaxSum = 0.0;
        $inclusiveTaxSum = 0.0;
        $maxTaxRate = 0.0;

        foreach ($lines as $idx => $line) {
            $lineNetAfterItem = round(max(0.0, (float) $line['subtotal'] - (float) $line['discount_amount']), 2);
            $taxableBase = round(max(0.0, $lineNetAfterItem - (float) $line['order_discount_allocated']), 2);
            $taxRate = (float) $line['tax_rate'];
            $taxType = (string) $line['tax_type'];

            if ($taxRate > $maxTaxRate) {
                $maxTaxRate = $taxRate;
            }

            if ($taxRate > 0 && $taxType === 'inclusive') {
                $lineTaxAmount = round($taxableBase - ($taxableBase / (1 + ($taxRate / 100))), 2);
                $lineTotal = $taxableBase;
                $inclusiveTaxSum += $lineTaxAmount;
            } else {
                $lineTaxAmount = $taxRate > 0 ? round($taxableBase * ($taxRate / 100), 2) : 0.0;
                $lineTotal = round($taxableBase + $lineTaxAmount, 2);
                $exclusiveTaxSum += $lineTaxAmount;
            }

            $lines[$idx]['tax_amount'] = $lineTaxAmount;
            $lines[$idx]['total'] = $lineTotal;
        }

        $netAfterAllDiscounts = round(max(0.0, $subtotalSum - $totalDiscountAmount), 2);
        $normalizedServiceChargeRate = round(max(0.0, min(100.0, $serviceChargeRate)), 2);
        $serviceChargeAmount = $normalizedServiceChargeRate > 0
            ? round($netAfterAllDiscounts * ($normalizedServiceChargeRate / 100), 2)
            : 0.0;

        // Praktik F&B (PB1): jika ada service charge dan item kena pajak, pajak dikenakan pula atas service charge.
        $serviceChargeTax = ($serviceChargeAmount > 0 && $maxTaxRate > 0)
            ? round($serviceChargeAmount * ($maxTaxRate / 100), 2)
            : 0.0;

        $taxSum = round($exclusiveTaxSum + $inclusiveTaxSum + $serviceChargeTax, 2);
        $grandTotal = round(max(0.0, $netAfterAllDiscounts + $serviceChargeAmount + $exclusiveTaxSum + $serviceChargeTax), 2);

        // 6. Evaluasi Guardrail Kebijakan Diskon & Otorisasi PIN Supervisor (hanya menilai diskon manual/preset, bukan promo otomatis).
        $guardrail = $this->evaluateDiscountGuardrails(
            merchantId: $merchantId,
            subtotal: $subtotalSum,
            totalDiscountAmount: $manualDiscountTotal,
            hasAdHocDiscount: $hasAdHocDiscount,
            hasAnyManualDiscount: $hasAnyManualDiscount,
            presetRequiresPin: $presetRequiresPin,
            presetRequiresReason: $presetRequiresReason,
            discountPolicy: $discountPolicy,
            actingUser: $actingUser,
            reasonCodeId: $reasonCodeId,
            reasonNote: $reasonNote,
            supervisorPin: $supervisorPin,
            enforce: $enforceGuardrails,
        );

        foreach ($guardrail['warnings'] as $warning) {
            $policyWarnings[] = $warning;
        }

        // Lampirkan metadata audit (reason & authorizer) hanya ke baris diskon manual/preset.
        foreach ($appliedDiscounts as $k => $disc) {
            $isManualRow = in_array($disc['source_type'] ?? '', [
                TransactionDiscountSource::ManualAdHoc->value,
                TransactionDiscountSource::ManualPreset->value,
            ], true);
            $appliedDiscounts[$k]['reason_code_id'] = $isManualRow ? $guardrail['resolved_reason_code_id'] : null;
            $appliedDiscounts[$k]['reason_note'] = $isManualRow ? $guardrail['resolved_reason_note'] : null;
            $appliedDiscounts[$k]['authorized_by'] = $isManualRow ? $guardrail['authorized_by'] : null;
        }

        return [
            'lines' => $lines,
            'applied_discounts' => $appliedDiscounts,
            'applied_promotion_ids' => $appliedPromotionIds,
            'applied_voucher' => $appliedVoucher,
            'voucher_feedback' => $voucherFeedback,
            'voucher_discount_amount' => $voucherDiscountTotal,
            'promo_hints' => $promoHints,
            'promo_discount_amount' => $promoDiscountTotal,
            'subtotal' => $subtotalSum,
            'item_discount_amount' => $itemDiscountSum,
            'order_discount_id' => $orderDiscountId,
            'order_discount_type' => $resolvedOrderDiscountType,
            'order_discount_value' => $resolvedOrderDiscountValue,
            'order_discount_amount' => $orderDiscountAmount,
            'total_discount_amount' => $totalDiscountAmount,
            'service_charge_rate' => $normalizedServiceChargeRate,
            'service_charge_amount' => $serviceChargeAmount,
            'tax_amount' => $taxSum,
            'grand_total' => $grandTotal,
            'requires_supervisor_pin' => $guardrail['requires_supervisor_pin'],
            'requires_discount_reason' => $guardrail['requires_discount_reason'],
            'authorized_by' => $guardrail['authorized_by'],
            'policy_warnings' => array_values(array_unique($policyWarnings)),
        ];
    }

    /**
     * Alokasikan diskon nota secara proporsional ke tiap baris item berdasarkan bobot nilai bersih item,
     * memastikan jumlah alokasi persis sama dengan orderDiscountAmount hingga 2 desimal.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function allocateOrderDiscountProRata(array &$lines, float $netBeforeOrderDiscount, float $orderDiscountAmount): void
    {
        if ($orderDiscountAmount <= 0.0 || $netBeforeOrderDiscount <= 0.0 || empty($lines)) {
            return;
        }

        $allocatedSum = 0.0;
        $largestIdx = 0;
        $largestNet = -1.0;

        foreach ($lines as $idx => $line) {
            $lineNet = round(max(0.0, (float) $line['subtotal'] - (float) $line['discount_amount']), 2);
            if ($lineNet > $largestNet) {
                $largestNet = $lineNet;
                $largestIdx = $idx;
            }

            $share = $lineNet > 0
                ? round($orderDiscountAmount * ($lineNet / $netBeforeOrderDiscount), 2)
                : 0.0;
            $share = min($lineNet, $share);

            $lines[$idx]['order_discount_allocated'] = $share;
            $allocatedSum = round($allocatedSum + $share, 2);
        }

        $residual = round($orderDiscountAmount - $allocatedSum, 2);
        if (abs($residual) >= 0.01) {
            // Sesuaikan selisih pembulatan pada item bernilai bersih terbesar (atau yang punya ruang cukup).
            $targetIdx = $largestIdx;
            $targetLineNet = round(max(0.0, (float) $lines[$targetIdx]['subtotal'] - (float) $lines[$targetIdx]['discount_amount']), 2);
            $adjusted = round((float) $lines[$targetIdx]['order_discount_allocated'] + $residual, 2);

            if ($adjusted >= 0.0 && $adjusted <= $targetLineNet) {
                $lines[$targetIdx]['order_discount_allocated'] = $adjusted;
            } else {
                // Fallback distribusi selisih jika residual melebihi ruang item terbesar.
                foreach ($lines as $idx => $line) {
                    if (abs($residual) < 0.01) {
                        break;
                    }
                    $lineNet = round(max(0.0, (float) $line['subtotal'] - (float) $line['discount_amount']), 2);
                    $cur = (float) $line['order_discount_allocated'];
                    if ($residual > 0) {
                        $room = round($lineNet - $cur, 2);
                        $take = min($residual, $room);
                        $lines[$idx]['order_discount_allocated'] = round($cur + $take, 2);
                        $residual = round($residual - $take, 2);
                    } else {
                        $give = min(abs($residual), $cur);
                        $lines[$idx]['order_discount_allocated'] = round($cur - $give, 2);
                        $residual = round($residual + $give, 2);
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $discountPolicy
     * @return array{
     *   requires_supervisor_pin: bool,
     *   requires_discount_reason: bool,
     *   authorized_by: ?int,
     *   resolved_reason_code_id: ?int,
     *   resolved_reason_note: ?string,
     *   warnings: array<int, string>
     * }
     */
    private function evaluateDiscountGuardrails(
        int $merchantId,
        float $subtotal,
        float $totalDiscountAmount,
        bool $hasAdHocDiscount,
        bool $hasAnyManualDiscount,
        bool $presetRequiresPin,
        bool $presetRequiresReason,
        array $discountPolicy,
        ?User $actingUser,
        ?int $reasonCodeId,
        ?string $reasonNote,
        ?string $supervisorPin,
        bool $enforce,
    ): array {
        $warnings = [];
        if (! $hasAnyManualDiscount) {
            return [
                'requires_supervisor_pin' => false,
                'requires_discount_reason' => false,
                'authorized_by' => null,
                'resolved_reason_code_id' => null,
                'resolved_reason_note' => null,
                'warnings' => [],
            ];
        }

        $allowAdHoc = array_key_exists('allow_manual_ad_hoc_discount', $discountPolicy)
            ? (bool) $discountPolicy['allow_manual_ad_hoc_discount']
            : true;
        $maxPercent = isset($discountPolicy['max_cashier_discount_percent']) && $discountPolicy['max_cashier_discount_percent'] !== null
            ? (float) $discountPolicy['max_cashier_discount_percent']
            : null;
        $maxAmount = isset($discountPolicy['max_cashier_discount_amount']) && $discountPolicy['max_cashier_discount_amount'] !== null
            ? (float) $discountPolicy['max_cashier_discount_amount']
            : null;
        $policyRequiresReason = (bool) ($discountPolicy['require_reason_for_manual_discount'] ?? false);

        $hasPermissionTables = SchemaCache::hasTable('roles') && SchemaCache::hasTable('permissions');
        $userCanOverride = $actingUser !== null && $hasPermissionTables && (
            (method_exists($actingUser, 'hasRole') && $actingUser->hasRole('owner'))
            || (method_exists($actingUser, 'can') && $actingUser->can('sales.discount.override'))
        );

        $requiresPin = false;
        if ($presetRequiresPin) {
            $requiresPin = true;
            $warnings[] = 'Preset diskon yang dipilih memerlukan otorisasi PIN Supervisor.';
        }

        if ($hasAdHocDiscount && ! $allowAdHoc) {
            if (! $userCanOverride) {
                $requiresPin = true;
                $warnings[] = 'Diskon manual bebas dinonaktifkan pada cabang ini — diperlukan otorisasi PIN Supervisor.';
            }
        }

        if ($hasAnyManualDiscount && $totalDiscountAmount > 0 && ! $userCanOverride) {
            $effectivePercent = $subtotal > 0 ? round(($totalDiscountAmount / $subtotal) * 100, 2) : 0.0;

            if ($maxPercent !== null && $effectivePercent > $maxPercent) {
                $requiresPin = true;
                $warnings[] = "Total diskon ({$effectivePercent}%) melebihi batas kasir ({$maxPercent}%) — diperlukan PIN Supervisor.";
            }

            if ($maxAmount !== null && $totalDiscountAmount > $maxAmount) {
                $requiresPin = true;
                $formattedMax = number_format($maxAmount, 0, ',', '.');
                $warnings[] = "Nominal diskon melebihi batas kasir (Rp {$formattedMax}) — diperlukan PIN Supervisor.";
            }
        }

        // Validasi ReasonCode jika dikirim
        $resolvedReasonCodeId = null;
        $reasonCodeRequiresApproval = false;
        $reasonCodeRequiresNote = false;
        if ($reasonCodeId !== null && SchemaCache::hasTable('reason_codes')) {
            $rc = DB::table('reason_codes')
                ->where('id', $reasonCodeId)
                ->where('merchant_id', $merchantId)
                ->where('category', ReasonCategory::DiscountOverride->value)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->first(['id', 'requires_note', 'requires_approval']);

            if (! $rc) {
                throw ValidationException::withMessages([
                    'discount_reason_code_id' => 'Alasan diskon tidak ditemukan atau tidak aktif.',
                ]);
            }

            $resolvedReasonCodeId = (int) $rc->id;
            $reasonCodeRequiresNote = (bool) $rc->requires_note;
            $reasonCodeRequiresApproval = (bool) $rc->requires_approval;

            if ($reasonCodeRequiresApproval) {
                $requiresPin = true;
                $warnings[] = 'Alasan diskon yang dipilih memerlukan persetujuan PIN Supervisor.';
            }
        }

        $requiresReason = $hasAnyManualDiscount && ($presetRequiresReason || $policyRequiresReason);
        if ($requiresReason && $resolvedReasonCodeId === null && $reasonNote === null) {
            $warnings[] = 'Alasan pemberian diskon wajib diisi.';
        }

        $authorizedBy = null;

        if ($enforce && $hasAnyManualDiscount) {
            if ($requiresReason && $resolvedReasonCodeId === null && $reasonNote === null) {
                throw ValidationException::withMessages([
                    'discount_reason_note' => 'Alasan pemberian diskon wajib dipilih atau diisi.',
                ]);
            }

            if ($reasonCodeRequiresNote && $reasonNote === null) {
                throw ValidationException::withMessages([
                    'discount_reason_note' => 'Catatan tambahan wajib diisi untuk alasan diskon yang dipilih.',
                ]);
            }

            if ($requiresPin) {
                $approver = $this->posPinService->authorizeSupervisorAction(
                    merchantId: $merchantId,
                    pin: $supervisorPin,
                    actingUser: $actingUser,
                    requiredPermissions: ['sales.discount.override', 'sales.void', 'sales.shift.manage'],
                    actionLabel: 'memberikan diskon yang memerlukan otorisasi',
                );
                $authorizedBy = $approver ? (int) $approver->id : null;
            }
        }

        return [
            'requires_supervisor_pin' => $requiresPin,
            'requires_discount_reason' => $requiresReason,
            'authorized_by' => $authorizedBy,
            'resolved_reason_code_id' => $resolvedReasonCodeId,
            'resolved_reason_note' => $reasonNote,
            'warnings' => $warnings,
        ];
    }

    private function calculateDiscount(float $baseAmount, string $type, float $value, ?float $maxCap = null): float
    {
        if ($baseAmount <= 0 || $value <= 0) {
            return 0.0;
        }

        $amount = match ($type) {
            SalesDiscountType::Percentage->value => round(min($baseAmount, $baseAmount * (min($value, 100.0) / 100)), 2),
            SalesDiscountType::Fixed->value => round(min($baseAmount, $value), 2),
            default => 0.0,
        };

        if ($maxCap !== null && $maxCap > 0 && $amount > $maxCap) {
            $amount = round(min($baseAmount, $maxCap), 2);
        }

        return $amount;
    }

    /**
     * Validasi & resolusi komponen Paket/Combo beserta harga efektif (fixed_price vs sum_minus_discount + upcharge).
     *
     * @param  array<int, array<string, mixed>>  $rawSelections
     * @param  array<int, array<string, mixed>>  $componentPricesByUnitId
     * @param  array<int, bool>  $componentSoldOutVariantMap
     * @return array{unit_price: float, components: array<int, array<string, mixed>>}
     */
    private function resolveBundleLine(
        ProductBundle $bundle,
        string $productName,
        int $lineIndex,
        float $lineQuantity,
        float $baseBundleUnitPrice,
        array $rawSelections,
        array $componentPricesByUnitId,
        bool $checkSoldOut,
        array $componentSoldOutVariantMap,
    ): array {
        $pickedItems = []; // list of ['item' => ProductBundleItem, 'group_name' => ?string]

        if ($bundle->bundle_type === BundleType::Fixed) {
            $fixedItems = $bundle->items->filter(fn ($i) => $i->product_bundle_group_id === null)->values();
            if ($fixedItems->isEmpty()) {
                throw ValidationException::withMessages([
                    "items.{$lineIndex}.product_variant_unit_id" => "Paket '{$productName}' belum memiliki komponen isi.",
                ]);
            }
            foreach ($fixedItems as $fi) {
                $pickedItems[] = ['item' => $fi, 'group_name' => null];
            }
        } else {
            $groupsById = $bundle->groups->keyBy('id');
            $itemsById = $bundle->items->keyBy('id');
            $pickedCountByGroup = [];

            foreach ($rawSelections as $sIdx => $sel) {
                $groupId = (int) ($sel['product_bundle_group_id'] ?? 0);
                $itemId = (int) ($sel['product_bundle_item_id'] ?? 0);

                $group = $groupsById->get($groupId);
                $opt = $itemsById->get($itemId);

                if (! $group || ! $opt || (int) $opt->product_bundle_group_id !== $groupId) {
                    throw ValidationException::withMessages([
                        "items.{$lineIndex}.bundle_selections.{$sIdx}" => "Pilihan isi paket untuk '{$productName}' tidak valid.",
                    ]);
                }

                $pickedCountByGroup[$groupId] = ($pickedCountByGroup[$groupId] ?? 0) + 1;
                $pickedItems[] = ['item' => $opt, 'group_name' => (string) $group->name];
            }

            foreach ($bundle->groups as $group) {
                $gId = (int) $group->id;
                $picked = (int) ($pickedCountByGroup[$gId] ?? 0);
                if ($picked < (int) $group->min_select) {
                    throw ValidationException::withMessages([
                        "items.{$lineIndex}.bundle_selections" => "Grup '{$group->name}' pada paket '{$productName}' wajib memilih minimal {$group->min_select} opsi.",
                    ]);
                }
                if ($picked > (int) $group->max_select) {
                    throw ValidationException::withMessages([
                        "items.{$lineIndex}.bundle_selections" => "Grup '{$group->name}' pada paket '{$productName}' maksimal memilih {$group->max_select} opsi.",
                    ]);
                }
            }
        }

        $components = [];
        $componentsSum = 0.0;
        $upchargeSum = 0.0;

        foreach ($pickedItems as $entry) {
            $bundleItem = $entry['item'];
            $vu = $bundleItem->variantUnit;
            $variant = $bundleItem->variant;
            $compProduct = $variant?->product;

            if (! $vu || ! $variant || ! $compProduct || ! $compProduct->is_active || ! $variant->is_active) {
                throw ValidationException::withMessages([
                    "items.{$lineIndex}.bundle_selections" => "Salah satu produk komponen pada paket '{$productName}' sudah tidak aktif.",
                ]);
            }

            $compVariantId = (int) $bundleItem->product_variant_id;
            if ($checkSoldOut && isset($componentSoldOutVariantMap[$compVariantId])) {
                throw ValidationException::withMessages([
                    "items.{$lineIndex}.bundle_selections" => "Komponen paket \"{$compProduct->name}\" sedang ditandai Habis Hari Ini (86) pada cabang ini.",
                ]);
            }

            $perBundleQty = round((float) $bundleItem->quantity, 4);
            $conversion = max(0.0001, (float) $vu->conversion_value);
            $totalCompQty = round($perBundleQty * $lineQuantity, 4);
            $totalBaseQty = round($totalCompQty * $conversion, 4);
            $upcharge = round((float) $bundleItem->upcharge_amount, 2);

            $compUnitId = (int) $vu->id;
            $compResolvedPrice = isset($componentPricesByUnitId[$compUnitId]['price'])
                ? round((float) $componentPricesByUnitId[$compUnitId]['price'], 2)
                : round((float) $vu->default_price, 2);

            $componentsSum += $compResolvedPrice * $perBundleQty;
            $upchargeSum += $upcharge;

            $components[] = [
                'product_bundle_group_id' => $bundleItem->product_bundle_group_id ? (int) $bundleItem->product_bundle_group_id : null,
                'product_bundle_item_id' => (int) $bundleItem->id,
                'group_name' => $entry['group_name'],
                'product_id' => (int) $compProduct->id,
                'product_variant_id' => $compVariantId,
                'product_variant_unit_id' => $compUnitId,
                'product_name' => (string) $compProduct->name,
                'variant_name' => $variant->name,
                'unit_name' => (string) ($vu->unit?->name ?? 'Pcs'),
                'conversion_value' => $conversion,
                'per_bundle_quantity' => $perBundleQty,
                'quantity' => $totalCompQty,
                'base_quantity' => $totalBaseQty,
                'upcharge_amount' => $upcharge,
                'track_stock' => (bool) $compProduct->track_stock,
            ];
        }

        $componentsSum = round($componentsSum, 2);
        $upchargeSum = round($upchargeSum, 2);

        if ($bundle->pricing_mode === BundlePricingMode::SumMinusDiscount) {
            $bundleDiscType = match ((string) ($bundle->discount_type ?? '')) {
                'percentage' => SalesDiscountType::Percentage->value,
                'fixed' => SalesDiscountType::Fixed->value,
                default => SalesDiscountType::None->value,
            };
            $bundleDiscAmt = $this->calculateDiscount($componentsSum, $bundleDiscType, (float) $bundle->discount_value);
            $resolvedUnitPrice = round(max(0.0, $componentsSum - $bundleDiscAmt) + $upchargeSum, 2);
        } else {
            $resolvedUnitPrice = round(max(0.0, $baseBundleUnitPrice) + $upchargeSum, 2);
        }

        return [
            'unit_price' => $resolvedUnitPrice,
            'components' => $components,
        ];
    }
}
