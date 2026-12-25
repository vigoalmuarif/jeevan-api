<?php

namespace Modules\Purchase\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\Tax;
use Modules\Merchant\Models\Merchant;
use Modules\Purchase\Http\Requests\UpdatePurchaseSettingsRequest;
use Modules\Purchase\Services\PurchaseSettingsResolver;

class PurchaseSettingsController extends BaseController
{
    public function __construct(
        private readonly PurchaseSettingsResolver $resolver,
    ) {}

    public function show(): JsonResponse
    {
        return $this->success($this->payload());
    }

    public function update(UpdatePurchaseSettingsRequest $request): JsonResponse
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $merchant = Merchant::query()->findOrFail($merchantId);
        $validated = $request->validated();

        $metadata = is_array($merchant->metadata) ? $merchant->metadata : [];
        $purchaseMeta = is_array($metadata['purchase'] ?? null) ? $metadata['purchase'] : [];

        $defaultTaxId = isset($validated['default_tax_id']) && $validated['default_tax_id'] !== null
            ? (int) $validated['default_tax_id']
            : null;
        $defaultTaxRate = (string) $validated['default_tax_rate'];

        if ($defaultTaxId !== null && Schema::hasTable('taxes')) {
            $tax = Tax::query()
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereIn('scope', ['purchase', 'both'])
                ->find($defaultTaxId);

            if ($tax) {
                $defaultTaxRate = (string) ((float) $tax->rate);
                Tax::query()
                    ->where('merchant_id', $merchantId)
                    ->where('id', '!=', $tax->id)
                    ->where('is_default_purchase', true)
                    ->update(['is_default_purchase' => false]);
                if (! $tax->is_default_purchase) {
                    $tax->is_default_purchase = true;
                    $tax->save();
                }
            }
        }

        $purchaseMeta['default_tax_id'] = $defaultTaxId;
        $purchaseMeta['default_tax_rate'] = $defaultTaxRate;
        $purchaseMeta['tax_in_cost'] = (bool) $validated['tax_in_cost'];
        $purchaseMeta['prices_include_tax'] = (bool) $validated['prices_include_tax'];
        $purchaseMeta['request_enabled'] = (bool) $validated['request_enabled'];
        $purchaseMeta['separate_approver'] = (bool) $validated['separate_approver'];
        $purchaseMeta['require_po'] = (bool) $validated['require_po'];
        $purchaseMeta['price_variance_tolerance_percent'] = (string) $validated['price_variance_tolerance_percent'];
        $purchaseMeta['block_invoice_on_variance_exceeded'] = (bool) $validated['block_invoice_on_variance_exceeded'];
        if (isset($validated['pr_product_scope'])) {
            $purchaseMeta['pr_product_scope'] = (string) $validated['pr_product_scope'];
        }

        if (isset($validated['print']) && is_array($validated['print'])) {
            $purchaseMeta['print'] = array_merge(
                is_array($purchaseMeta['print'] ?? null) ? $purchaseMeta['print'] : [],
                $validated['print'],
            );
        }

        $metadata['purchase'] = $purchaseMeta;
        $merchant->metadata = $metadata;
        $merchant->save();

        MerchantContext::set($merchant->fresh());

        return $this->success($this->payload(), 'Pengaturan pembelian berhasil disimpan.');
    }

    private function payload(): array
    {
        $settings = $this->resolver->get();
        $merchant = MerchantContext::get();
        $metadata = is_array($merchant?->metadata) ? $merchant->metadata : [];
        $print = is_array(data_get($metadata, 'purchase.print')) ? data_get($metadata, 'purchase.print') : [];

        return [
            'default_tax_id' => $settings->defaultTaxId,
            'default_tax_rate' => (float) $settings->defaultTaxRate,
            'tax_in_cost' => $settings->taxInCost,
            'prices_include_tax' => $settings->pricesIncludeTax,
            'request_enabled' => $settings->requestEnabled,
            'separate_approver' => $settings->separateApprover,
            'require_po' => $settings->requirePo,
            'price_variance_tolerance_percent' => (float) $settings->priceVarianceTolerancePercent,
            'block_invoice_on_variance_exceeded' => $settings->blockInvoiceOnVarianceExceeded,
            'pr_product_scope' => $settings->prProductScope,
            'print' => [
                'paper_size' => (string) ($print['paper_size'] ?? 'a4'),
                'orientation' => (string) ($print['orientation'] ?? 'portrait'),
                'company_name' => $print['company_name'] ?? ($merchant?->name ?? ''),
                'address' => $print['address'] ?? '',
                'phone' => $print['phone'] ?? '',
                'email' => $print['email'] ?? '',
                'tax_number' => $print['tax_number'] ?? '',
                'footer_note' => $print['footer_note'] ?? 'Dokumen ini dicetak secara otomatis oleh sistem Jeevan.',
            ],
        ];
    }
}
