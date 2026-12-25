<?php

declare(strict_types=1);

namespace Modules\Core\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Enums\PaymentMethodCategory;
use Modules\Core\Enums\PaymentMethodScope;

class PaymentMethodResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $categoryEnum = PaymentMethodCategory::tryFrom((string) $this->category);
        $scopeEnum = PaymentMethodScope::tryFrom((string) $this->scope);

        return [
            'id' => (int) $this->id,
            'cash_bank_account_id' => $this->cash_bank_account_id !== null ? (int) $this->cash_bank_account_id : null,
            'cash_bank_account' => $this->whenLoaded('cashBankAccount', fn () => $this->cashBankAccount ? [
                'id' => (int) $this->cashBankAccount->id,
                'code' => (string) $this->cashBankAccount->code,
                'name' => (string) $this->cashBankAccount->name,
                'account_type' => (string) $this->cashBankAccount->account_type,
            ] : null),
            'code' => (string) $this->code,
            'name' => (string) $this->name,
            'category' => (string) $this->category,
            'category_label' => $categoryEnum?->label() ?? (string) $this->category,
            'scope' => (string) $this->scope,
            'scope_label' => $scopeEnum?->label() ?? (string) $this->scope,
            'mdr_rate' => (float) $this->mdr_rate,
            'fixed_fee' => (float) $this->fixed_fee,
            'requires_reference' => (bool) $this->requires_reference,
            'is_cash' => $this->isCash(),
            'is_default_sales' => (bool) $this->is_default_sales,
            'is_default_purchase' => (bool) $this->is_default_purchase,
            'is_active' => (bool) $this->is_active,
            'description' => $this->description,
            'sort_order' => (int) $this->sort_order,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
