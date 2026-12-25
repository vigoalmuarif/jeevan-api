<?php

declare(strict_types=1);

namespace Modules\User\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateUserPosPinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'pin' => ['nullable', 'string', 'regex:/^\d{6}$/'],
            'clear_pin' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'enabled.required' => 'Status aktif PIN POS wajib diisi.',
            'pin.regex' => 'PIN POS harus terdiri dari tepat 6 digit angka.',
        ];
    }
}
