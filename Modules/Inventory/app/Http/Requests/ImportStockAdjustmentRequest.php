<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Abstracts\BaseFormRequest;

class ImportStockAdjustmentRequest extends BaseFormRequest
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

        if (! $user->can('inventory.adjustment.create')) {
            return false;
        }

        $reason = (string) $this->input('mode', $this->input('reason', 'opening_stock'));
        if ($reason === 'opening_stock' && ! $user->can('inventory.report')) {
            return false;
        }

        if ($this->boolean('auto_post') && ! $user->can('inventory.adjustment.approve')) {
            return false;
        }

        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:10240'],
            'mode' => ['sometimes', 'string', Rule::in(['opening_stock', 'correction'])],
            'reason' => ['sometimes', 'string', Rule::in(['opening_stock', 'correction'])],
            'adjustment_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'auto_post' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'File Excel (.xlsx atau .xls) wajib diunggah.',
            'file.mimes' => 'Format file harus berupa Excel (.xlsx atau .xls).',
            'file.max' => 'Ukuran file Excel maksimal 10 MB.',
            'mode.in' => 'Alasan penyesuaian hanya mendukung opening_stock atau correction.',
        ];
    }
}
