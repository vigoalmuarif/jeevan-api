<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Sales\Support\PosIndustryPresets;

class UpdateBranchPosSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'default_ui_mode' => ['nullable', 'string', Rule::in(PosIndustryPresets::allowedUiModes())],
            'print_template' => ['nullable', 'string', Rule::in(PosIndustryPresets::allowedPrintTemplates())],
            'service_charge_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'allow_decimal_qty' => ['nullable', 'boolean'],
            'enable_item_notes' => ['nullable', 'boolean'],
            'barcode_fast_scan' => ['nullable', 'boolean'],
            'require_customer' => ['nullable', 'boolean'],
            'enabled_order_types' => ['nullable', 'array', 'min:1'],
            'enabled_order_types.*' => ['string', Rule::in(PosIndustryPresets::allowedFnbOrderTypes())],
            'payment_flow' => ['nullable', 'string', Rule::in(PosIndustryPresets::allowedPaymentFlows())],
            'auto_cleaning_after_payment' => ['nullable', 'boolean'],
            'enable_kitchen_display' => ['nullable', 'boolean'],
            'channel_price_lists' => ['nullable', 'array'],
            'channel_price_lists.dine_in' => ['nullable', 'integer', 'min:1'],
            'channel_price_lists.takeaway' => ['nullable', 'integer', 'min:1'],
            'channel_price_lists.delivery' => ['nullable', 'integer', 'min:1'],
            'delivery_channels' => ['nullable', 'array', 'max:20'],
            'delivery_channels.*.code' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_-]+$/i'],
            'delivery_channels.*.name' => ['required', 'string', 'max:60'],
            'delivery_channels.*.price_list_id' => ['nullable', 'integer', 'min:1'],
            'discount_policy' => ['nullable', 'array'],
            'discount_policy.allow_manual_ad_hoc_discount' => ['nullable', 'boolean'],
            'discount_policy.max_cashier_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'discount_policy.max_cashier_discount_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'discount_policy.require_reason_for_manual_discount' => ['nullable', 'boolean'],
            'customer_display' => ['nullable', 'array'],
            'customer_display.welcome_message' => ['nullable', 'string', 'max:120'],
            'customer_display.thank_you_message' => ['nullable', 'string', 'max:120'],
            'customer_display.completed_display_seconds' => ['nullable', 'integer', 'min:3', 'max:30'],
            'customer_display.qris_payload' => ['nullable', 'string', 'max:1000'],
            'customer_display.qris_image_url' => ['nullable', 'string', 'max:500'],
            'customer_display.idle_banners' => ['nullable', 'array', 'max:10'],
            'customer_display.idle_banners.*' => ['string', 'max:500'],
            'customer_display.banner_interval_seconds' => ['nullable', 'integer', 'min:3', 'max:30'],
            'extra_config' => ['nullable', 'array'],
        ];
    }
}
