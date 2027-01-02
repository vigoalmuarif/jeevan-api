<?php

declare(strict_types=1);

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Enums\PrintDocumentType;

class ResolvePrintTemplateRequest extends FormRequest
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
            'document_type' => ['required_without:document_types', 'nullable', 'string', Rule::in(PrintDocumentType::values())],
            'document_types' => ['required_without:document_type', 'nullable', 'array', 'min:1', 'max:20'],
            'document_types.*' => ['string', Rule::in(PrintDocumentType::values())],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'warehouse_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
