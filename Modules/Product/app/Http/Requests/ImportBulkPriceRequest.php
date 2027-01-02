<?php

declare(strict_types=1);

namespace Modules\Product\Http\Requests;

use Modules\Core\Abstracts\BaseFormRequest;

class ImportBulkPriceRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user('merchant');
        if ($user === null) {
            return false;
        }

        return $user->hasRole('owner') || $user->can('product.update');
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:10240'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'File Excel (.xlsx atau .xls) wajib diunggah.',
            'file.mimes' => 'Format file harus berupa Excel (.xlsx atau .xls).',
            'file.max' => 'Ukuran file Excel maksimal 10 MB.',
        ];
    }
}
