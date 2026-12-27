<?php

declare(strict_types=1);

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Http\Requests\UpdateGeneralSettingRequest;
use Modules\Core\Services\GeneralSettingService;

class GeneralSettingController extends BaseController
{
    public function __construct(
        private readonly GeneralSettingService $generalSettingService,
    ) {}

    public function show(): JsonResponse
    {
        return $this->success($this->generalSettingService->get());
    }

    public function pricingDefaults(): JsonResponse
    {
        return $this->success($this->generalSettingService->getPricingDefaults());
    }

    public function update(UpdateGeneralSettingRequest $request): JsonResponse
    {
        $updated = $this->generalSettingService->update($request->validated());

        return $this->success($updated, 'Pengaturan umum merchant berhasil disimpan.');
    }
}
