<?php

declare(strict_types=1);

namespace Modules\Sales\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Sales\Models\QrOrderRequest;

/**
 * @mixin QrOrderRequest
 */
class QrOrderRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'branch_id' => (int) $this->branch_id,
            'dining_table_id' => (int) $this->dining_table_id,
            'order_code' => (string) $this->order_code,
            'guest_name' => $this->guest_name,
            'guest_phone' => $this->guest_phone,
            'guest_count' => (int) $this->guest_count,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'items' => $this->items_payload ?? [],
            'estimated_total' => (float) $this->estimated_total,
            'notes' => $this->notes,
            'sales_transaction_id' => $this->sales_transaction_id ? (int) $this->sales_transaction_id : null,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'id' => (int) $this->branch->id,
                'name' => (string) $this->branch->name,
            ] : null),
            'dining_table' => $this->whenLoaded('diningTable', fn () => $this->diningTable ? [
                'id' => (int) $this->diningTable->id,
                'code' => (string) $this->diningTable->code,
                'name' => (string) $this->diningTable->name,
                'status' => (string) $this->diningTable->status,
            ] : null),
            'transaction' => $this->whenLoaded('transaction', fn () => $this->transaction ? [
                'id' => (int) $this->transaction->id,
                'transaction_number' => (string) $this->transaction->transaction_number,
                'status' => $this->transaction->status?->value ?? (string) $this->transaction->status,
            ] : null),
            'approver' => $this->whenLoaded('approver', fn () => $this->approver ? [
                'id' => (int) $this->approver->id,
                'name' => (string) $this->approver->name,
            ] : null),
            'rejecter' => $this->whenLoaded('rejecter', fn () => $this->rejecter ? [
                'id' => (int) $this->rejecter->id,
                'name' => (string) $this->rejecter->name,
            ] : null),
        ];
    }
}
