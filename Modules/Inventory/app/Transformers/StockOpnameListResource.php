<?php

declare(strict_types=1);

namespace Modules\Inventory\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class StockOpnameListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canViewCost = (bool) ($this->can_view_cost ?? false);
        $statusVal = is_object($this->status) ? $this->status->value : (string) $this->status;
        $typeVal = is_object($this->opname_type) ? $this->opname_type->value : (string) $this->opname_type;
        $countModeVal = is_object($this->count_mode) ? $this->count_mode->value : (string) $this->count_mode;
        $reconModeVal = is_object($this->reconciliation_mode) ? $this->reconciliation_mode->value : (string) $this->reconciliation_mode;

        return [
            'id' => (int) $this->id,
            'document_number' => $this->document_number,
            'session_group_code' => $this->session_group_code,
            'branch_id' => $this->branch_id !== null ? (int) $this->branch_id : null,
            'branch_name' => $this->branch_name ?? null,
            'branches' => $this->branches ?? [],
            'warehouse_id' => (int) $this->warehouse_id,
            'warehouse_name' => $this->warehouse_name,
            'warehouse_code' => $this->warehouse_code ?? null,
            'is_system_outlet' => (bool) ($this->is_system_outlet ?? false),
            'warehouse_role' => $this->warehouse_role ?? 'backroom',
            'opname_date' => $this->opname_date
                ? Carbon::parse($this->opname_date)->toDateString()
                : null,
            'opname_type' => $typeVal,
            'count_mode' => $countModeVal,
            'reconciliation_mode' => $reconModeVal,
            'status' => $statusVal,
            'notes' => $this->notes,
            'total_items_count' => (int) ($this->total_items_count ?? $this->items_count ?? 0),
            'counted_items_count' => (int) ($this->counted_items_count ?? 0),
            'recount_items_count' => (int) ($this->recount_items_count ?? 0),
            'variance_items_count' => $this->variance_items_count !== null ? (int) $this->variance_items_count : null,
            'can_view_cost' => $canViewCost,
            'net_variance_value' => $canViewCost && $this->net_variance_value !== null
                ? round((float) $this->net_variance_value, 2)
                : null,
            'assigned_to' => $this->assigned_to !== null ? (int) $this->assigned_to : null,
            'assigned_to_name' => $this->assigned_to_name ?? null,
            'created_by_name' => $this->created_by_name ?? null,
            'posted_by_name' => $this->posted_by_name ?? null,
            'started_at' => $this->started_at ? Carbon::parse($this->started_at)->toIso8601String() : null,
            'submitted_at' => $this->submitted_at ? Carbon::parse($this->submitted_at)->toIso8601String() : null,
            'posted_at' => $this->posted_at ? Carbon::parse($this->posted_at)->toIso8601String() : null,
            'created_at' => $this->created_at ? Carbon::parse($this->created_at)->toIso8601String() : null,
        ];
    }
}
