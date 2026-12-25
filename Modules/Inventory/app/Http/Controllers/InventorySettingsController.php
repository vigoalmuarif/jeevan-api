<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Http\Requests\UpdateInventorySettingsRequest;
use Modules\Inventory\Services\InventorySettingsResolver;
use Modules\Merchant\Models\Merchant;

class InventorySettingsController extends BaseController
{
    public function __construct(
        private readonly InventorySettingsResolver $resolver,
    ) {}

    public function show(): JsonResponse
    {
        return $this->success($this->payload());
    }

    public function update(UpdateInventorySettingsRequest $request): JsonResponse
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $merchant = Merchant::query()->findOrFail($merchantId);
        $validated = $request->validated();

        $metadata = is_array($merchant->metadata) ? $merchant->metadata : [];
        $inventoryMeta = is_array($metadata['inventory'] ?? null) ? $metadata['inventory'] : [];

        $inventoryMeta['allow_negative_stock'] = (bool) $validated['allow_negative_stock'];
        $inventoryMeta['block_expired_sale'] = (bool) $validated['block_expired_sale'];
        $inventoryMeta['expiry_critical_days'] = (int) $validated['expiry_critical_days'];
        $inventoryMeta['expiry_warning_days'] = (int) $validated['expiry_warning_days'];
        $inventoryMeta['request_separate_approver'] = (bool) $validated['request_separate_approver'];
        $inventoryMeta['transfer_require_request_from_dc'] = (bool) $validated['transfer_require_request_from_dc'];

        $metadata['inventory'] = $inventoryMeta;
        $merchant->metadata = $metadata;
        $merchant->save();

        MerchantContext::set($merchant->fresh());

        return $this->success($this->payload(), 'Pengaturan inventori berhasil disimpan.');
    }

    private function payload(): array
    {
        $settings = $this->resolver->get();

        return [
            'allow_negative_stock' => $settings->allowNegativeStock,
            'block_expired_sale' => $settings->blockExpiredSale,
            'expiry_critical_days' => $settings->expiryCriticalDays,
            'expiry_warning_days' => $settings->expiryWarningDays,
            'request_separate_approver' => $settings->requestSeparateApprover,
            'transfer_require_request_from_dc' => $settings->transferRequireRequestFromDc,
        ];
    }
}
