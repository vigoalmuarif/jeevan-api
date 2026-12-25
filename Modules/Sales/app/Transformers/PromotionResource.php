<?php

declare(strict_types=1);

namespace Modules\Sales\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Helpers\MerchantContext;

class PromotionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $nowUtc = now()->utc();
        $merchantTz = (string) (MerchantContext::get()?->timezone ?: 'Asia/Jakarta');
        $scheduleStatus = 'running';
        if (! $this->is_active) {
            $scheduleStatus = 'inactive';
        } elseif ($this->starts_at !== null && $this->starts_at->gt($nowUtc)) {
            $scheduleStatus = 'scheduled';
        } elseif ($this->ends_at !== null && $this->ends_at->lt($nowUtc)) {
            $scheduleStatus = 'expired';
        } elseif ($this->max_uses_total !== null && (int) $this->used_count >= (int) $this->max_uses_total) {
            $scheduleStatus = 'exhausted';
        }

        return [
            'id' => (int) $this->id,
            'code' => (string) $this->code,
            'name' => (string) $this->name,
            'description' => $this->description,
            'promo_type' => $this->promo_type->value,
            'promo_type_label' => $this->promo_type->label(),
            'trigger_mode' => $this->trigger_mode->value,
            'trigger_mode_label' => $this->trigger_mode->label(),
            'discount_type' => $this->discount_type?->value,
            'discount_value' => (float) $this->discount_value,
            'max_discount_amount' => $this->max_discount_amount !== null ? (float) $this->max_discount_amount : null,
            'min_order_amount' => $this->min_order_amount !== null ? (float) $this->min_order_amount : null,
            'min_order_qty' => $this->min_order_qty !== null ? (float) $this->min_order_qty : null,
            'rules' => $this->rules,
            'priority' => (int) $this->priority,
            'stacking_mode' => $this->stacking_mode->value,
            'stacking_mode_label' => $this->stacking_mode->label(),
            'allow_manual_discount_stacking' => (bool) $this->allow_manual_discount_stacking,
            'starts_at' => $this->starts_at?->copy()->setTimezone($merchantTz)->toIso8601String(),
            'ends_at' => $this->ends_at?->copy()->setTimezone($merchantTz)->toIso8601String(),
            'active_days' => is_array($this->active_days) ? array_map('intval', $this->active_days) : null,
            'active_time_start' => $this->active_time_start,
            'active_time_end' => $this->active_time_end,
            'max_uses_total' => $this->max_uses_total !== null ? (int) $this->max_uses_total : null,
            'used_count' => (int) $this->used_count,
            'max_uses_per_customer' => $this->max_uses_per_customer !== null ? (int) $this->max_uses_per_customer : null,
            'is_active' => (bool) $this->is_active,
            'schedule_status' => $scheduleStatus,
            'scopes' => $this->whenLoaded('scopes', fn () => $this->scopes->map(fn ($s) => [
                'id' => (int) $s->id,
                'scope_type' => (string) $s->scope_type,
                'scope_value' => (string) $s->scope_value,
                'mode' => (string) $s->mode,
            ])->values()->all()),
            'targets' => $this->whenLoaded('targets', fn () => $this->targets->map(fn ($t) => [
                'id' => (int) $t->id,
                'role' => (string) $t->role,
                'target_type' => (string) $t->target_type,
                'target_id' => $t->target_id !== null ? (int) $t->target_id : null,
                'target_name' => $t->getAttribute('target_name'),
            ])->values()->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
