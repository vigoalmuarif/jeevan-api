<?php

declare(strict_types=1);

namespace Modules\Merchant\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SubscriptionChangeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'request_type' => $this->request_type,
            'change_type' => $this->change_type,
            'billing_cycle' => $this->billing_cycle,
            'status' => $this->status,
            'quantity' => $this->quantity,
            'estimated_price' => $this->estimated_price !== null ? (float) $this->estimated_price : null,
            'currency' => $this->currency ?? 'IDR',
            'notes' => $this->notes,
            'overage_warnings' => $this->metadata['overage_warnings'] ?? [],
            'rejection_reason' => $this->rejection_reason,
            'effective_at' => $this->effective_at?->toIso8601String(),
            'applied_at' => $this->applied_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'from_plan' => $this->whenLoaded('fromPlan', fn () => $this->fromPlan ? [
                'id' => $this->fromPlan->id,
                'code' => $this->fromPlan->code,
                'name' => $this->fromPlan->name,
            ] : null),
            'to_plan' => $this->whenLoaded('toPlan', fn () => $this->toPlan ? [
                'id' => $this->toPlan->id,
                'code' => $this->toPlan->code,
                'name' => $this->toPlan->name,
            ] : null),
            'addon' => $this->whenLoaded('addon', fn () => $this->addon ? [
                'id' => $this->addon->id,
                'code' => $this->addon->code,
                'name' => $this->addon->name,
                'type' => $this->addon->type,
            ] : null),
            'industry_package' => $this->whenLoaded('industryPackage', fn () => $this->industryPackage ? [
                'id' => $this->industryPackage->id,
                'code' => $this->industryPackage->code,
                'name' => $this->industryPackage->name,
            ] : null),
            'requested_by' => $this->whenLoaded('requester', fn () => $this->requester ? [
                'id' => $this->requester->id,
                'name' => $this->requester->name,
            ] : null),
        ];
    }
}
