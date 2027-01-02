<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PushCustomerDisplayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string,mixed>
     */
    public function rules(): array
    {
        return [
            'payload' => ['required', 'array'],
            'payload.state' => ['required', 'string', 'in:idle,cart,payment,completed'],
            'payload.order' => ['required', 'array'],
            'payload.order.order_type' => ['nullable', 'string', 'max:30'],
            'payload.order.table_name' => ['nullable', 'string', 'max:120'],
            'payload.order.customer_name' => ['nullable', 'string', 'max:120'],
            'payload.order.voucher_code' => ['nullable', 'string', 'max:60'],
            'payload.order.items' => ['present', 'array', 'max:200'],
            'payload.order.items.*.key' => ['required', 'string', 'max:120'],
            'payload.order.items.*.name' => ['required', 'string', 'max:200'],
            'payload.order.items.*.variant_name' => ['nullable', 'string', 'max:120'],
            'payload.order.items.*.unit_name' => ['required', 'string', 'max:60'],
            'payload.order.items.*.quantity' => ['required', 'numeric', 'min:0'],
            'payload.order.items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'payload.order.items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'payload.order.items.*.line_total' => ['required', 'numeric', 'min:0'],
            'payload.order.items.*.modifiers' => ['nullable', 'array', 'max:30'],
            'payload.order.items.*.modifiers.*' => ['string', 'max:120'],
            'payload.order.items.*.bundle_items' => ['nullable', 'array', 'max:30'],
            'payload.order.items.*.bundle_items.*' => ['string', 'max:160'],
            'payload.order.items.*.notes' => ['nullable', 'string', 'max:255'],
            'payload.order.applied_promos' => ['nullable', 'array', 'max:30'],
            'payload.order.applied_promos.*.name' => ['required', 'string', 'max:160'],
            'payload.order.applied_promos.*.amount' => ['required', 'numeric', 'min:0'],
            'payload.order.summary' => ['required', 'array'],
            'payload.order.summary.item_count' => ['required', 'numeric', 'min:0'],
            'payload.order.summary.subtotal' => ['required', 'numeric', 'min:0'],
            'payload.order.summary.total_discount' => ['required', 'numeric', 'min:0'],
            'payload.order.summary.service_charge' => ['required', 'numeric', 'min:0'],
            'payload.order.summary.tax_amount' => ['required', 'numeric', 'min:0'],
            'payload.order.summary.rounding_amount' => ['nullable', 'numeric'],
            'payload.order.summary.grand_total' => ['required', 'numeric', 'min:0'],
            'payload.payment' => ['nullable', 'array'],
            'payload.payment.method_code' => ['nullable', 'string', 'max:40'],
            'payload.payment.method_name' => ['nullable', 'string', 'max:100'],
            'payload.payment.paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payload.payment.change_amount' => ['nullable', 'numeric', 'min:0'],
            'payload.payment.is_qris' => ['nullable', 'boolean'],
            'payload.payment.qris_payload' => ['nullable', 'string', 'max:1000'],
            'payload.payment.qris_image_url' => ['nullable', 'string', 'max:500'],
            'payload.completed' => ['nullable', 'array'],
            'payload.completed.transaction_number' => ['nullable', 'string', 'max:80'],
            'payload.completed.grand_total' => ['nullable', 'numeric', 'min:0'],
            'payload.completed.paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payload.completed.change_amount' => ['nullable', 'numeric', 'min:0'],
            'payload.completed.payment_summary' => ['nullable', 'string', 'max:200'],
            'payload.config' => ['nullable', 'array'],
            'payload.config.welcome_message' => ['nullable', 'string', 'max:120'],
            'payload.config.thank_you_message' => ['nullable', 'string', 'max:120'],
            'payload.config.completed_display_seconds' => ['nullable', 'integer', 'min:3', 'max:30'],
            'payload.config.qris_payload' => ['nullable', 'string', 'max:1000'],
            'payload.config.qris_image_url' => ['nullable', 'string', 'max:500'],
            'payload.config.idle_banners' => ['nullable', 'array', 'max:10'],
            'payload.config.idle_banners.*' => ['string', 'max:500'],
            'payload.config.banner_interval_seconds' => ['nullable', 'integer', 'min:3', 'max:30'],
        ];
    }
}
