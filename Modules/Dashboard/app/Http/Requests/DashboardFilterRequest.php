<?php

declare(strict_types=1);

namespace Modules\Dashboard\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

class DashboardFilterRequest extends FormRequest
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
            'preset' => ['nullable', 'string', 'in:today,7d,30d,this_month,custom'],
            'date_from' => ['nullable', 'required_if:preset,custom', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'required_if:preset,custom', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'top_products_by' => ['nullable', 'string', 'in:revenue,quantity'],
            'fresh' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($this->input('preset') !== 'custom') {
                return;
            }

            $from = $this->input('date_from');
            $to = $this->input('date_to');
            if (! is_string($from) || ! is_string($to) || $v->errors()->has('date_from') || $v->errors()->has('date_to')) {
                return;
            }

            try {
                $days = Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1;
                if ($days > 93) {
                    $v->errors()->add('date_to', 'Rentang tanggal dashboard maksimal 93 hari.');
                }
            } catch (\Throwable) {
                // Already handled by date_format rule
            }
        });
    }
}
