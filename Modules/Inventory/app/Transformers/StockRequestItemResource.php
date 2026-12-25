<?php

namespace Modules\Inventory\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockRequestItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $conversion = (float) $this->conversion_rate > 0 ? (float) $this->conversion_rate : 1.0;
        $approvedBase = $this->approved_base_quantity !== null ? (float) $this->approved_base_quantity : null;
        $effectiveBase = $approvedBase ?? (float) $this->base_quantity;
        $transferredBase = (float) $this->transferred_base_quantity;
        $procuredBase = (float) ($this->procured_base_quantity ?? 0);
        $remainingBase = max($effectiveBase - $transferredBase - $procuredBase, 0.0);

        return [
            'id' => $this->id,
            'product_variant_id' => $this->product_variant_id,
            'product_id' => $this->productVariant?->product_id,
            'product_name' => $this->productVariant?->product?->name,
            'product_type' => $this->productVariant?->product?->type,
            'variant_name' => $this->productVariant?->name,
            'sku' => $this->productVariant?->sku,
            'unit_id' => $this->unit_id,
            'unit_name' => $this->unit?->name ?? $this->unit?->code,
            'unit_code' => $this->unit?->code,
            'base_unit_code' => $this->base_unit_code ?? $this->unit?->code,
            'unit_quantity' => (float) $this->unit_quantity,
            'conversion_rate' => $conversion,
            'base_quantity' => (float) $this->base_quantity,
            'approved_base_quantity' => $approvedBase,
            'approved_unit_quantity' => $approvedBase !== null ? round($approvedBase / $conversion, 4) : null,
            'transferred_base_quantity' => $transferredBase,
            'transferred_unit_quantity' => round($transferredBase / $conversion, 4),
            'procured_base_quantity' => $procuredBase,
            'procured_unit_quantity' => round($procuredBase / $conversion, 4),
            'remaining_base_quantity' => $remainingBase,
            'remaining_unit_quantity' => round($remainingBase / $conversion, 4),
            'available_units' => $this->available_units ?? [],
            'notes' => $this->notes,
        ];
    }
}
