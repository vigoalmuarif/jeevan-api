<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Sales\Enums\PromotionType;
use Modules\Sales\Enums\SalesDiscountType;

class UpdateVoucherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'public_code' => ['sometimes', 'nullable', 'string', 'max:50'],
            'promo_type' => ['sometimes', 'required', 'string', Rule::in([PromotionType::OrderDiscount->value, PromotionType::ItemDiscount->value])],
            'discount_type' => ['sometimes', 'required', 'string', Rule::in([SalesDiscountType::Percentage->value, SalesDiscountType::Fixed->value])],
            'discount_value' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:999999999999'],
            'max_discount_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'min_order_qty' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'total_quota' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'allow_promo_stacking' => ['nullable', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'is_active' => ['nullable', 'boolean'],

            'scopes' => ['nullable', 'array'],
            'scopes.*.scope_type' => ['required_with:scopes', 'string', Rule::in(['branch', 'order_type', 'price_list'])],
            'scopes.*.scope_value' => ['required_with:scopes', 'string', 'max:60'],
            'scopes.*.mode' => ['nullable', 'string', Rule::in(['include', 'exclude'])],

            'targets' => ['nullable', 'array'],
            'targets.*.role' => ['nullable', 'string', Rule::in(['buy_condition'])],
            'targets.*.target_type' => ['required_with:targets', 'string', Rule::in(['all', 'product', 'product_variant', 'category', 'brand'])],
            'targets.*.target_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
