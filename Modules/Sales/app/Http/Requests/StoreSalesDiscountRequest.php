<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Sales\Enums\DiscountScope;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Enums\SalesOrderType;

class StoreSalesDiscountRequest extends FormRequest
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
            'code' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'scope' => ['required', 'string', Rule::in($scopes)],
            'discount_type' => ['required', 'string', Rule::in([
                SalesDiscountType::Percentage->value,
                SalesDiscountType::Fixed->value,
            ])],
            'discount_value' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'max_discount_amount' => ['nullable', 'numeric', 'gt:0', 'max:999999999999'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'requires_pin' => ['nullable', 'boolean'],
            'requires_reason' => ['nullable', 'boolean'],
            'branch_ids' => ['nullable', 'array'],
            'branch_ids.*' => ['integer', 'min:1'],
            'order_types' => ['nullable', 'array'],
            'order_types.*' => ['string', Rule::in($orderTypes)],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ];
    }
}
