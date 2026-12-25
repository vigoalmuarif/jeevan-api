<?php

namespace Modules\Inventory\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class StockAdjustmentListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canViewCost = (bool) ($this->can_view_cost ?? false);

        return [
            'id' => (int) $this->id,
            'document_number' => $this->document_number,
            'branch_id' => $this->branch_id !== null ? (int) $this->branch_id : null,
            'branch_name' => $this->branch_name ?? null,
            'branches' => $this->branches ?? [],
            'warehouse_id' => (int) $this->warehouse_id,
            'warehouse_name' => $this->warehouse_name,
            'warehouse_code' => $this->warehouse_code ?? null,
            'warehouse_role' => $this->warehouse_role ?? 'backroom',
            'adjustment_date' => $this->adjustment_date
                ? Carbon::parse($this->adjustment_date)->toDateString()
                : null,
            'reason' => $this->reason,
            'adjustment_mode' => $this->adjustment_mode ?? 'delta',
            'status' => $this->status,
            'notes' => $this->notes,
            'items_count' => (int) ($this->items_count ?? 0),
            'total_in_qty' => round((float) ($this->total_in_qty ?? 0), 4),
            'total_out_qty' => round((float) ($this->total_out_qty ?? 0), 4),
            'can_view_cost' => $canViewCost,
            'total_value_impact' => $canViewCost && isset($this->total_value_impact)
                ? round((float) $this->total_value_impact, 2)
                : null,
            'created_by_name' => $this->created_by_name ?? null,
            'posted_by_name' => $this->posted_by_name ?? null,
            'posted_at' => $this->posted_at ? Carbon::parse($this->posted_at)->toIso8601String() : null,
            'created_at' => $this->created_at ? Carbon::parse($this->created_at)->toIso8601String() : null,
        ];
    }
}
