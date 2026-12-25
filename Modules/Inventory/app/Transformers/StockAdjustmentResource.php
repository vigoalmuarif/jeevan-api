<?php

namespace Modules\Inventory\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class StockAdjustmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canViewCost = (bool) data_get($this->resource, 'can_view_cost', false);
        $postedAt = data_get($this->resource, 'posted_at');
        $voidedAt = data_get($this->resource, 'voided_at');
        $createdAt = data_get($this->resource, 'created_at');
        $updatedAt = data_get($this->resource, 'updated_at');
        $adjDate = data_get($this->resource, 'adjustment_date');

        return [
            'id' => (int) data_get($this->resource, 'id'),
            'document_number' => data_get($this->resource, 'document_number'),
            'branch_id' => data_get($this->resource, 'branch_id') !== null ? (int) data_get($this->resource, 'branch_id') : null,
            'branch_name' => data_get($this->resource, 'branch_name'),
            'branches' => data_get($this->resource, 'branches', []),
            'warehouse_id' => (int) data_get($this->resource, 'warehouse_id'),
            'warehouse_name' => data_get($this->resource, 'warehouse_name'),
            'warehouse_code' => data_get($this->resource, 'warehouse_code'),
            'warehouse_role' => data_get($this->resource, 'warehouse_role', 'backroom'),
            'adjustment_date' => $adjDate ? Carbon::parse($adjDate)->toDateString() : null,
            'reason' => data_get($this->resource, 'reason'),
            'adjustment_mode' => data_get($this->resource, 'adjustment_mode', 'delta'),
            'status' => data_get($this->resource, 'status'),
            'notes' => data_get($this->resource, 'notes'),
            'can_view_cost' => $canViewCost,
            'total_value_impact' => $canViewCost && data_get($this->resource, 'total_value_impact') !== null
                ? round((float) data_get($this->resource, 'total_value_impact'), 2)
                : null,
            'created_by' => data_get($this->resource, 'created_by') !== null ? (int) data_get($this->resource, 'created_by') : null,
            'created_by_name' => data_get($this->resource, 'created_by_name'),
            'posted_at' => $postedAt ? Carbon::parse($postedAt)->toIso8601String() : null,
            'posted_by' => data_get($this->resource, 'posted_by') !== null ? (int) data_get($this->resource, 'posted_by') : null,
            'posted_by_name' => data_get($this->resource, 'posted_by_name'),
            'voided_at' => $voidedAt ? Carbon::parse($voidedAt)->toIso8601String() : null,
            'voided_by' => data_get($this->resource, 'voided_by') !== null ? (int) data_get($this->resource, 'voided_by') : null,
            'voided_by_name' => data_get($this->resource, 'voided_by_name'),
            'void_reason' => data_get($this->resource, 'void_reason'),
            'created_at' => $createdAt ? Carbon::parse($createdAt)->toIso8601String() : null,
            'updated_at' => $updatedAt ? Carbon::parse($updatedAt)->toIso8601String() : null,
            'items' => collect(data_get($this->resource, 'items', []))
                ->map(fn ($item) => (new StockAdjustmentItemResource($item))->toArray($request))
                ->values(),
        ];
    }
}
