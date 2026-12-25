<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Http\Requests\DataTableRequest;

class StockMutationIndexRequest extends DataTableRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'filter.branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'filter.warehouse_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'filter.warehouse_role' => ['sometimes', 'nullable', Rule::in(['pos_primary', 'backroom', 'distribution_center'])],
            'filter.product_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'filter.product_variant_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'filter.product_type' => ['sometimes', 'nullable', Rule::in(['product', 'raw_material', 'semi_finished'])],
            'filter.mutation_type' => ['sometimes', 'nullable', 'string', 'max:40'],
            'filter.direction' => ['sometimes', 'nullable', Rule::in(['in', 'out'])],
            'filter.date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'filter.date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:filter.date_from'],
            'filter.search' => ['sometimes', 'nullable', 'string', 'max:150'],
        ]);
    }
}
