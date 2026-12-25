<?php

namespace Modules\Inventory\Transformers;

use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockTransferListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'document_number' => $this->document_number,
            'stock_request_id' => $this->stock_request_id,
            'stock_request_number' => $this->stock_request_number ?? $this->whenLoaded('stockRequest', fn () => $this->stockRequest?->document_number),
            'from_warehouse_id' => $this->from_warehouse_id,
            'from_warehouse_name' => $this->from_warehouse_name ?? $this->fromWarehouse?->name,
            'from_warehouse_role' => $this->resource->fromWarehouseRole,
            'from_warehouse_role_label' => $this->resource->fromWarehouseRoleLabel,
            'to_warehouse_id' => $this->to_warehouse_id,
            'to_warehouse_name' => $this->to_warehouse_name ?? $this->toWarehouse?->name,
            'to_warehouse_role' => $this->resource->toWarehouseRole,
            'to_warehouse_role_label' => $this->resource->toWarehouseRoleLabel,
            'transfer_date' => $this->transfer_date instanceof CarbonInterface
                ? $this->transfer_date->toDateString()
                : ($this->transfer_date ? substr((string) $this->transfer_date, 0, 10) : null),
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'items_count' => $this->items_count ?? 0,
            'has_variance' => (bool) $this->resource->hasVariance,
            'notes' => $this->notes,
            'created_by' => $this->created_by,
            'created_by_name' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'shipped_at' => $this->shipped_at,
            'shipped_by_name' => $this->whenLoaded('shipper', fn () => $this->shipper?->name),
            'received_at' => $this->received_at,
            'received_by_name' => $this->whenLoaded('receiver', fn () => $this->receiver?->name),
            'created_at' => $this->created_at,
            'can_edit' => $this->resource->canEdit,
            'can_delete' => $this->resource->canDelete,
            'can_ship' => $this->resource->canShip,
            'can_receive' => $this->resource->canReceive,
            'can_cancel' => $this->resource->canCancel,
        ];
    }
}
