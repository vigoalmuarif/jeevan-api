<?php

declare(strict_types=1);

namespace Modules\Sales\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Sales\Models\PosDeviceEvent;

class PosDeviceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'code' => (string) $this->code,
            'name' => (string) $this->name,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'branch_id' => (int) $this->branch_id,
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'id' => (int) $this->branch->id,
                'name' => (string) $this->branch->name,
                'code' => $this->branch->code ?? null,
            ] : null),
            'token_prefix' => $this->token_prefix,
            'is_bound' => filled($this->token_hash),
            'has_active_pairing_code' => $this->hasValidPairingCode(),
            'pairing_code_expires_at' => $this->pairing_code_expires_at?->toIso8601String(),
            'device_fingerprint_meta' => $this->device_fingerprint_meta,
            'last_user_agent' => $this->last_user_agent,
            'last_ip_address' => $this->last_ip_address,
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
            'active_user' => $this->whenLoaded('activeUser', fn () => $this->activeUser ? [
                'id' => (int) $this->activeUser->id,
                'name' => (string) $this->activeUser->name,
                'username' => $this->activeUser->username ?? null,
            ] : null),
            'activated_at' => $this->activated_at?->toIso8601String(),
            'activated_by_user' => $this->whenLoaded('activatedByUser', fn () => $this->activatedByUser ? [
                'id' => (int) $this->activatedByUser->id,
                'name' => (string) $this->activatedByUser->name,
            ] : null),
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'revoked_by_user' => $this->whenLoaded('revokedByUser', fn () => $this->revokedByUser ? [
                'id' => (int) $this->revokedByUser->id,
                'name' => (string) $this->revokedByUser->name,
            ] : null),
            'revoke_reason' => $this->revoke_reason,
            'notes' => $this->notes,
            'customer_display' => $this->whenLoaded('activeCustomerDisplay', fn () => $this->activeCustomerDisplay ? [
                'id' => (int) $this->activeCustomerDisplay->id,
                'name' => (string) $this->activeCustomerDisplay->name,
                'status' => $this->activeCustomerDisplay->status->value,
                'paired_at' => $this->activeCustomerDisplay->paired_at?->toIso8601String(),
                'last_seen_at' => $this->activeCustomerDisplay->last_seen_at?->toIso8601String(),
                'device_meta' => $this->activeCustomerDisplay->device_meta,
            ] : null),
            'events' => $this->whenLoaded('events', fn () => $this->events->map(fn (PosDeviceEvent $ev) => [
                'id' => (int) $ev->id,
                'event_type' => (string) $ev->event_type,
                'ip_address' => $ev->ip_address,
                'user_agent' => $ev->user_agent,
                'metadata' => $ev->metadata,
                'user' => $ev->relationLoaded('user') && $ev->user ? [
                    'id' => (int) $ev->user->id,
                    'name' => (string) $ev->user->name,
                ] : null,
                'created_at' => $ev->created_at?->toIso8601String(),
            ])->values()->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
