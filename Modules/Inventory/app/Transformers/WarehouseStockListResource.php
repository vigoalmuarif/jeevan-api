<?php

namespace Modules\Inventory\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class WarehouseStockListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canViewCost = (bool) ($this->can_view_cost ?? false);
        $lastMutatedAt = $this->last_mutated_at
            ? Carbon::parse($this->last_mutated_at)->toIso8601String()
            : null;

        $id = $this->id !== null ? (int) $this->id : null;
        $warehouseId = (int) $this->warehouse_id;
        $variantId = (int) $this->product_variant_id;

        return [
            'id' => $id,
            'row_key' => $id !== null ? "ws-{$id}" : "virtual-{$warehouseId}-{$variantId}",
            'is_unstocked' => $id === null,
            'product_id' => (int) $this->product_id,
            'product_name' => $this->product_name,
            'product_type' => $this->product_type,
            'is_product_active' => (bool) ($this->is_product_active ?? true),
            'product_variant_id' => (int) $this->product_variant_id,
            'variant_name' => $this->variant_name,
            'sku' => $this->sku,
            'branch_id' => $this->branch_id !== null ? (int) $this->branch_id : null,
            'branch_name' => $this->branch_name,
            'branches' => $this->branches ?? [],
            'warehouse_id' => (int) $this->warehouse_id,
            'warehouse_name' => $this->warehouse_name,
            'warehouse_code' => $this->warehouse_code ?? null,
            'warehouse_type' => $this->warehouse_type ?? 'storage',
            'warehouse_role' => $this->warehouse_role ?? 'backroom',
            'is_warehouse_active' => (bool) ($this->is_warehouse_active ?? true),
            'quantity' => (float) $this->quantity,
            'in_transit_quantity' => (float) ($this->in_transit_quantity ?? 0),
            'on_order_quantity' => (float) ($this->on_order_quantity ?? 0),
            'projected_quantity' => (float) ($this->projected_quantity ?? $this->quantity),
            'threshold_id' => $this->threshold_id !== null ? (int) $this->threshold_id : null,
            'min_quantity' => $this->min_quantity !== null ? (float) $this->min_quantity : null,
            'min_quantity_source' => $this->min_quantity_source ?? null,
            'max_quantity' => $this->max_quantity !== null ? (float) $this->max_quantity : null,
            'stock_status' => $this->stock_status ?? 'in_stock',
            'base_unit_name' => $this->base_unit_name ?? '',
            'base_unit_code' => $this->base_unit_code ?? '',
            'can_view_cost' => $canViewCost,
            'avg_cost' => $canViewCost ? (float) $this->avg_cost : null,
            'stock_value' => $canViewCost ? (float) ($this->stock_value ?? 0) : null,
            'last_mutated_at' => $lastMutatedAt,
        ];
    }
}
