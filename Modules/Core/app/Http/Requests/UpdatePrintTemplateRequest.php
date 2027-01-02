<?php

declare(strict_types=1);

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Enums\PrintLayoutVariant;
use Modules\Core\Enums\PrintPaperSize;

class UpdatePrintTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'paper_size' => ['sometimes', 'required', 'string', Rule::in(PrintPaperSize::values())],
            'layout_variant' => ['sometimes', 'required', 'string', Rule::in(PrintLayoutVariant::values())],
            'config' => ['sometimes', 'nullable', 'array'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
