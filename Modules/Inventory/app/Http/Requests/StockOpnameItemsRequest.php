<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StockOpnameItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'count_status' => ['sometimes', 'nullable', Rule::in(['all', 'pending', 'counted', 'needs_recount'])],
            'variance_filter' => ['sometimes', 'nullable', Rule::in(['all', 'with_variance', 'shortage', 'surplus', 'matched'])],
            'expiry_filter' => ['sometimes', 'nullable', Rule::in(['all', 'batch_only', 'has_expired'])],
            'category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
