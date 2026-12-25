<?php

declare(strict_types=1);

namespace Modules\Core\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Core\Abstracts\BaseFormRequest;

class StoreTaxRequest extends BaseFormRequest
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
                Rule::unique('taxes', 'code')
                    ->where('merchant_id', $merchantId)
                    ->whereNull('deleted_at'),
            ],
            'name' => ['required', 'string', 'max:100'],
            'rate' => ['required', 'numeric', 'between:0,100'],
            'type' => ['required', Rule::in(['exclusive', 'inclusive'])],
            'scope' => ['required', Rule::in(['sales', 'purchase', 'both'])],
            'is_default_sales' => ['sometimes', 'boolean'],
            'is_default_purchase' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Kode pajak wajib diisi.',
            'code.regex' => 'Kode pajak hanya boleh berisi huruf kapital, angka, tanda hubung (-), atau garis bawah (_).',
            'code.unique' => 'Kode pajak sudah digunakan di toko ini.',
            'name.required' => 'Nama pajak wajib diisi.',
            'rate.required' => 'Tarif pajak wajib diisi.',
            'rate.between' => 'Tarif pajak harus antara 0% sampai 100%.',
            'type.in' => 'Tipe pajak harus exclusive atau inclusive.',
            'scope.in' => 'Cakupan pajak harus sales, purchase, atau both.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $isActive = $this->has('is_active') ? $this->boolean('is_active') : true;
            $scope = (string) $this->input('scope', 'both');
            $defaultSales = $this->boolean('is_default_sales');
            $defaultPurchase = $this->boolean('is_default_purchase');

            if (! $isActive && $defaultSales) {
                $validator->errors()->add('is_default_sales', 'Pajak nonaktif tidak dapat dijadikan default penjualan.');
            }
            if (! $isActive && $defaultPurchase) {
                $validator->errors()->add('is_default_purchase', 'Pajak nonaktif tidak dapat dijadikan default pembelian.');
            }
            if ($defaultSales && $scope === 'purchase') {
                $validator->errors()->add('is_default_sales', 'Pajak khusus pembelian tidak dapat dijadikan default penjualan.');
            }
            if ($defaultPurchase && $scope === 'sales') {
                $validator->errors()->add('is_default_purchase', 'Pajak khusus penjualan tidak dapat dijadikan default pembelian.');
            }
        });
    }
}
