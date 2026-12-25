<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Http\Requests\DataTableRequest;

class StockAdjustmentIndexRequest extends DataTableRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'filter.branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'filter.warehouse_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'filter.warehouse_role' => ['sometimes', 'nullable', Rule::in(['pos_primary', 'backroom', 'distribution_center'])],
            'filter.status' => ['sometimes', 'nullable', Rule::in(['draft', 'posted', 'voided'])],
            'filter.reason' => ['sometimes', 'nullable', Rule::in(StoreStockAdjustmentRequest::VALID_REASONS)],
            'filter.adjustment_mode' => ['sometimes', 'nullable', Rule::in(['delta', 'opname'])],
            'filter.date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'filter.date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:filter.date_from'],
            'filter.search' => ['sometimes', 'nullable', 'string', 'max:150'],
        ]);
    }
}
