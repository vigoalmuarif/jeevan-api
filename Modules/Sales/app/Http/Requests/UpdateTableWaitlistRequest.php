<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTableWaitlistRequest extends FormRequest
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
            'guest_name' => ['sometimes', 'required', 'string', 'max:120'],
            'guest_phone' => ['nullable', 'string', 'max:30'],
            'guest_count' => ['sometimes', 'required', 'integer', 'min:1', 'max:200'],
            'estimated_wait_minutes' => ['nullable', 'integer', 'min:1', 'max:360'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
