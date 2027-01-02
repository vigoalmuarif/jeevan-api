<?php

declare(strict_types=1);

namespace Modules\Product\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Abstracts\BaseFormRequest;
use Modules\Product\Enums\ProductImportMode;

class StoreProductImportRequest extends BaseFormRequest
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

        if (! $user->can('product.create')) {
            return false;
        }

        $mode = (string) $this->input('mode', ProductImportMode::CreateOnly->value);
        if ($mode === ProductImportMode::UpsertBySku->value && ! $user->can('product.update')) {
            return false;
        }

        if ($this->boolean('auto_post_opening_stock')) {
            $canAutoPost = $user->can('inventory.adjustment.create')
                && $user->can('inventory.adjustment.approve')
                && $user->can('inventory.report');
            if (! $canAutoPost) {
                return false;
            }
        }

        return true;
    }

    public function rules(): array
    {
        return [
            'file' => [
                'required',
                'file',
                'mimes:xlsx,xls',
                'max:10240', // Maksimal 10 MB
            ],
            'mode' => [
                'sometimes',
                'string',
                Rule::in(array_map(static fn (ProductImportMode $mode): string => $mode->value, ProductImportMode::cases())),
            ],
            'auto_create_categories' => ['sometimes', 'boolean'],
            'auto_create_brands' => ['sometimes', 'boolean'],
            'auto_post_opening_stock' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'File Excel (.xlsx atau .xls) wajib diunggah.',
            'file.file' => 'Input harus berupa file yang valid.',
            'file.mimes' => 'Format file harus berupa Excel (.xlsx atau .xls).',
            'file.max' => 'Ukuran file Excel maksimal 10 MB.',
            'mode.in' => 'Mode import tidak valid. Gunakan create_only atau upsert_by_sku.',
        ];
    }
}
