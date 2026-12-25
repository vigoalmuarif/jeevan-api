<?php

namespace Modules\Inventory\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Inventory\Services\StockTransferService;

class StockTransferItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canViewCost = $this->resource->canViewCost !== null
            ? (bool) $this->resource->canViewCost
            : app(StockTransferService::class)->canViewCost();

        $rate = (float) ($this->conversion_rate ?? 1);
        $receivedUnitQty = $this->received_base_quantity !== null && $rate > 0
            ? round((float) $this->received_base_quantity / $rate, 4)
            : null;
        $varianceUnitQty = $this->variance_base_quantity !== null && $rate > 0
            ? round((float) $this->variance_base_quantity / $rate, 4)
            : null;

        return [
            'id' => $this->id,
            'product_variant_id' => $this->product_variant_id,
            'product_id' => $this->productVariant?->product_id,
            'product_name' => $this->productVariant?->product?->name,
            'variant_name' => $this->productVariant?->name,
            'sku' => $this->productVariant?->sku,
            'unit_id' => $this->unit_id,
            'unit_name' => $this->unit?->name,
            'unit_code' => $this->unit?->code,
            'base_unit_code' => $this->resource->baseUnitCode ?? $this->unit?->code,
            'unit_quantity' => $this->unit_quantity,
            'conversion_rate' => $this->conversion_rate,
            'base_quantity' => $this->base_quantity,
            'received_base_quantity' => $this->received_base_quantity,
            'variance_base_quantity' => $this->variance_base_quantity,
            'received_unit_quantity' => $receivedUnitQty,
            'variance_unit_quantity' => $varianceUnitQty,
            'source_stock_quantity' => $this->resource->sourceStockQuantity,
            'destination_stock_quantity' => $this->resource->destinationStockQuantity,
            'available_units' => $this->resource->availableUnits,
            'unit_cost' => $canViewCost && $this->unit_cost !== null ? (float) $this->unit_cost : null,
            'notes' => $this->notes,
        ];
    }
}
