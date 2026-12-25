<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ApproveStockRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! is_array($this->input('approved_items'))) {
            return;
        }

        $normalized = array_map(static function ($row) {
            if (! is_array($row)) {
                return $row;
            }
            if (! isset($row['item_id']) && isset($row['id'])) {
                $row['item_id'] = $row['id'];
            }

            return $row;
        }, $this->input('approved_items'));

        $this->merge(['approved_items' => $normalized]);
    }

    public function rules(): array
    {
        return [
            'approved_items' => ['nullable', 'array'],
            'approved_items.*.item_id' => ['required', 'integer', 'min:1'],
            'approved_items.*.approved_base_quantity' => ['nullable', 'numeric', 'min:0'],
            'approved_items.*.approved_unit_quantity' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
