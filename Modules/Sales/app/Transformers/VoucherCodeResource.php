<?php

declare(strict_types=1);

namespace Modules\Sales\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VoucherCodeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'voucher_id' => (int) $this->voucher_id,
            'code' => (string) $this->code,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'redeemed_by_customer_id' => $this->redeemed_by_customer_id !== null ? (int) $this->redeemed_by_customer_id : null,
            'redeemed_transaction_id' => $this->redeemed_transaction_id !== null ? (int) $this->redeemed_transaction_id : null,
            'redeemed_at' => $this->redeemed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
