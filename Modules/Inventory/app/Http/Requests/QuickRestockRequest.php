<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class QuickRestockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'from_warehouse_id' => ['required', 'integer', 'min:1'],
            'to_warehouse_id' => ['required', 'integer', 'min:1', 'different:from_warehouse_id'],
            'product_variant_id' => ['required', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'unit_quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'to_warehouse_id.different' => 'Gudang tujuan harus berbeda dari gudang asal.',
            'unit_quantity.gt' => 'Jumlah isi ulang harus lebih besar dari 0.',
        ];
    }
}
