<?php

declare(strict_types=1);

namespace Modules\Purchase\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Purchase\Support\Numeric;

class PurchaseOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $returnedQuantities = $this->getAttribute('returned_quantities_by_item') ?? [];
        $receiptReturns = $this->getAttribute('receipt_return_counts') ?? [];
        $approvalSummary = $this->getAttribute('approval_summary') ?? [
            'approval_steps' => [],
            'current_approval_step' => null,
            'can_current_user_approve' => null,
        ];
        $linkedRequests = $this->getAttribute('linked_purchase_requests') ?? [];

        $totalReturnedPoUnits = '0.0000';
        $hasReturns = false;

        $itemsData = collect($this->items ?? [])->map(function ($item) use ($returnedQuantities, &$totalReturnedPoUnits, &$hasReturns) {
            $convRate = Numeric::string($item->conversion_rate, '1');
            $hasConv = bccomp($convRate, '0', 6) > 0;

            $baseQtyStr = bcadd(Numeric::string($item->base_quantity, '0'), '0', 4);
            $receivedBaseStr = bcadd(Numeric::string($item->received_base_quantity, '0'), '0', 4);

            $rem = bcsub($baseQtyStr, $receivedBaseStr, 4);
            if (bccomp($rem, '0', 4) < 0) {
                $rem = '0.0000';
            }
            $remainingUnitQty = $hasConv
                ? Numeric::roundHalfUp(bcdiv($rem, $convRate, 10), 4)
                : $rem;

            $rawReturnedBase = $returnedQuantities[$item->id] ?? null;
            if ($rawReturnedBase !== null) {
                $hasReturns = true;
            }
            $returnedBaseStr = $rawReturnedBase !== null
                ? bcadd(Numeric::string($rawReturnedBase, '0'), '0', 4)
                : '0.0000';
            $returnedUnitStr = $hasConv
                ? Numeric::roundHalfUp(bcdiv($returnedBaseStr, $convRate, 10), 4)
                : $returnedBaseStr;

            $totalReturnedPoUnits = bcadd($totalReturnedPoUnits, $returnedUnitStr, 4);

            $receivedUnitStr = $hasConv
                ? Numeric::roundHalfUp(bcdiv($receivedBaseStr, $convRate, 10), 4)
                : $receivedBaseStr;

            $netReceivedBaseStr = bcsub($receivedBaseStr, $returnedBaseStr, 4);
            if (bccomp($netReceivedBaseStr, '0', 4) < 0) {
                $netReceivedBaseStr = '0.0000';
            }
            $netReceivedUnitStr = $hasConv
                ? Numeric::roundHalfUp(bcdiv($netReceivedBaseStr, $convRate, 10), 4)
                : $netReceivedBaseStr;

            return [
                'id' => $item->id,
                'product_id' => $item->productVariant?->product_id,
                'product_variant_id' => $item->product_variant_id,
                'product_name' => $item->productVariant?->product?->name,
                'variant_name' => $item->productVariant?->name,
                'sku' => $item->productVariant?->sku,
                'unit_id' => $item->unit_id,
                'unit_name' => $item->unit?->name,
                'unit_code' => $item->unit?->code,
                'unit_quantity' => $item->unit_quantity,
                'conversion_rate' => $item->conversion_rate,
                'base_quantity' => $item->base_quantity,
                'received_base_quantity' => $item->received_base_quantity,
                'received_unit_quantity' => (float) $receivedUnitStr,
                'returned_unit_quantity' => (float) $returnedUnitStr,
                'returned_base_quantity' => (float) $returnedBaseStr,
                'net_received_base_quantity' => (float) $netReceivedBaseStr,
                'net_received_unit_quantity' => (float) $netReceivedUnitStr,
                'remaining_base_quantity' => $rem,
                'remaining_unit_quantity' => $remainingUnitQty,
                'unit_price' => $item->unit_price,
                'discount_type' => $item->discount_type?->value,
                'discount_value' => $item->discount_value,
                'discount_amount' => $item->discount_amount,
                'tax_rate' => $item->tax_rate,
                'tax_amount' => $item->tax_amount,
                'line_total' => $item->line_total,
                'notes' => $item->notes,
                'available_units' => $item->getAttribute('available_units') ?? [],
                'catalog_supplier_ids' => $item->getAttribute('catalog_supplier_ids') ?? [],
            ];
        })->values();

        return [
            'id' => $this->id,
            'document_number' => $this->document_number,
            'supplier_id' => $this->supplier_id,
            'supplier_name' => $this->supplier?->name,
            'supplier_code' => $this->supplier?->code,
            'payment_term_days' => $this->supplier?->payment_term_days ?? 0,
            'warehouse_id' => $this->warehouse_id,
            'warehouse_name' => $this->warehouse?->name,
            'warehouse_code' => $this->warehouse?->code,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->branch?->name,
            'order_date' => $this->order_date?->toDateString(),
            'expected_date' => $this->expected_date?->toDateString(),
            'status' => $this->status?->value,
            'is_tax_inclusive' => (bool) $this->is_tax_inclusive,
            'items_subtotal' => $this->items_subtotal,
            'discount_type' => $this->discount_type?->value,
            'discount_value' => $this->discount_value,
            'discount_amount' => $this->discount_amount,
            'tax_amount' => $this->tax_amount,
            'grand_total' => $this->grand_total,
            'notes' => $this->notes,
            'submitted_at' => $this->submitted_at?->toISOString(),
            'submitted_by_name' => $this->submitter?->name,
            'approved_at' => $this->approved_at?->toISOString(),
            'approved_by_name' => $this->approver?->name,
            'rejected_at' => $this->rejected_at?->toISOString(),
            'rejected_by_name' => $this->rejecter?->name,
            'reject_reason' => $this->reject_reason,
            'revision_notes' => $this->revision_notes,
            'cancelled_at' => $this->cancelled_at?->toISOString(),
            'cancelled_by_name' => $this->canceller?->name,
            'cancel_reason' => $this->cancel_reason,
            'closed_at' => $this->closed_at?->toISOString(),
            'closed_by_name' => $this->relationLoaded('closer') ? $this->closer?->name : null,
            'close_reason' => $this->close_reason ?? null,
            ...$approvalSummary,
            'created_by_name' => $this->creator?->name,
            'updated_by_name' => $this->updater?->name,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'has_returns' => $hasReturns,
            'total_returned_items' => (float) $totalReturnedPoUnits,
            'purchase_requests' => collect($linkedRequests)->values(),
            'items' => $itemsData,
            'goods_receipts' => collect($this->goodsReceipts ?? [])->map(fn ($gr) => [
                'id' => $gr->id,
                'document_number' => $gr->document_number,
                'status' => $gr->status?->value,
                'receipt_date' => $gr->receipt_date?->toDateString(),
                'has_returns' => ($receiptReturns[$gr->id] ?? 0) > 0,
                'return_count' => (int) ($receiptReturns[$gr->id] ?? 0),
            ])->values(),
        ];
    }
}
