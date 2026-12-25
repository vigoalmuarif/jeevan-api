<?php

namespace Modules\Auth\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AuthSubscriptionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     */
    public function toArray(Request $request): array
    {
        $sub = $this->relationLoaded('activeSubscription') ? $this->activeSubscription : null;

        return [
            'name' => $sub?->plan?->name,
            'plan_code' => $sub?->plan?->code,
            'status' => $sub?->status,
            'access_mode' => $sub?->accessMode() ?? 'full',
            'is_trial' => $sub?->isTrial() ?? false,
            'is_in_grace_period' => $sub?->isInGracePeriod() ?? false,
            'is_read_only' => $sub?->isReadOnly() ?? false,
            'days_remaining' => $sub?->daysRemaining(),
            'current_period_start' => $sub?->current_period_start?->toIso8601String(),
            'current_period_end' => $sub?->current_period_end?->toIso8601String(),
            'grace_period_ends_at' => $sub?->gracePeriodEndsAt()?->toIso8601String(),
        ];
    }
}
