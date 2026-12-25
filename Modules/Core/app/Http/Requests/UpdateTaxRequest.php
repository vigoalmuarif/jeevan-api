<?php

declare(strict_types=1);

namespace Modules\Core\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Core\Abstracts\BaseFormRequest;
use Modules\Core\Models\Tax;

class UpdateTaxRequest extends BaseFormRequest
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
        $taxId = (int) $this->routeId('tax');

        return [
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:32',
                'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('taxes', 'code')
                    ->where('merchant_id', $merchantId)
                    ->whereNull('deleted_at')
                    ->ignore($taxId),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'rate' => ['sometimes', 'required', 'numeric', 'between:0,100'],
            'type' => ['sometimes', 'required', Rule::in(['exclusive', 'inclusive'])],
            'scope' => ['sometimes', 'required', Rule::in(['sales', 'purchase', 'both'])],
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
            $merchantId = $this->merchantId();
            $taxId = (int) $this->routeId('tax');
            $existing = Tax::query()
                ->where('merchant_id', $merchantId)
                ->find($taxId);

            if (! $existing) {
                return;
            }

            $isActive = $this->has('is_active') ? $this->boolean('is_active') : (bool) $existing->is_active;
            $scope = $this->has('scope') ? (string) $this->input('scope') : (string) $existing->scope;
            $defaultSales = $this->has('is_default_sales') ? $this->boolean('is_default_sales') : (bool) $existing->is_default_sales;
            $defaultPurchase = $this->has('is_default_purchase') ? $this->boolean('is_default_purchase') : (bool) $existing->is_default_purchase;

            // Only reject explicit conflict when user isn't clearing default automatically via deactivation/scope change
            if (! $isActive && $this->boolean('is_default_sales')) {
                $validator->errors()->add('is_default_sales', 'Pajak nonaktif tidak dapat dijadikan default penjualan.');
            }
            if (! $isActive && $this->boolean('is_default_purchase')) {
                $validator->errors()->add('is_default_purchase', 'Pajak nonaktif tidak dapat dijadikan default pembelian.');
            }
            if ($defaultSales && $scope === 'purchase' && ($this->boolean('is_default_sales') || ! $this->has('scope'))) {
                $validator->errors()->add('is_default_sales', 'Pajak khusus pembelian tidak dapat dijadikan default penjualan.');
            }
            if ($defaultPurchase && $scope === 'sales' && ($this->boolean('is_default_purchase') || ! $this->has('scope'))) {
                $validator->errors()->add('is_default_purchase', 'Pajak khusus penjualan tidak dapat dijadikan default pembelian.');
            }
        });
    }
}
