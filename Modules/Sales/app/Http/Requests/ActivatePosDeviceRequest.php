<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ActivatePosDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'pairing_code' => ['required', 'string', 'min:6', 'max:20'],
        ];
    }

    public function messages(): array
    {
        return [
            'pairing_code.required' => 'Kode aktivasi perangkat wajib diisi.',
            'pairing_code.min' => 'Kode aktivasi minimal 6 karakter.',
        ];
    }
}
