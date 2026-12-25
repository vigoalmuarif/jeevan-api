<?php

declare(strict_types=1);

namespace Modules\Merchant\Http\Requests;

use Modules\Core\Abstracts\BaseFormRequest;

class RequestPlanChangeRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'billing_cycle' => ['required', 'string', 'in:monthly,yearly'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
