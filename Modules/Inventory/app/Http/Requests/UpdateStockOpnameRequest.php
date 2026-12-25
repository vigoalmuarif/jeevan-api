<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Abstracts\BaseFormRequest;

class UpdateStockOpnameRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'warehouse_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'opname_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'opname_type' => ['sometimes', 'required', Rule::in(['full', 'cycle', 'partial', 'expiry'])],
            'count_mode' => ['sometimes', 'required', Rule::in(['blind', 'guided'])],
            'reconciliation_mode' => ['sometimes', 'required', Rule::in(['delta_from_count_time', 'absolute_to_current'])],
            'scope_filters' => ['sometimes', 'nullable', 'array'],
            'scope_filters.category_ids' => ['sometimes', 'nullable', 'array'],
            'scope_filters.category_ids.*' => ['integer', 'min:1'],
            'scope_filters.product_types' => ['sometimes', 'nullable', 'array'],
            'scope_filters.product_types.*' => [Rule::in(['product', 'raw_material', 'semi_finished'])],
            'scope_filters.product_variant_ids' => ['sometimes', 'nullable', 'array'],
            'scope_filters.product_variant_ids.*' => ['integer', 'min:1'],
            'scope_filters.include_zero_stock' => ['sometimes', 'boolean'],
            'scope_filters.include_unstocked_catalog' => ['sometimes', 'boolean'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
