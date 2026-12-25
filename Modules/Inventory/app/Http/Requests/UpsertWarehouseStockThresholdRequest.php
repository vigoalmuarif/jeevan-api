<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpsertWarehouseStockThresholdRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'product_variant_id' => ['required', 'integer', 'min:1'],
            'min_quantity' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'max_quantity' => ['required', 'numeric', 'gte:min_quantity', 'max:999999999999'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'max_quantity.gte' => 'Batas maksimum stok harus lebih besar atau sama dengan batas minimum stok.',
        ];
    }
}
