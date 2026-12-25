<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Sales\Enums\PromotionStackingMode;
use Modules\Sales\Enums\PromotionTriggerMode;
use Modules\Sales\Enums\PromotionType;
use Modules\Sales\Enums\SalesDiscountType;

class UpdatePromotionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['sometimes', 'required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'promo_type' => ['sometimes', 'required', 'string', Rule::in(array_column(PromotionType::cases(), 'value'))],
            'trigger_mode' => ['sometimes', 'string', Rule::in(array_column(PromotionTriggerMode::cases(), 'value'))],
            'discount_type' => ['nullable', 'string', Rule::in([
                SalesDiscountType::Percentage->value,
                SalesDiscountType::Fixed->value,
            ])],
            'discount_value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'max_discount_amount' => ['nullable', 'numeric', 'gt:0', 'max:999999999999'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'min_order_qty' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'rules' => ['nullable', 'array'],
            'rules.buy_qty' => ['nullable', 'integer', 'min:1', 'max:999'],
            'rules.get_qty' => ['nullable', 'integer', 'min:1', 'max:999'],
            'rules.get_discount_percent' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'rules.bundle_qty' => ['nullable', 'integer', 'min:2', 'max:999'],
            'rules.bundle_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'rules.max_cycles' => ['nullable', 'integer', 'min:1', 'max:999'],
            'priority' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'stacking_mode' => ['sometimes', 'string', Rule::in(array_column(PromotionStackingMode::cases(), 'value'))],
            'allow_manual_discount_stacking' => ['sometimes', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'active_days' => ['nullable', 'array'],
            'active_days.*' => ['integer', 'min:1', 'max:7'],
            'active_time_start' => ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'active_time_end' => ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'max_uses_total' => ['nullable', 'integer', 'min:1', 'max:9999999'],
            'max_uses_per_customer' => ['nullable', 'integer', 'min:1', 'max:99999'],
            'is_active' => ['sometimes', 'boolean'],

            'scopes' => ['sometimes', 'array', 'max:100'],
            'scopes.*.scope_type' => ['required_with:scopes', 'string', Rule::in(['branch', 'order_type', 'price_list'])],
            'scopes.*.scope_value' => ['required_with:scopes', 'string', 'max:60'],
            'scopes.*.mode' => ['nullable', 'string', Rule::in(['include', 'exclude'])],

            'targets' => ['sometimes', 'array', 'max:200'],
            'targets.*.role' => ['nullable', 'string', Rule::in(['buy_condition', 'get_reward'])],
            'targets.*.target_type' => ['required_with:targets', 'string', Rule::in(['all', 'product', 'product_variant', 'category', 'brand'])],
            'targets.*.target_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
