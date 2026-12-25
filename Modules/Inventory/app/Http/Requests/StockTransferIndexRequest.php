<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Inventory\Enums\StockTransferStatus;

class StockTransferIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $statuses = array_map(
            static fn (StockTransferStatus $s) => $s->value,
            StockTransferStatus::cases(),
        );

        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'string', 'max:60'],
            'filter' => ['nullable', 'array'],
            'filter.search' => ['nullable', 'string', 'max:100'],
            'filter.status' => ['nullable', 'string', Rule::in($statuses)],
            'filter.from_warehouse_id' => ['nullable', 'integer', 'min:1'],
            'filter.to_warehouse_id' => ['nullable', 'integer', 'min:1'],
            'filter.stock_request_id' => ['nullable', 'integer', 'min:1'],
            'filter.date_from' => ['nullable', 'date_format:Y-m-d'],
            'filter.date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:filter.date_from'],
        ];
    }
}
