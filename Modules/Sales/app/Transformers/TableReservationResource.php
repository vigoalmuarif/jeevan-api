<?php

declare(strict_types=1);

namespace Modules\Sales\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Sales\Models\TableReservation;

/**
 * @mixin TableReservation
 */
class TableReservationResource extends JsonResource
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
            'reservation_code' => (string) $this->reservation_code,
            'guest_name' => (string) $this->guest_name,
            'guest_phone' => $this->guest_phone,
            'guest_email' => $this->guest_email,
            'guest_count' => (int) $this->guest_count,
            'reserved_at' => $this->reserved_at?->toIso8601String(),
            'duration_minutes' => (int) $this->duration_minutes,
            'ends_at' => $this->ends_at?->toIso8601String(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'deposit_amount' => (float) $this->deposit_amount,
            'deposit_status' => (string) $this->deposit_status,
            'notes' => $this->notes,
            'sales_transaction_id' => $this->sales_transaction_id ? (int) $this->sales_transaction_id : null,
            'seated_at' => $this->seated_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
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
                'status' => (string) $this->diningTable->status,
                'area_name' => $this->diningTable->relationLoaded('area') ? $this->diningTable->area?->name : null,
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
