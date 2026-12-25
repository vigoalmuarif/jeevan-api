<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class WriteOffStockBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'note' => ['required', 'string', 'min:3', 'max:500'],
            'reference_no' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'quantity.gt' => 'Jumlah yang dimusnahkan harus lebih besar dari 0.',
            'note.required' => 'Alasan pemusnahan wajib diisi untuk keperluan audit.',
            'note.min' => 'Alasan pemusnahan minimal 3 karakter.',
        ];
    }
}
