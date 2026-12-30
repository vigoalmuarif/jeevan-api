<?php

declare(strict_types=1);

namespace Modules\Sales\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Sales\Models\TableWaitlist;

/**
 * @mixin TableWaitlist
 */
class TableWaitlistResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'branch_id' => (int) $this->branch_id,
            'dining_table_id' => $this->dining_table_id ? (int) $this->dining_table_id : null,
            'customer_id' => $this->customer_id ? (int) $this->customer_id : null,
            'queue_number' => (string) $this->queue_number,
            'guest_name' => (string) $this->guest_name,
            'guest_phone' => $this->guest_phone,
            'guest_count' => (int) $this->guest_count,
            'estimated_wait_minutes' => $this->estimated_wait_minutes !== null ? (int) $this->estimated_wait_minutes : null,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'notes' => $this->notes,
            'notified_at' => $this->notified_at?->toIso8601String(),
            'seated_at' => $this->seated_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'id' => (int) $this->branch->id,
                'name' => (string) $this->branch->name,
            ] : null),
            'dining_table' => $this->whenLoaded('diningTable', fn () => $this->diningTable ? [
                'id' => (int) $this->diningTable->id,
                'code' => (string) $this->diningTable->code,
                'name' => (string) $this->diningTable->name,
                'capacity' => (int) $this->diningTable->capacity,
            ] : null),
            'customer' => $this->whenLoaded('customer', fn () => $this->customer ? [
                'id' => (int) $this->customer->id,
                'name' => (string) $this->customer->name,
                'phone' => $this->customer->phone,
            ] : null),
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? [
                'id' => (int) $this->creator->id,
                'name' => (string) $this->creator->name,
            ] : null),
        ];
    }
}
