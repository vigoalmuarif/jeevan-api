<?php

declare(strict_types=1);

namespace Modules\Purchase\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PurchaseOrderListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'document_number' => $this->document_number,
            'order_date' => $this->order_date?->toDateString(),
            'expected_date' => $this->expected_date?->toDateString(),
            'supplier_id' => $this->supplier_id,
            'supplier_name' => $this->supplier?->name,
            'supplier_code' => $this->supplier?->code,
            'warehouse_id' => $this->warehouse_id,
            'warehouse_name' => $this->warehouse?->name,
            'warehouse_code' => $this->warehouse?->code,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->branch?->name,
            'status' => $this->status?->value,
            'items_count' => $this->items_count,
            'received_percentage' => (int) ($this->getAttribute('received_percentage') ?? 0),
            'is_overdue' => (bool) ($this->getAttribute('is_overdue') ?? false),
            'grand_total' => $this->grand_total,
            'current_approval_step' => $this->getAttribute('current_approval_step'),
            'can_current_user_approve' => $this->getAttribute('can_current_user_approve'),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
