<?php

declare(strict_types=1);

namespace Modules\Core\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\CashTransaction;

/**
 * @mixin CashTransaction
 */
class CashTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'branch_id' => $this->branch_id ? (int) $this->branch_id : null,
            'cash_bank_account_id' => (int) $this->cash_bank_account_id,
            'transaction_number' => (string) $this->transaction_number,
            'direction' => (string) $this->direction,
            'transaction_type' => $this->transaction_type->value,
            'transaction_type_label' => $this->transaction_type->label(),
            'is_system_managed' => $this->transaction_type->isSystemManaged(),
            'cash_category_id' => $this->cash_category_id ? (int) $this->cash_category_id : null,
            'category' => $this->category,
            'cash_category' => $this->whenLoaded('cashCategory', fn () => $this->cashCategory ? [
                'id' => (int) $this->cashCategory->id,
                'code' => $this->cashCategory->code,
                'name' => (string) $this->cashCategory->name,
                'classification' => $this->cashCategory->classification->value,
                'classification_label' => $this->cashCategory->classification->label(),
                'external_account_code' => $this->cashCategory->external_account_code,
            ] : null),
            'amount' => (float) $this->amount,
            'balance_before' => (float) $this->balance_before,
            'balance_after' => (float) $this->balance_after,
            'transacted_at' => $this->transacted_at?->toIso8601String(),
            'reference_type' => $this->reference_type,
            'reference_id' => $this->reference_id ? (int) $this->reference_id : null,
            'reference_number' => $this->reference_number,
            'transfer_group_code' => $this->transfer_group_code,
            'counterparty_account_id' => $this->counterparty_account_id ? (int) $this->counterparty_account_id : null,
            'description' => $this->description,
            'status' => (string) $this->status,
            'voided_at' => $this->voided_at?->toIso8601String(),
            'void_reason' => $this->void_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'account' => $this->whenLoaded('account', fn () => $this->account ? [
                'id' => (int) $this->account->id,
                'code' => (string) $this->account->code,
                'name' => (string) $this->account->name,
                'account_type' => (string) $this->account->account_type,
            ] : null),
            'counterparty_account' => $this->whenLoaded('counterpartyAccount', fn () => $this->counterpartyAccount ? [
                'id' => (int) $this->counterpartyAccount->id,
                'code' => (string) $this->counterpartyAccount->code,
                'name' => (string) $this->counterpartyAccount->name,
            ] : null),
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'id' => (int) $this->branch->id,
                'name' => (string) $this->branch->name,
            ] : null),
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? [
                'id' => (int) $this->creator->id,
                'name' => (string) $this->creator->name,
            ] : null),
            'voider' => $this->whenLoaded('voider', fn () => $this->voider ? [
                'id' => (int) $this->voider->id,
                'name' => (string) $this->voider->name,
            ] : null),
        ];
    }
}
