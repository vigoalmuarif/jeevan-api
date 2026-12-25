<?php

declare(strict_types=1);

namespace Modules\Core\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Enums\CashBankAccountType;

class CashBankAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $typeEnum = CashBankAccountType::tryFrom((string) $this->account_type);

        return [
            'id' => (int) $this->id,
            'branch_id' => $this->branch_id !== null ? (int) $this->branch_id : null,
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'id' => (int) $this->branch->id,
                'name' => (string) $this->branch->name,
                'code' => $this->branch->code,
            ] : null),
            'code' => (string) $this->code,
            'name' => (string) $this->name,
            'account_type' => (string) $this->account_type,
            'account_type_label' => $typeEnum?->label() ?? (string) $this->account_type,
            'bank_name' => $this->bank_name,
            'account_number' => $this->account_number,
            'account_holder' => $this->account_holder,
            'currency' => (string) $this->currency,
            'opening_balance' => (float) $this->opening_balance,
            'is_default' => (bool) $this->is_default,
            'is_active' => (bool) $this->is_active,
            'description' => $this->description,
            'sort_order' => (int) $this->sort_order,
            'payment_methods_count' => $this->when(
                array_key_exists('payment_methods_count', $this->resource->getAttributes()),
                fn () => (int) $this->payment_methods_count,
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
