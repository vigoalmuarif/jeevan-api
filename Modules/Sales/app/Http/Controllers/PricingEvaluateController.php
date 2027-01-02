<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Helpers\SchemaCache;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Enums\SalesOrderType;
use Modules\Sales\Http\Requests\EvaluatePricingRequest;
use Modules\Sales\Services\PosCatalogService;
use Modules\Sales\Services\PosConfigResolver;
use Modules\Sales\Services\Pricing\PricingPipelineService;

class PricingEvaluateController extends Controller
{
    public function __construct(
        private readonly PricingPipelineService $pricingPipeline,
        private readonly PosCatalogService $catalogService,
        private readonly PosConfigResolver $configResolver,
    ) {}

    public function evaluate(EvaluatePricingRequest $request): JsonResponse
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $data = $request->validated();
        $branchInfo = $this->catalogService->resolveBranchWarehouse((int) $data['branch_id']);
        $branchId = $branchInfo['branch_id'];

        $branchPosConfig = $this->configResolver->resolveForBranch($branchId);
        $defaultOrderTypeValue = ! empty($branchPosConfig['capabilities']['order_type'])
            ? (string) (($branchPosConfig['enabled_order_types'][0] ?? null) ?: SalesOrderType::DineIn->value)
            : SalesOrderType::Retail->value;

        $orderType = SalesOrderType::tryFrom((string) ($data['order_type'] ?? ''))
            ?? SalesOrderType::tryFrom($defaultOrderTypeValue)
            ?? SalesOrderType::Retail;

        $serviceChargeRate = (! empty($branchPosConfig['capabilities']['service_charge']) && $orderType->appliesServiceCharge())
            ? round(max(0.0, (float) ($branchPosConfig['service_charge_rate'] ?? 0)), 2)
            : 0.0;

        $priceListId = ! empty($data['price_list_id']) ? (int) $data['price_list_id'] : null;
        if ($priceListId !== null && SchemaCache::hasTable('price_lists')) {
            $valid = DB::table('price_lists')
                ->where('id', $priceListId)
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->exists();
            if (! $valid) {
                throw ValidationException::withMessages([
                    'price_list_id' => 'Daftar harga tidak valid atau tidak aktif.',
                ]);
            }
        }

        $actingUser = Auth::guard('merchant')->user() ?? Auth::user();

        $result = $this->pricingPipeline->evaluate([
            'merchant_id' => $merchantId,
            'branch_id' => $branchId,
            'customer_id' => ! empty($data['customer_id']) ? (int) $data['customer_id'] : null,
            'raw_items' => $data['items'],
            'order_discount_id' => $data['order_discount_id'] ?? null,
            'voucher_code' => $data['voucher_code'] ?? null,
            'enforce_voucher' => false,
            'order_discount_type' => (string) ($data['discount_type'] ?? SalesDiscountType::None->value),
            'order_discount_value' => (float) ($data['discount_value'] ?? 0),
            'price_list_id' => $priceListId,
            'order_type' => $orderType,
            'service_charge_rate' => $serviceChargeRate,
            'discount_policy' => $branchPosConfig['discount_policy'] ?? [],
            'discount_reason_code_id' => $data['discount_reason_code_id'] ?? null,
            'discount_reason_note' => $data['discount_reason_note'] ?? null,
            'acting_user' => $actingUser,
            'check_sold_out' => false,
            'enforce_guardrails' => false,
        ]);

        return response()->json([
            'data' => [
                'subtotal' => $result['subtotal'],
                'item_discount_amount' => $result['item_discount_amount'],
                'order_discount_id' => $result['order_discount_id'],
                'order_discount_type' => $result['order_discount_type'],
                'order_discount_value' => $result['order_discount_value'],
                'order_discount_amount' => $result['order_discount_amount'],
                'promo_discount_amount' => $result['promo_discount_amount'] ?? 0,
                'voucher_discount_amount' => $result['voucher_discount_amount'] ?? 0,
                'voucher_feedback' => $result['voucher_feedback'] ?? null,
                'total_discount_amount' => $result['total_discount_amount'],
                'service_charge_rate' => $result['service_charge_rate'],
                'service_charge_amount' => $result['service_charge_amount'],
                'tax_amount' => $result['tax_amount'],
                'grand_total' => $result['grand_total'],
                'requires_supervisor_pin' => $result['requires_supervisor_pin'],
                'requires_discount_reason' => $result['requires_discount_reason'],
                'policy_warnings' => $result['policy_warnings'],
                'promo_hints' => $result['promo_hints'] ?? [],
                'lines' => array_map(fn (array $l) => [
                    'line_index' => $l['line_index'],
                    'product_variant_unit_id' => $l['product_variant_unit_id'],
                    'quantity' => $l['quantity'],
                    'unit_price' => $l['unit_price'],
                    'modifiers_total' => $l['modifiers_total'],
                    'sales_discount_id' => $l['sales_discount_id'],
                    'discount_type' => $l['discount_type'],
                    'discount_value' => $l['discount_value'],
                    'promo_discount_amount' => $l['promo_discount_amount'] ?? 0,
                    'discount_amount' => $l['discount_amount'],
                    'order_discount_allocated' => $l['order_discount_allocated'],
                    'tax_rate' => $l['tax_rate'],
                    'tax_amount' => $l['tax_amount'],
                    'subtotal' => $l['subtotal'],
                    'total' => $l['total'],
                    'bundle_id' => $l['bundle_id'] ?? null,
                    'bundle_components' => $l['bundle_components'] ?? [],
                ], $result['lines']),
                'applied_discounts' => $result['applied_discounts'],
            ],
        ]);
    }
}
