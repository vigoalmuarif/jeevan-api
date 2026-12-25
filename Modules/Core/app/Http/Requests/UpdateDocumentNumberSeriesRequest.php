<?php

declare(strict_types=1);

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDocumentNumberSeriesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('prefix') && is_string($this->input('prefix'))) {
            $this->merge([
                'prefix' => strtoupper(trim($this->input('prefix'))),
            ]);
        }
        if ($this->has('separator') && $this->input('separator') === null) {
            $this->merge(['separator' => '']);
        }
    }

    public function rules(): array
    {
        return [
            'prefix' => ['sometimes', 'required', 'string', 'max:16', 'regex:/^[A-Z0-9_-]+$/'],
            'separator' => ['sometimes', 'string', 'max:4', Rule::in(['-', '/', ''])],
            'date_format' => ['sometimes', 'required', 'string', Rule::in(['Ymd', 'Ym', 'Y', 'none'])],
            'reset_period' => ['sometimes', 'required', 'string', Rule::in(['daily', 'monthly', 'yearly', 'never'])],
            'padding_length' => ['sometimes', 'required', 'integer', 'min:3', 'max:8'],
            'next_number' => ['sometimes', 'required', 'integer', 'min:1', 'max:99999999'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'prefix.regex' => 'Prefix hanya boleh berisi huruf kapital, angka, tanda hubung (-), atau garis bawah (_).',
        ];
    }
}
