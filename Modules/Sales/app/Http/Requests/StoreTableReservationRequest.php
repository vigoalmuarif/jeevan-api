<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreTableReservationRequest extends FormRequest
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
            'branch_id' => ['required', 'integer'],
            'dining_table_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'guest_name' => ['required', 'string', 'max:120'],
            'guest_phone' => ['nullable', 'string', 'max:30'],
            'guest_email' => ['nullable', 'email', 'max:120'],
            'guest_count' => ['required', 'integer', 'min:1', 'max:200'],
            'reserved_at' => ['required', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:720'],
            'status' => ['nullable', 'string', 'in:pending,confirmed'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0'],
            'deposit_status' => ['nullable', 'string', 'in:none,unpaid,paid,refunded,forfeited'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
