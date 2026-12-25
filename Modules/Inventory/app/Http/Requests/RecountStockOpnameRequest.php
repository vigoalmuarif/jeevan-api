<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RecountStockOpnameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'item_ids' => ['required', 'array', 'min:1', 'max:200'],
            'item_ids.*' => ['required', 'integer', 'min:1'],
            'recount_note' => ['required', 'string', 'max:255'],
        ];
    }
}
