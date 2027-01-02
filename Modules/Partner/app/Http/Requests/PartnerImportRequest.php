<?php

declare(strict_types=1);

namespace Modules\Partner\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Abstracts\BaseFormRequest;

class PartnerImportRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user('merchant');
        if ($user === null) {
            return false;
        }

        if ($user->hasRole('owner')) {
            return true;
        }

        $isSupplierRoute = str_contains($this->path(), 'suppliers');
        $prefix = $isSupplierRoute ? 'partner.supplier' : 'partner.customer';

        if (! $user->can("{$prefix}.create")) {
            return false;
        }

        if ($this->input('mode') === 'upsert_by_code' && ! $user->can("{$prefix}.update")) {
            return false;
        }

        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:10240'],
            'mode' => ['sometimes', 'string', Rule::in(['create_only', 'upsert_by_code'])],
            'auto_create_groups' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'File Excel (.xlsx atau .xls) wajib diunggah.',
            'file.mimes' => 'Format file harus berupa Excel (.xlsx atau .xls).',
            'file.max' => 'Ukuran file Excel maksimal 10 MB.',
            'mode.in' => 'Mode import tidak valid. Gunakan create_only atau upsert_by_code.',
        ];
    }
}
