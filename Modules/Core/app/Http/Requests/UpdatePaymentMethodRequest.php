<?php

declare(strict_types=1);

namespace Modules\Core\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Core\Abstracts\BaseFormRequest;
use Modules\Core\Models\PaymentMethod;

class UpdatePaymentMethodRequest extends BaseFormRequest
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
            'description' => fn (string $value): ?string => trim($value) !== '' ? trim($value) : null,
        ]);
    }

    public function rules(): array
    {
        $merchantId = $this->merchantId();
        $methodId = (int) $this->routeId('paymentMethod');

        return [
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:32',
                'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('payment_methods', 'code')
                    ->where('merchant_id', $merchantId)
                    ->whereNull('deleted_at')
                    ->ignore($methodId),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'category' => [
                'sometimes',
                'required',
                Rule::in(['cash', 'qris', 'bank_transfer', 'debit_card', 'credit_card', 'ewallet', 'giro', 'other']),
            ],
            'scope' => ['sometimes', 'required', Rule::in(['sales', 'purchase', 'both'])],
            'cash_bank_account_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('cash_bank_accounts', 'id')
                    ->where('merchant_id', $merchantId)
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
            'mdr_rate' => ['sometimes', 'numeric', 'between:0,100'],
            'fixed_fee' => ['sometimes', 'numeric', 'min:0'],
            'requires_reference' => ['sometimes', 'boolean'],
            'is_default_sales' => ['sometimes', 'boolean'],
            'is_default_purchase' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Kode metode pembayaran wajib diisi.',
            'code.regex' => 'Kode metode hanya boleh berisi huruf kapital, angka, (-), atau (_).',
            'code.unique' => 'Kode metode pembayaran sudah digunakan di toko ini.',
            'name.required' => 'Nama metode pembayaran wajib diisi.',
            'category.in' => 'Kategori metode pembayaran tidak valid.',
            'scope.in' => 'Cakupan harus sales, purchase, atau both.',
            'cash_bank_account_id.exists' => 'Akun kas/bank tidak ditemukan atau tidak aktif.',
            'mdr_rate.between' => 'Biaya MDR harus antara 0% sampai 100%.',
            'fixed_fee.min' => 'Biaya tetap tidak boleh negatif.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $merchantId = $this->merchantId();
            $methodId = (int) $this->routeId('paymentMethod');
            $existing = PaymentMethod::query()
                ->where('merchant_id', $merchantId)
                ->find($methodId);

            if (! $existing) {
                return;
            }

            $isActive = $this->has('is_active') ? $this->boolean('is_active') : (bool) $existing->is_active;
            $scope = $this->has('scope') ? (string) $this->input('scope') : (string) $existing->scope;
            $defaultSales = $this->has('is_default_sales') ? $this->boolean('is_default_sales') : (bool) $existing->is_default_sales;
            $defaultPurchase = $this->has('is_default_purchase') ? $this->boolean('is_default_purchase') : (bool) $existing->is_default_purchase;

            if (! $isActive && $this->boolean('is_default_sales')) {
                $validator->errors()->add('is_default_sales', 'Metode nonaktif tidak dapat dijadikan default penjualan.');
            }
            if (! $isActive && $this->boolean('is_default_purchase')) {
                $validator->errors()->add('is_default_purchase', 'Metode nonaktif tidak dapat dijadikan default pembelian.');
            }
            if ($defaultSales && $scope === 'purchase' && ($this->boolean('is_default_sales') || ! $this->has('scope'))) {
                $validator->errors()->add('is_default_sales', 'Metode khusus pembelian tidak dapat dijadikan default penjualan.');
            }
            if ($defaultPurchase && $scope === 'sales' && ($this->boolean('is_default_purchase') || ! $this->has('scope'))) {
                $validator->errors()->add('is_default_purchase', 'Metode khusus penjualan tidak dapat dijadikan default pembelian.');
            }
        });
    }
}
