<?php

declare(strict_types=1);

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Http\Requests\UpdateDocumentNumberSeriesRequest;
use Modules\Core\Services\DocumentNumberSeriesService;
use Modules\Core\Transformers\DocumentNumberSeriesResource;

class DocumentNumberSeriesController extends BaseController
{
    public function __construct(
        private readonly DocumentNumberSeriesService $seriesService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $items = $this->seriesService->list($request->all());

        return $this->success(DocumentNumberSeriesResource::collection($items)->resolve($request));
    }

    public function update(UpdateDocumentNumberSeriesRequest $request, int $series): JsonResponse
    {
        $model = $this->seriesService->update($series, $request->validated());

        return $this->success(
            DocumentNumberSeriesResource::make($model)->resolve($request),
            'Format penomoran dokumen berhasil diperbarui.'
        );
    }

    public function seedDefaults(Request $request): JsonResponse
    {
        $merchant = MerchantContext::getOrFail();
        $items = $this->seriesService->seedDefaultsForMerchant((int) $merchant->id);

        return $this->success(
            DocumentNumberSeriesResource::collection($items)->resolve($request),
            'Seri penomoran dokumen default berhasil dimuat.'
        );
    }
}
