<?php

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Core\Abstracts\BaseController;
use Modules\Inventory\Http\Requests\StockCardRequest;
use Modules\Inventory\Http\Requests\StockMutationIndexRequest;
use Modules\Inventory\Services\StockMutationService;
use Modules\Inventory\Transformers\StockMutationListResource;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockMutationController extends BaseController
{
    public function __construct(protected StockMutationService $stockMutationService) {}

    public function index(StockMutationIndexRequest $request): AnonymousResourceCollection
    {
        return StockMutationListResource::collection(
            $this->stockMutationService->getPaginated($request)
        );
    }

    public function summary(StockMutationIndexRequest $request): JsonResponse
    {
        return $this->success($this->stockMutationService->getSummary($request));
    }

    public function options(): JsonResponse
    {
        return $this->success($this->stockMutationService->getFilterOptions());
    }

    public function variantOptions(Request $request): JsonResponse
    {
        return $this->success($this->stockMutationService->getVariantOptions($request));
    }

    public function stockCard(StockCardRequest $request): JsonResponse
    {
        return $this->success($this->stockMutationService->getStockCard($request->validated()));
    }

    public function exportStockCard(StockCardRequest $request): StreamedResponse
    {
        return $this->stockMutationService->streamStockCardExportCsv($request->validated());
    }

    public function export(StockMutationIndexRequest $request): StreamedResponse
    {
        return $this->stockMutationService->streamExportCsv($request);
    }

    public function show(int $stockMutation): JsonResponse
    {
        return $this->success($this->stockMutationService->getDetail($stockMutation));
    }
}
