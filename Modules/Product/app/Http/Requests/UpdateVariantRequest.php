<?php

declare(strict_types=1);

namespace Modules\Product\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Abstracts\BaseFormRequest;
use Modules\Product\Http\Requests\Concerns\HasProductValidationMessages;

class UpdateVariantRequest extends BaseFormRequest
{
    use HasProductValidationMessages;

    protected string $permissionPrefix = 'product';

    protected function isUpdate(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $merchantId = $this->merchantId();

        return [
            'sku' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('product_variants', 'sku')->where('merchant_id', $merchantId)->whereNull('deleted_at')->ignore($this->route('variant'))],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'images' => ['sometimes', 'array', 'max:5'],
            'images.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_image_ids' => ['sometimes', 'array'],
            'remove_image_ids.*' => ['required', 'integer', 'distinct'],
        ];
    }
}
