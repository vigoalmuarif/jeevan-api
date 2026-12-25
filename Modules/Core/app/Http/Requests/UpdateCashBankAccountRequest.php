<?php

declare(strict_types=1);

namespace Modules\Core\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Core\Abstracts\BaseFormRequest;
use Modules\Core\Models\CashBankAccount;

class UpdateCashBankAccountRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user('merchant');

        return $user !== null && ($user->hasRole('owner') || $user->can('core.setting.update'));
    }

    protected function isUpdate(): bool
    {
        return true;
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
        $accountId = (int) $this->routeId('account');

        return [
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:32',
                'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('cash_bank_accounts', 'code')
                    ->where('merchant_id', $merchantId)
                    ->whereNull('deleted_at')
                    ->ignore($accountId),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'account_type' => ['sometimes', 'required', Rule::in(['cash', 'bank', 'ewallet'])],
            'branch_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('branches', 'id')
                    ->where('merchant_id', $merchantId)
                    ->whereNull('deleted_at'),
            ],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'account_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'account_holder' => ['sometimes', 'nullable', 'string', 'max:120'],
            'currency' => ['sometimes', 'string', 'max:10'],
            'opening_balance' => ['sometimes', 'numeric', 'min:0'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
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
            $merchantId = $this->merchantId();
            $accountId = (int) $this->routeId('account');
            $existing = CashBankAccount::query()
                ->where('merchant_id', $merchantId)
                ->find($accountId);

            if (! $existing) {
                return;
            }

            $isActive = $this->has('is_active') ? $this->boolean('is_active') : (bool) $existing->is_active;
            if (! $isActive && $this->boolean('is_default')) {
                $validator->errors()->add('is_default', 'Akun nonaktif tidak dapat dijadikan default.');
            }
        });
    }
}
