<?php

declare(strict_types=1);

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Enums\PrintDocumentType;
use Modules\Core\Enums\PrintScopeType;

class UpsertPrintTemplateAssignmentRequest extends FormRequest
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
            'document_type' => ['required', 'string', Rule::in(PrintDocumentType::values())],
            'scope_type' => ['required', 'string', Rule::in(PrintScopeType::values())],
            'scope_id' => ['required', 'integer', 'min:1'],
            'print_template_id' => ['required', 'integer', 'min:1'],
            'overrides' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
