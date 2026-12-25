<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AddStockOpnameItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_variant_ids' => ['required', 'array', 'min:1', 'max:100'],
            'product_variant_ids.*' => ['required', 'integer', 'min:1'],
        ];
    }
}
