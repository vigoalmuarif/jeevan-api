<?php

declare(strict_types=1);

namespace Modules\Sales\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Helpers\MerchantContext;
use Modules\Sales\Enums\VoucherCodeType;

class VoucherResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $nowUtc = now()->utc();
        $merchantTz = (string) (MerchantContext::get()?->timezone ?: 'Asia/Jakarta');
        $totalCodes = (int) ($this->total_codes_count ?? 0);
        $availableCodes = (int) ($this->available_codes_count ?? 0);

        $scheduleStatus = 'running';
        if (! $this->is_active) {
            $scheduleStatus = 'inactive';
        } elseif ($this->starts_at !== null && $this->starts_at->gt($nowUtc)) {
            $scheduleStatus = 'scheduled';
        } elseif ($this->ends_at !== null && $this->ends_at->lt($nowUtc)) {
            $scheduleStatus = 'expired';
        } elseif (
            ($this->code_type === VoucherCodeType::PublicSingle && $this->total_quota !== null && (int) $this->used_count >= (int) $this->total_quota)
            || ($this->code_type === VoucherCodeType::UniqueBatch && $totalCodes > 0 && $availableCodes === 0)
        ) {
            $scheduleStatus = 'exhausted';
        }

        $promo = $this->whenLoaded('promotion');

        return [
            'id' => (int) $this->id,
            'promotion_id' => (int) $this->promotion_id,
            'name' => (string) $this->name,
            'description' => $this->description,
            'code_type' => $this->code_type->value,
            'code_type_label' => $this->code_type->label(),
            'public_code' => $this->public_code,
            'code_prefix' => $this->code_prefix,
            'promo_type' => $promo ? $promo->promo_type->value : null,
            'promo_type_label' => $promo ? $promo->promo_type->label() : null,
            'discount_type' => $promo?->discount_type?->value,
            'discount_value' => $promo ? (float) $promo->discount_value : 0.0,
            'max_discount_amount' => $promo && $promo->max_discount_amount !== null ? (float) $promo->max_discount_amount : null,
            'min_order_amount' => $promo && $promo->min_order_amount !== null ? (float) $promo->min_order_amount : null,
            'min_order_qty' => $promo && $promo->min_order_qty !== null ? (float) $promo->min_order_qty : null,
            'total_quota' => $this->total_quota !== null ? (int) $this->total_quota : null,
            'used_count' => (int) $this->used_count,
            'per_customer_limit' => $this->per_customer_limit !== null ? (int) $this->per_customer_limit : null,
            'allow_promo_stacking' => (bool) $this->allow_promo_stacking,
            'starts_at' => $this->starts_at?->copy()->setTimezone($merchantTz)->toIso8601String(),
            'ends_at' => $this->ends_at?->copy()->setTimezone($merchantTz)->toIso8601String(),
            'is_active' => (bool) $this->is_active,
            'schedule_status' => $scheduleStatus,
            'total_codes_count' => $totalCodes,
            'available_codes_count' => $availableCodes,
            'redeemed_codes_count' => (int) ($this->redeemed_codes_count ?? 0),
            'scopes' => $promo && $promo->relationLoaded('scopes')
                ? $promo->scopes->map(fn ($s) => [
                    'id' => (int) $s->id,
                    'scope_type' => (string) $s->scope_type,
                    'scope_value' => (string) $s->scope_value,
                    'mode' => (string) $s->mode,
                ])->values()->all()
                : [],
            'targets' => $promo && $promo->relationLoaded('targets')
                ? $promo->targets->map(fn ($t) => [
                    'id' => (int) $t->id,
                    'role' => (string) $t->role,
                    'target_type' => (string) $t->target_type,
                    'target_id' => $t->target_id !== null ? (int) $t->target_id : null,
                    'target_name' => $t->getAttribute('target_name'),
                ])->values()->all()
                : [],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
