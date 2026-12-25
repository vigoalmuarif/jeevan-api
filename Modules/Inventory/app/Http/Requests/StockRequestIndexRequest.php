<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Inventory\Enums\StockRequestStatus;

class StockRequestIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $statuses = array_map(static fn (StockRequestStatus $s) => $s->value, StockRequestStatus::cases());

        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'string', 'max:60'],
            'filter' => ['nullable', 'array'],
            'filter.status' => ['nullable', 'string', Rule::in($statuses)],
            'filter.branch_id' => ['nullable', 'integer', 'min:1'],
            'filter.destination_warehouse_id' => ['nullable', 'integer', 'min:1'],
            'filter.source_warehouse_id' => ['nullable', 'integer', 'min:1'],
            'filter.date_from' => ['nullable', 'date_format:Y-m-d'],
            'filter.date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:filter.date_from'],
        ];
    }
}
