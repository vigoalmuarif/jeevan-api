<?php

namespace Modules\Purchase\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GoodsReceiptListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'document_number' => $this->document_number,
            'delivery_note_number' => $this->delivery_note_number,
            'receipt_date' => $this->receipt_date?->toDateString(),
            'purchase_order_id' => $this->purchase_order_id,
            'purchase_order_number' => $this->whenLoaded('purchaseOrder', fn () => $this->purchaseOrder?->document_number),
            'purchase_invoice_id' => $this->purchase_invoice_id,
            'purchase_invoice_number' => $this->whenLoaded('invoice', fn () => $this->invoice?->document_number),
            'is_invoiced' => $this->purchase_invoice_id !== null,
            'supplier_id' => $this->supplier_id,
            'supplier_name' => $this->whenLoaded('supplier', fn () => $this->supplier?->name),
            'warehouse_id' => $this->warehouse_id,
            'warehouse_name' => $this->whenLoaded('warehouse', fn () => $this->warehouse?->name),
            'status' => $this->status?->value,
            'items_count' => $this->items_count,
            'grand_total' => $this->grand_total,
            'created_at' => $this->created_at,
        ];
    }
}
