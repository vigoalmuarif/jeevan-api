<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Sales\Enums\SalesOrderType;
use Modules\Sales\Enums\SalesPaymentMethod;
use Modules\Sales\Enums\SalesTransactionStatus;

class ListSalesTransactionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $nested = $this->input('filter');
        if (! is_array($nested)) {
            return;
        }

        $allowedKeys = [
            'branch_id',
            'cashier_shift_id',
            'status',
            'order_type',
            'sales_channel',
            'payment_method',
            'search',
            'date_from',
            'date_to',
        ];

        $merged = [];
        foreach ($allowedKeys as $key) {
            if (! $this->filled($key) && array_key_exists($key, $nested) && $nested[$key] !== '' && $nested[$key] !== null) {
                $merged[$key] = $nested[$key];
            }
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'cashier_shift_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', Rule::in(array_column(SalesTransactionStatus::cases(), 'value'))],
            'order_type' => ['nullable', 'string', Rule::in(array_column(SalesOrderType::cases(), 'value'))],
            'sales_channel' => ['nullable', 'string', 'max:60'],
            'payment_method' => ['nullable', 'string', Rule::in(array_column(SalesPaymentMethod::cases(), 'value'))],
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'sort' => ['nullable', 'string', Rule::in([
                'transaction_number',
                '-transaction_number',
                'grand_total',
                '-grand_total',
                'sold_at',
                '-sold_at',
                'created_at',
                '-created_at',
            ])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
