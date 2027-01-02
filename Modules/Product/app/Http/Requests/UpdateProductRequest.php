<?php

declare(strict_types=1);

namespace Modules\Product\Http\Requests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Core\Abstracts\BaseFormRequest;
use Modules\Product\Http\Requests\Concerns\HasProductValidationMessages;
use Modules\Product\Services\ProductService;

class UpdateProductRequest extends BaseFormRequest
{
    use HasProductValidationMessages;

    protected string $permissionPrefix = 'product';

    protected function isUpdate(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $emptyArrays = $this->input('__empty_arrays', []);
        if (! is_array($emptyArrays)) {
            return;
        }

        $normalized = [];
        foreach ($emptyArrays as $key) {
            if (in_array($key, ['category_ids', 'supplier_ids'], true)) {
                $normalized[$key] = [];
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    public function rules(): array
    {
        $merchantId = $this->merchantId();
        $catalogExists = fn ($query) => $query
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('merchant_id')->orWhere('merchant_id', $merchantId));

        return [
            'type' => ['sometimes', Rule::in(['product', 'raw_material', 'semi_finished', 'service'])],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'brand_id' => ['sometimes', 'nullable', 'integer', Rule::exists('brands', 'id')->where($catalogExists)],
            'category_ids' => ['sometimes', 'array'],
            'category_ids.*' => ['integer', 'distinct', Rule::exists('categories', 'id')->where($catalogExists)],
            'supplier_ids' => ['sometimes', 'array'],
            'supplier_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('suppliers', 'id')
                    ->where('merchant_id', $this->merchantId())
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
            'track_stock' => ['sometimes', 'boolean'],
            'can_be_sold' => ['sometimes', 'boolean'],
            'can_be_purchased' => ['sometimes', 'boolean'],
            'send_to_kitchen' => ['sometimes', 'boolean'],
            'is_taxable' => ['sometimes', 'boolean'],
            'tax_id' => Schema::hasTable('taxes')
                ? [
                    'sometimes',
                    'nullable',
                    'integer',
                    Rule::exists('taxes', 'id')
                        ->where('merchant_id', $merchantId)
                        ->where('is_active', true)
                        ->whereNull('deleted_at'),
                ]
                : ['sometimes', 'nullable', 'integer'],
            'tax_rate' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'min_stock' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'weight' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'images' => ['sometimes', 'array', 'max:5'],
            'images.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_image_ids' => ['sometimes', 'array', 'max:5'],
            'remove_image_ids.*' => ['integer', 'distinct'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $current = DB::table('products')
                ->where('id', $this->route('product'))
                ->where('merchant_id', $this->merchantId())
                ->whereNull('deleted_at')
                ->first(['type', 'track_stock', 'is_taxable', 'tax_rate']);

            if ($current !== null && $this->has('type') && $this->input('type') !== $current->type) {
                $lockReason = app(ProductService::class)->resolveTypeChangeLockReason(
                    (int) $this->route('product'),
                    (int) $this->merchantId(),
                );
                if ($lockReason !== null) {
                    $validator->errors()->add('type', $lockReason);
                }
            }

            $isTaxable = $this->has('is_taxable') ? $this->boolean('is_taxable') : (bool) $current?->is_taxable;
            $taxRate = $this->has('tax_rate') ? $this->input('tax_rate') : $current?->tax_rate;
            $hasTaxId = $this->filled('tax_id');
            if ($isTaxable && ! $hasTaxId && ($taxRate === null || $taxRate === '')) {
                $validator->errors()->add('tax_rate', 'Tarif pajak wajib diisi ketika status kena pajak aktif.');
            }

            $effectiveType = $this->has('type') ? $this->input('type') : $current?->type;
            $trackStock = $this->has('track_stock') ? $this->boolean('track_stock') : ($effectiveType === 'service' ? false : (bool) $current?->track_stock);
            if ($effectiveType === 'service' && $trackStock) {
                $validator->errors()->add('track_stock', 'Produk jasa tidak dapat mengelola stok.');
            }
            if ($effectiveType === 'service' && ! empty($this->input('supplier_ids'))) {
                $validator->errors()->add('supplier_ids', 'Supplier hanya dapat dihubungkan dengan produk fisik.');
            }
        });
    }
}
