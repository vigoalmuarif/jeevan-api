<?php

declare(strict_types=1);

namespace Modules\Sales\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SalesTransactionDiscountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'sales_transaction_item_id' => $this->sales_transaction_item_id ? (int) $this->sales_transaction_item_id : null,
            'source_type' => $this->source_type->value,
            'source_label' => $this->source_type->label(),
            'source_id' => $this->source_id ? (int) $this->source_id : null,
            'source_code' => $this->source_code,
            'name' => (string) $this->name,
            'scope' => (string) $this->scope,
            'discount_type' => $this->discount_type->value,
            'discount_value' => (float) $this->discount_value,
            'discount_amount' => (float) $this->discount_amount,
            'reason_code_id' => $this->reason_code_id ? (int) $this->reason_code_id : null,
            'reason_code' => $this->whenLoaded('reasonCode', fn () => $this->reasonCode ? [
                'id' => (int) $this->reasonCode->id,
                'code' => (string) $this->reasonCode->code,
                'name' => (string) $this->reasonCode->name,
            ] : null),
            'reason_note' => $this->reason_note,
            'authorized_by' => $this->authorized_by ? (int) $this->authorized_by : null,
            'authorizer' => $this->whenLoaded('authorizer', fn () => $this->authorizer ? [
                'id' => (int) $this->authorizer->id,
                'name' => (string) $this->authorizer->name,
            ] : null),
            'metadata' => $this->metadata,
        ];
    }
}
