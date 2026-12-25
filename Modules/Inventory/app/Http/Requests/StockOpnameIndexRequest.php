<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Http\Requests\DataTableRequest;

class StockOpnameIndexRequest extends DataTableRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'filter.branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'filter.warehouse_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'filter.warehouse_role' => ['sometimes', 'nullable', Rule::in(['pos_primary', 'backroom', 'distribution_center'])],
            'filter.status' => ['sometimes', 'nullable', Rule::in(['draft', 'in_progress', 'in_review', 'posted', 'cancelled'])],
            'filter.opname_type' => ['sometimes', 'nullable', Rule::in(['full', 'cycle', 'partial', 'expiry'])],
            'filter.count_mode' => ['sometimes', 'nullable', Rule::in(['blind', 'guided'])],
            'filter.session_group_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'filter.date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'filter.date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:filter.date_from'],
            'filter.search' => ['sometimes', 'nullable', 'string', 'max:150'],
        ]);
    }
}
