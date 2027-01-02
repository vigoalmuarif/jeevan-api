<?php

declare(strict_types=1);

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCashTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cash_bank_account_id' => ['required', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'transaction_type' => ['required', 'string', 'in:cash_in,cash_out,sales_settlement'],
            'cash_category_id' => ['nullable', 'integer'],
            'category' => ['nullable', 'string', 'max:80'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'transacted_at' => ['nullable', 'date'],
            'reference_number' => ['nullable', 'string', 'max:60'],
            'description' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
