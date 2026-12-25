<?php

namespace Modules\Permission\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Helpers\MerchantContext;

class UpdateRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $roleId = (int) $this->route('role');

        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:100',
                'regex:/^[a-z0-9_\-]+$/',
                Rule::notIn(['owner']),
                Rule::unique('roles', 'name')
                    ->where('merchant_id', MerchantContext::id())
                    ->where('guard_name', 'merchant')
                    ->ignore($roleId),
            ],
            'display_name' => 'required|string|max:100',
            'description' => 'nullable|string|max:255',
            'permissions' => 'nullable|array',
            'permissions.*' => [
                'string',
                Rule::exists('permissions', 'name')->where('guard_name', 'merchant'),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Kode role wajib diisi.',
            'name.regex' => 'Kode role hanya boleh huruf kecil, angka, tanda hubung (-), atau garis bawah (_).',
            'name.not_in' => 'Kode role "owner" dicadangkan oleh sistem.',
            'name.unique' => 'Kode role sudah digunakan.',
            'display_name.required' => 'Nama tampilan role wajib diisi.',
        ];
    }
}
