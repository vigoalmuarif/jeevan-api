<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;
use Modules\Core\Abstracts\BaseFormRequest;

class InventoryReportFilterRequest extends BaseFormRequest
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
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'dead_stock_days' => ['nullable', 'integer', 'in:30,60,90,180'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'],
            'format' => ['nullable', 'string', 'in:xlsx,pdf'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $dateFrom = $this->input('date_from');
            $dateTo = $this->input('date_to');

            if (is_string($dateFrom) && is_string($dateTo) && $dateFrom !== '' && $dateTo !== '') {
                $from = Carbon::createFromFormat('Y-m-d', $dateFrom);
                $to = Carbon::createFromFormat('Y-m-d', $dateTo);

                if ($from && $to) {
                    if ($from->gt($to)) {
                        $validator->errors()->add('date_to', 'Tanggal akhir tidak boleh lebih awal dari tanggal mulai.');
                    } elseif ($from->diffInDays($to) > 366) {
                        $validator->errors()->add('date_to', 'Rentang tanggal laporan maksimal 366 hari.');
                    }
                }
            }
        });
    }
}
