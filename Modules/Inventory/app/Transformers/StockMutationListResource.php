<?php

namespace Modules\Inventory\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Modules\Inventory\Enums\MutationType;

class StockMutationListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canViewCost = (bool) ($this->can_view_cost ?? false);
        $quantity = (float) $this->quantity;

        return [
            'id' => (int) $this->id,
            'product_id' => (int) $this->product_id,
            'product_name' => $this->product_name,
            'product_type' => $this->product_type ?? 'product',
            'is_product_deleted' => (bool) ($this->is_product_deleted ?? false),
            'product_variant_id' => (int) $this->product_variant_id,
            'variant_name' => $this->variant_name,
            'sku' => $this->sku,
            'branch_id' => $this->branch_id !== null ? (int) $this->branch_id : null,
            'branch_name' => $this->branch_name ?? null,
            'branches' => $this->branches ?? [],
            'warehouse_id' => (int) $this->warehouse_id,
            'warehouse_name' => $this->warehouse_name,
            'warehouse_code' => $this->warehouse_code ?? null,
            'warehouse_type' => $this->warehouse_type ?? 'storage',
            'warehouse_role' => $this->warehouse_role ?? 'backroom',
            'is_warehouse_deleted' => (bool) ($this->is_warehouse_deleted ?? false),
            'mutation_type' => $this->mutation_type,
            'mutation_type_label' => MutationType::labelFor((string) $this->mutation_type),
            'direction' => $quantity >= 0 ? 'in' : 'out',
            'quantity' => $quantity,
            'quantity_before' => (float) $this->quantity_before,
            'quantity_after' => (float) $this->quantity_after,
            'base_unit_name' => $this->base_unit_name ?? '',
            'base_unit_code' => $this->base_unit_code ?? '',
            'can_view_cost' => $canViewCost,
            'unit_cost' => $canViewCost ? (float) $this->unit_cost : null,
            'total_cost' => $canViewCost ? (float) $this->total_cost : null,
            'avg_cost_after' => $canViewCost ? (float) $this->avg_cost_after : null,
            'reference_type' => $this->reference_type,
            'reference_id' => $this->reference_id !== null ? (int) $this->reference_id : null,
            'reference_number' => $this->reference_number,
            'notes' => $this->notes,
            'actor_name' => $this->actor_name ?? null,
            'batches' => $this->batches ?? [],
            'mutated_at' => $this->mutated_at
                ? Carbon::parse($this->mutated_at)->toIso8601String()
                : null,
        ];
    }
}
