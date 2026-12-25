<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Helpers\MerchantContext;

class ResolvePosPricesBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $merchantId = MerchantContext::id();

        return [
            'branch_id' => [
                'nullable', 'integer', 'min:1',
                Rule::exists('branches', 'id')
                    ->where('merchant_id', $merchantId)
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
            'price_list_id' => [
                'nullable', 'integer', 'min:1',
                Rule::exists('price_lists', 'id')
                    ->where('merchant_id', $merchantId)
                    ->where('is_active', true),
            ],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_variant_unit_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
        ];
    }
}
