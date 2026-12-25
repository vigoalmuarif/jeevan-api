<?php

namespace Modules\Inventory\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockRequestListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'document_number' => $this->document_number,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->branch_name ?? $this->branch?->name,
            'destination_warehouse_id' => $this->destination_warehouse_id,
            'destination_warehouse_name' => $this->destination_warehouse_name ?? $this->destinationWarehouse?->name,
            'destination_warehouse_role' => $this->destination_warehouse_role ?? 'backroom',
            'source_warehouse_id' => $this->source_warehouse_id,
            'source_warehouse_name' => $this->source_warehouse_name ?? $this->sourceWarehouse?->name,
            'source_warehouse_role' => $this->source_warehouse_role ?? null,
            'request_date' => $this->request_date,
            'expected_date' => $this->expected_date,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'items_count' => (int) ($this->items_count ?? 0),
            'total_target_base' => (float) ($this->total_target_base ?? 0),
            'total_fulfilled_base' => (float) ($this->total_fulfilled_base ?? 0),
            'fulfillment_percent' => (int) ($this->fulfillment_percent ?? 0),
            'notes' => $this->notes,
            'created_at' => $this->created_at,
            'can_edit' => $this->getAttribute('can_edit'),
            'can_delete' => $this->getAttribute('can_delete'),
        ];
    }
}
