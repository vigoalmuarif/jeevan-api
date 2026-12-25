<?php

declare(strict_types=1);

namespace Modules\Core\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Core\Abstracts\BaseFormRequest;

class StoreCashBankAccountRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user('merchant');

        return $user !== null && ($user->hasRole('owner') || $user->can('core.setting.update'));
    }

    protected function prepareForValidation(): void
    {
        $this->normalize([
            'code' => fn (string $value): string => strtoupper(trim($value)),
            'name' => fn (string $value): string => trim($value),
            'bank_name' => fn (string $value): ?string => trim($value) !== '' ? trim($value) : null,
            'account_number' => fn (string $value): ?string => trim($value) !== '' ? trim($value) : null,
            'account_holder' => fn (string $value): ?string => trim($value) !== '' ? trim($value) : null,
            'currency' => fn (string $value): string => strtoupper(trim($value)),
            'description' => fn (string $value): ?string => trim($value) !== '' ? trim($value) : null,
        ]);
    }

    public function rules(): array
    {
        $merchantId = $this->merchantId();

        return [
            'code' => [
                'required',
                'string',
                'max:32',
                'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('cash_bank_accounts', 'code')
                    ->where('merchant_id', $merchantId)
                    ->whereNull('deleted_at'),
            ],
            'name' => ['required', 'string', 'max:120'],
            'account_type' => ['required', Rule::in(['cash', 'bank', 'ewallet'])],
            'branch_id' => [
                'nullable',
                'integer',
                Rule::exists('branches', 'id')
                    ->where('merchant_id', $merchantId)
                    ->whereNull('deleted_at'),
            ],
            'bank_name' => ['nullable', 'string', 'max:80'],
            'account_number' => ['nullable', 'string', 'max:60'],
            'account_holder' => ['nullable', 'string', 'max:120'],
            'currency' => ['sometimes', 'string', 'max:10'],
            'opening_balance' => ['sometimes', 'numeric', 'min:0'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Kode akun wajib diisi.',
            'code.regex' => 'Kode akun hanya boleh berisi huruf kapital, angka, (-), atau (_).',
            'code.unique' => 'Kode akun sudah digunakan di toko ini.',
            'name.required' => 'Nama akun kas/bank wajib diisi.',
            'account_type.in' => 'Jenis akun harus cash, bank, atau ewallet.',
            'branch_id.exists' => 'Cabang tidak ditemukan.',
            'opening_balance.min' => 'Saldo awal tidak boleh bernilai negatif.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $isActive = $this->has('is_active') ? $this->boolean('is_active') : true;
            if (! $isActive && $this->boolean('is_default')) {
                $validator->errors()->add('is_default', 'Akun nonaktif tidak dapat dijadikan default.');
            }
        });
    }
}
