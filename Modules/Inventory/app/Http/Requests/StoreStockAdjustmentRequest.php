<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreStockAdjustmentRequest extends FormRequest
{
    public const VALID_REASONS = [
        'damaged',
        'expired',
        'lost',
        'found',
        'correction',
        'stock_opname',
        'opening_stock',
        'other',
    ];

    public const DECREASE_ONLY_REASONS = ['damaged', 'expired', 'lost'];

    public const INCREASE_ONLY_REASONS = ['opening_stock', 'found'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $reason = (string) $this->input('reason', '');
        $mode = (string) $this->input('adjustment_mode', $reason === 'stock_opname' ? 'opname' : 'delta');

        $isOpname = $mode === 'opname';
        $isOpening = $reason === 'opening_stock';

        return [
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'adjustment_date' => ['required', 'date'],
            'reason' => ['required', Rule::in(self::VALID_REASONS)],
            'adjustment_mode' => ['sometimes', 'nullable', Rule::in(['delta', 'opname'])],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_variant_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.unit_id' => ['required', 'integer', 'min:1'],
            'items.*.unit_quantity' => $isOpname
                ? ['sometimes', 'nullable', 'numeric', 'between:-999999999999.9999,999999999999.9999']
                : [
                    'required',
                    'numeric',
                    'between:-999999999999.9999,999999999999.9999',
                    'not_in:0',
                ],
            'items.*.counted_quantity' => $isOpname
                ? ['required', 'numeric', 'min:0', 'max:999999999999.9999']
                : ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999.9999'],
            'items.*.unit_cost' => [$isOpening ? 'required' : 'nullable', 'numeric', 'min:0'],
            'items.*.batch_number' => ['nullable', 'string', 'max:80'],
            'items.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $reason = (string) $this->input('reason', '');
            $mode = (string) $this->input('adjustment_mode', $reason === 'stock_opname' ? 'opname' : 'delta');
            $items = $this->input('items', []);

            if (! is_array($items) || $mode === 'opname') {
                return;
            }

            foreach ($items as $index => $item) {
                if (! is_array($item) || ! isset($item['unit_quantity']) || ! is_numeric($item['unit_quantity'])) {
                    continue;
                }

                $qty = (float) $item['unit_quantity'];

                if (in_array($reason, self::DECREASE_ONLY_REASONS, true) && $qty >= 0) {
                    $validator->errors()->add(
                        "items.{$index}.unit_quantity",
                        'Untuk alasan rusak, kedaluwarsa, atau hilang, jumlah penyesuaian wajib bernilai negatif (pengurangan).'
                    );
                }

                if (in_array($reason, self::INCREASE_ONLY_REASONS, true) && $qty <= 0) {
                    $validator->errors()->add(
                        "items.{$index}.unit_quantity",
                        'Untuk alasan saldo awal atau ditemukan, jumlah penyesuaian wajib bernilai positif (penambahan).'
                    );
                }
            }
        });
    }
}
