<?php

declare(strict_types=1);

namespace Modules\Product\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Product\Enums\BundlePricingMode;
use Modules\Product\Enums\BundleType;

class StoreProductBundleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $bundleTypes = array_column(BundleType::cases(), 'value');
        $pricingModes = array_column(BundlePricingMode::cases(), 'value');

        return [
            'name' => ['required', 'string', 'max:150'],
            'sku' => ['required', 'string', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'base_unit_id' => ['nullable', 'integer', 'min:1'],
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => ['integer', 'min:1'],
            'branch_ids' => ['nullable', 'array'],
            'branch_ids.*' => ['integer', 'min:1'],
            'is_taxable' => ['nullable', 'boolean'],
            'tax_id' => ['nullable', 'integer', 'min:1'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['nullable', 'boolean'],

            'bundle_type' => ['required', 'string', Rule::in($bundleTypes)],
            'pricing_mode' => ['required', 'string', Rule::in($pricingModes)],
            'price' => ['required_if:pricing_mode,fixed_price', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'discount_type' => ['nullable', 'string', Rule::in(['percentage', 'fixed'])],
            'discount_value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],

            // Untuk bundle_type = fixed
            'items' => ['required_if:bundle_type,fixed', 'nullable', 'array', 'min:1'],
            'items.*.product_variant_unit_id' => ['required_with:items', 'integer', 'min:1'],
            'items.*.quantity' => ['required_with:items', 'numeric', 'gt:0', 'max:999999'],
            'items.*.sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],

            // Untuk bundle_type = configurable
            'groups' => ['required_if:bundle_type,configurable', 'nullable', 'array', 'min:1'],
            'groups.*.name' => ['required_with:groups', 'string', 'max:120'],
            'groups.*.min_select' => ['required_with:groups', 'integer', 'min:0', 'max:99'],
            'groups.*.max_select' => ['required_with:groups', 'integer', 'min:1', 'max:99'],
            'groups.*.sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'groups.*.options' => ['required_with:groups', 'array', 'min:1'],
            'groups.*.options.*.product_variant_unit_id' => ['required_with:groups.*.options', 'integer', 'min:1'],
            'groups.*.options.*.quantity' => ['required_with:groups.*.options', 'numeric', 'gt:0', 'max:999999'],
            'groups.*.options.*.upcharge_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'groups.*.options.*.is_default' => ['nullable', 'boolean'],
            'groups.*.options.*.sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ];
    }
}
