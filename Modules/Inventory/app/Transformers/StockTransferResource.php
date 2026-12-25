<?php

namespace Modules\Inventory\Transformers;

use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Inventory\Services\StockTransferService;

class StockTransferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canViewCost = $this->resource->canViewCost !== null
            ? (bool) $this->resource->canViewCost
            : app(StockTransferService::class)->canViewCost();

        return [
            'id' => $this->id,
            'document_number' => $this->document_number,
            'stock_request_id' => $this->stock_request_id,
            'stock_request_number' => $this->whenLoaded('stockRequest', fn () => $this->stockRequest?->document_number),
            'from_warehouse_id' => $this->from_warehouse_id,
            'from_warehouse_name' => $this->fromWarehouse?->name,
            'from_warehouse_code' => $this->fromWarehouse?->code,
            'from_warehouse_role' => $this->resource->fromWarehouseRole,
            'from_warehouse_role_label' => $this->resource->fromWarehouseRoleLabel,
            'to_warehouse_id' => $this->to_warehouse_id,
            'to_warehouse_name' => $this->toWarehouse?->name,
            'to_warehouse_code' => $this->toWarehouse?->code,
            'to_warehouse_role' => $this->resource->toWarehouseRole,
            'to_warehouse_role_label' => $this->resource->toWarehouseRoleLabel,
            'transfer_date' => $this->transfer_date instanceof CarbonInterface
                ? $this->transfer_date->toDateString()
                : ($this->transfer_date ? substr((string) $this->transfer_date, 0, 10) : null),
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'can_view_cost' => $canViewCost,
            'can_edit' => $this->resource->canEdit,
            'can_delete' => $this->resource->canDelete,
            'can_ship' => $this->resource->canShip,
            'can_receive' => $this->resource->canReceive,
            'can_cancel' => $this->resource->canCancel,
            'notes' => $this->notes,
            'receive_notes' => $this->receive_notes,
            'created_by' => $this->created_by,
            'created_by_name' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'shipped_at' => $this->shipped_at,
            'shipped_by' => $this->shipped_by,
            'shipped_by_name' => $this->whenLoaded('shipper', fn () => $this->shipper?->name),
            'received_at' => $this->received_at,
            'received_by' => $this->received_by,
            'received_by_name' => $this->whenLoaded('receiver', fn () => $this->receiver?->name),
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => $this->cancelled_by,
            'cancelled_by_name' => $this->whenLoaded('canceller', fn () => $this->canceller?->name),
            'cancel_reason' => $this->cancel_reason,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'items' => StockTransferItemResource::collection($this->whenLoaded('items')),
        ];
    }
}
