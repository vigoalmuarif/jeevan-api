<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StockBatchIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'warehouse_role' => ['nullable', 'string', Rule::in(['pos_primary', 'backroom', 'distribution_center'])],
            'status' => ['nullable', 'string', Rule::in(['all', 'expired', 'expiring_30', 'expiring_90', 'safe'])],
            'search' => ['nullable', 'string', 'max:255'],
            'include_empty' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort' => ['nullable', 'string', Rule::in([
                'expiry_date', '-expiry_date',
                'product_name', '-product_name',
                'qty_remaining', '-qty_remaining',
                'stock_value', '-stock_value',
            ])],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('include_empty')) {
            $raw = $this->input('include_empty');
            $parsed = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                $this->merge(['include_empty' => $parsed]);
            }
        }
    }
}
