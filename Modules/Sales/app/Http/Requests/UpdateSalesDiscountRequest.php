<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Sales\Enums\DiscountScope;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Enums\SalesOrderType;

class UpdateSalesDiscountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $scopes = array_column(DiscountScope::cases(), 'value');
        $orderTypes = array_column(SalesOrderType::cases(), 'value');

        return [
            'code' => ['sometimes', 'required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'scope' => ['sometimes', 'required', 'string', Rule::in($scopes)],
            'discount_type' => ['sometimes', 'required', 'string', Rule::in([
                SalesDiscountType::Percentage->value,
                SalesDiscountType::Fixed->value,
            ])],
            'discount_value' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:999999999999'],
            'max_discount_amount' => ['nullable', 'numeric', 'gt:0', 'max:999999999999'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'requires_pin' => ['sometimes', 'boolean'],
            'requires_reason' => ['sometimes', 'boolean'],
            'branch_ids' => ['nullable', 'array'],
            'branch_ids.*' => ['integer', 'min:1'],
            'order_types' => ['nullable', 'array'],
            'order_types.*' => ['string', Rule::in($orderTypes)],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
        ];
    }
}
