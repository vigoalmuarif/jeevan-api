<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateInventorySettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'allow_negative_stock' => ['required', 'boolean'],
            'block_expired_sale' => ['required', 'boolean'],
            'expiry_critical_days' => ['required', 'integer', 'min:1', 'max:365'],
            'expiry_warning_days' => ['required', 'integer', 'min:1', 'max:730', 'gte:expiry_critical_days'],
            'request_separate_approver' => ['required', 'boolean'],
            'transfer_require_request_from_dc' => ['required', 'boolean'],
        ];
    }
}
