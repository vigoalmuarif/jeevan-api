<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SubmitStockOpnameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'treat_uncounted_as_zero' => ['sometimes', 'boolean'],
            'skip_uncounted' => ['sometimes', 'boolean'],
        ];
    }
}
