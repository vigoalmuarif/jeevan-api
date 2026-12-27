<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Sales\Enums\CashierShiftStatus;

class ListCashierShiftsRequest extends FormRequest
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

        $allowedKeys = ['branch_id', 'status', 'search', 'date_from', 'date_to'];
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
            'status' => ['nullable', 'string', Rule::in(array_column(CashierShiftStatus::cases(), 'value'))],
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'sort' => ['nullable', 'string', Rule::in([
                'shift_number',
                '-shift_number',
                'opened_at',
                '-opened_at',
                'opening_cash',
                '-opening_cash',
                'variance',
                '-variance',
            ])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
