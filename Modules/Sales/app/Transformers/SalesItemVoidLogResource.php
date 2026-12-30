<?php

declare(strict_types=1);

namespace Modules\Sales\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Sales\Models\SalesItemVoidLog;

/**
 * @mixin SalesItemVoidLog
 */
class SalesItemVoidLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'branch_id' => (int) $this->branch_id,
            'sales_transaction_id' => (int) $this->sales_transaction_id,
            'dining_table_id' => $this->dining_table_id ? (int) $this->dining_table_id : null,
            'product_id' => $this->product_id ? (int) $this->product_id : null,
            'product_variant_unit_id' => $this->product_variant_unit_id ? (int) $this->product_variant_unit_id : null,
            'item_name' => (string) $this->item_name,
            'voided_qty' => (float) $this->voided_qty,
            'unit_price' => (float) $this->unit_price,
            'voided_amount' => (float) $this->voided_amount,
            'reason_code' => (string) $this->reason_code,
            'reason_label' => SalesItemVoidLog::reasonLabel((string) $this->reason_code),
            'reason_note' => $this->reason_note,
            'requested_by' => $this->requested_by ? (int) $this->requested_by : null,
            'authorized_by' => $this->authorized_by ? (int) $this->authorized_by : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'id' => (int) $this->branch->id,
                'name' => (string) $this->branch->name,
            ] : null),
            'transaction' => $this->whenLoaded('transaction', fn () => $this->transaction ? [
                'id' => (int) $this->transaction->id,
                'transaction_number' => (string) $this->transaction->transaction_number,
                'status' => $this->transaction->status?->value ?? (string) $this->transaction->status,
                'hold_label' => $this->transaction->hold_label,
            ] : null),
            'dining_table' => $this->whenLoaded('diningTable', fn () => $this->diningTable ? [
                'id' => (int) $this->diningTable->id,
                'code' => (string) $this->diningTable->code,
                'name' => $this->diningTable->name,
            ] : null),
            'requester' => $this->whenLoaded('requester', fn () => $this->requester ? [
                'id' => (int) $this->requester->id,
                'name' => (string) $this->requester->name,
            ] : null),
            'authorizer' => $this->whenLoaded('authorizer', fn () => $this->authorizer ? [
                'id' => (int) $this->authorizer->id,
                'name' => (string) $this->authorizer->name,
            ] : null),
        ];
    }
}
