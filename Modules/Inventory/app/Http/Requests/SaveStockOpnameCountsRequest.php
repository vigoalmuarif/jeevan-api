<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveStockOpnameCountsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.id' => ['required', 'integer', 'min:1'],
            'items.*.unit_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.counted_unit_quantity' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['sometimes', 'nullable', 'string', 'max:255'],
            'items.*.refresh_snapshot' => ['sometimes', 'boolean'],
            'items.*.batches' => ['sometimes', 'array'],
            'items.*.batches.*.id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.batches.*.stock_batch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.batches.*.batch_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'items.*.batches.*.expiry_date' => ['required', 'date_format:Y-m-d'],
            'items.*.batches.*.counted_quantity' => ['required', 'numeric', 'min:0'],
            'items.*.batches.*.expired_action' => ['sometimes', 'nullable', Rule::in(['keep_expired', 'write_off_on_post'])],
            'items.*.batches.*.notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
