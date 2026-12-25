<?php

declare(strict_types=1);

namespace Modules\Merchant\Http\Requests;

use Modules\Core\Abstracts\BaseFormRequest;
use Modules\Merchant\Models\SubscriptionChange;

class RequestIndustryPackageChangeRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'action' => ['required', 'string', 'in:'.SubscriptionChange::TYPE_PACKAGE_SUBSCRIBE.','.SubscriptionChange::TYPE_PACKAGE_UNSUBSCRIBE],
            'industry_package_id' => ['required', 'integer', 'exists:industry_packages,id'],
            'billing_cycle' => ['required', 'string', 'in:monthly,yearly'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
