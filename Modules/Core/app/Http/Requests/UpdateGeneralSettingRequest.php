<?php

declare(strict_types=1);

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Helpers\MerchantContext;

class UpdateGeneralSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $merchantId = MerchantContext::id();

        return [
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'legal_name' => ['nullable', 'string', 'max:150'],
            'tax_number' => ['nullable', 'string', 'max:40'],
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:150',
                Rule::unique('merchants', 'email')->ignore($merchantId),
            ],
            'phone' => ['nullable', 'string', 'max:32'],
            'website' => ['nullable', 'string', 'max:160'],
            'address' => ['nullable', 'string', 'max:500'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'timezone' => ['sometimes', 'required', 'string', 'timezone'],
            'currency' => ['sometimes', 'required', 'string', Rule::in(['IDR', 'USD', 'SGD', 'MYR', 'EUR'])],
            'locale' => ['sometimes', 'required', 'string', Rule::in(['id', 'en'])],
            'date_format' => ['sometimes', 'required', 'string', Rule::in(['d/m/Y', 'd M Y', 'Y-m-d', 'm/d/Y'])],
            'fiscal_year_start_month' => ['sometimes', 'required', 'integer', 'min:1', 'max:12'],
            'currency_decimal_places' => ['sometimes', 'required', 'integer', Rule::in([0, 2])],
            'rounding_mode' => ['sometimes', 'required', 'string', Rule::in(['nearest', 'up', 'down'])],
            'default_pricing_method' => ['sometimes', 'required', 'string', Rule::in(['markup', 'margin'])],
            'default_pricing_percent' => ['sometimes', 'required', 'numeric', 'min:0', 'max:1000'],
            'default_price_rounding_step' => ['sometimes', 'required', 'integer', Rule::in([0, 100, 500, 1000])],
        ];
    }
}
