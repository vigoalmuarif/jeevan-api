<?php

declare(strict_types=1);

namespace Modules\Merchant\Http\Requests;

use Modules\Core\Abstracts\BaseFormRequest;
use Modules\Merchant\Models\SubscriptionChange;

class RequestAddonChangeRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'action' => ['required', 'string', 'in:'.SubscriptionChange::TYPE_ADDON_PURCHASE.','.SubscriptionChange::TYPE_ADDON_DEACTIVATE],
            'addon_id' => ['required', 'integer', 'exists:addons,id'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'billing_cycle' => ['required', 'string', 'in:monthly,yearly'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
