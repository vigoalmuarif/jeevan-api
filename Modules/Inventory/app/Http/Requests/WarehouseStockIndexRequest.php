<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Http\Requests\DataTableRequest;

class WarehouseStockIndexRequest extends DataTableRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'filter.branch_id' => ['sometimes', 'integer', 'min:1'],
            'filter.warehouse_id' => ['sometimes', 'integer', 'min:1'],
            'filter.product_id' => ['sometimes', 'integer', 'min:1'],
            'filter.category_id' => ['sometimes', 'integer', 'min:1'],
            'filter.product_type' => ['sometimes', 'string', Rule::in(['product', 'raw_material', 'semi_finished'])],
            'filter.stock_status' => ['sometimes', 'string', Rule::in(['in_stock', 'low_stock', 'out_of_stock', 'negative', 'overstock', 'unstocked'])],
            'filter.warehouse_role' => ['sometimes', 'string', Rule::in(['pos_primary', 'backroom', 'distribution_center'])],
            'include_unstocked' => ['sometimes', 'boolean'],
        ]);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('include_unstocked')) {
            $parsed = filter_var($this->input('include_unstocked'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                $this->merge(['include_unstocked' => $parsed]);
            }
        }
    }
}
