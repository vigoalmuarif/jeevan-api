<?php

namespace Modules\Purchase\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Modules\Core\Helpers\MerchantContext;
use Modules\Purchase\Enums\PaymentMethod;

/**
 * Membuat pembayaran ke supplier dengan alokasi ke faktur. Izin diperiksa di route.
 * Aturan bisnis (faktur posted, belum lunas, supplier sama, nominal <= sisa hutang) diperiksa
 * service di bawah kunci baris; di sini hanya format dan kepemilikan merchant.
 */
class StorePurchasePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $merchantId = MerchantContext::id();

        return [
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('merchant_id', $merchantId)],
            'payment_date' => ['required', 'date'],
            'payment_method_id' => Schema::hasTable('payment_methods')
                ? [
                    'nullable',
                    'integer',
                    Rule::exists('payment_methods', 'id')
                        ->where('merchant_id', $merchantId)
                        ->where('is_active', true)
                        ->whereIn('scope', ['purchase', 'both'])
                        ->whereNull('deleted_at'),
                ]
                : ['nullable', 'integer'],
            'cash_bank_account_id' => Schema::hasTable('cash_bank_accounts')
                ? [
                    'nullable',
                    'integer',
                    Rule::exists('cash_bank_accounts', 'id')
                        ->where('merchant_id', $merchantId)
                        ->where('is_active', true)
                        ->whereNull('deleted_at'),
                ]
                : ['nullable', 'integer'],
            'payment_method' => ['required_without:payment_method_id', 'nullable', Rule::enum(PaymentMethod::class)->except([PaymentMethod::DebitNote])],
            'reference_number' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:1000'],
            // Opsional: bila dikirim harus sama dengan jumlah alokasi (cegah salah ketik).
            'amount' => ['nullable', 'decimal:0,4'],
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*.purchase_invoice_id' => ['required', 'integer', 'distinct'],
            'allocations.*.amount' => ['required', 'decimal:0,4', 'gt:0'],
        ];
    }
}
