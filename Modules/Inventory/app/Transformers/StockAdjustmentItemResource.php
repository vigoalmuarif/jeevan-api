<?php

namespace Modules\Inventory\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class StockAdjustmentItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canViewCost = (bool) data_get($this->resource, 'can_view_cost', false);
        $unitCost = data_get($this->resource, 'unit_cost');
        $expiryDate = data_get($this->resource, 'expiry_date');
        $systemQty = data_get($this->resource, 'system_quantity');
        $countedQty = data_get($this->resource, 'counted_quantity');

        return [
            'id' => data_get($this->resource, 'id') !== null ? (int) data_get($this->resource, 'id') : null,
            'product_id' => (int) data_get($this->resource, 'product_id'),
            'product_name' => data_get($this->resource, 'product_name'),
            'product_type' => data_get($this->resource, 'product_type', 'product'),
            'product_variant_id' => (int) data_get($this->resource, 'product_variant_id'),
            'variant_name' => data_get($this->resource, 'variant_name'),
            'sku' => data_get($this->resource, 'sku'),
            'unit_id' => (int) data_get($this->resource, 'unit_id'),
            'unit_name' => data_get($this->resource, 'unit_name'),
            'unit_code' => data_get($this->resource, 'unit_code'),
            'system_quantity' => $systemQty !== null ? round((float) $systemQty, 4) : null,
            'counted_quantity' => $countedQty !== null ? round((float) $countedQty, 4) : null,
            'current_stock_quantity' => data_get($this->resource, 'current_stock_quantity') !== null
                ? round((float) data_get($this->resource, 'current_stock_quantity'), 4)
                : null,
            'unit_quantity' => round((float) data_get($this->resource, 'unit_quantity', 0), 4),
            'conversion_rate' => round((float) data_get($this->resource, 'conversion_rate', 1), 6),
            'base_quantity' => round((float) data_get($this->resource, 'base_quantity', 0), 4),
            'can_view_cost' => $canViewCost,
            'unit_cost' => $canViewCost && $unitCost !== null ? round((float) $unitCost, 4) : null,
            'batch_number' => data_get($this->resource, 'batch_number'),
            'expiry_date' => $expiryDate ? Carbon::parse($expiryDate)->toDateString() : null,
            'notes' => data_get($this->resource, 'notes'),
            'units' => data_get($this->resource, 'units', []),
        ];
    }
}
