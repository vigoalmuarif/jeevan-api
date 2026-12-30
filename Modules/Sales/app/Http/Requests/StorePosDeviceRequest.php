<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Helpers\MerchantContext;

class StorePosDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $merchantId = MerchantContext::id();

        return [
            'branch_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'code' => [
                'nullable',
                'string',
                'max:32',
                'regex:/^[A-Za-z0-9_-]+$/',
                Rule::unique('pos_devices', 'code')->where(fn ($q) => $q->where('merchant_id', $merchantId)),
            ],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'branch_id.required' => 'Cabang wajib dipilih.',
            'name.required' => 'Nama perangkat kasir wajib diisi (mis. Kasir 1).',
            'name.min' => 'Nama perangkat kasir minimal 2 karakter.',
            'code.regex' => 'Kode perangkat hanya boleh berisi huruf, angka, tanda hubung (-), atau garis bawah (_).',
            'code.unique' => 'Kode perangkat sudah digunakan pada toko ini.',
        ];
    }
}
