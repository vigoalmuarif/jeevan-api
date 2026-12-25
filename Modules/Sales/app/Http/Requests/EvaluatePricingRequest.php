<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Enums\SalesOrderType;

class EvaluatePricingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $discountTypes = array_column(SalesDiscountType::cases(), 'value');
        $orderTypes = array_column(SalesOrderType::cases(), 'value');

        return [
            'branch_id' => ['required', 'integer', 'min:1'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'price_list_id' => ['nullable', 'integer', 'min:1'],
            'order_type' => ['nullable', 'string', Rule::in($orderTypes)],
            'order_discount_id' => ['nullable', 'integer', 'min:1'],
            'voucher_code' => ['nullable', 'string', 'max:64'],
            'discount_type' => ['nullable', 'string', Rule::in($discountTypes)],
            'discount_value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'discount_reason_code_id' => ['nullable', 'integer', 'min:1'],
            'discount_reason_note' => ['nullable', 'string', 'max:255'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.product_variant_unit_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'items.*.sales_discount_id' => ['nullable', 'integer', 'min:1'],
            'items.*.discount_type' => ['nullable', 'string', Rule::in($discountTypes)],
            'items.*.discount_value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'items.*.modifiers' => ['nullable', 'array'],
            'items.*.modifiers.*.modifier_option_id' => ['required_with:items.*.modifiers', 'integer', 'min:1'],
            'items.*.modifiers.*.quantity' => ['nullable', 'integer', 'min:1', 'max:99'],
            'items.*.bundle_selections' => ['nullable', 'array'],
            'items.*.bundle_selections.*.product_bundle_group_id' => ['required_with:items.*.bundle_selections', 'integer', 'min:1'],
            'items.*.bundle_selections.*.product_bundle_item_id' => ['required_with:items.*.bundle_selections', 'integer', 'min:1'],
        ];
    }
}
