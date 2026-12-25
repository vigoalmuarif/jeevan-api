<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Modules\Core\Abstracts\BaseController;
use Modules\Purchase\Http\Requests\GoodsReceiptIndexRequest;
use Modules\Purchase\Http\Requests\GoodsReceiptProductUnitsRequest;
use Modules\Purchase\Http\Requests\StoreGoodsReceiptRequest;
use Modules\Purchase\Http\Requests\VoidGoodsReceiptRequest;
use Modules\Purchase\Services\GoodsReceiptService;
use Modules\Purchase\Services\PurchasePdfService;
use Modules\Purchase\Transformers\GoodsReceiptListResource;
use Modules\Purchase\Transformers\GoodsReceiptResource;

class GoodsReceiptController extends BaseController
{
    public function __construct(private readonly GoodsReceiptService $goodsReceipts) {}

    public function index(GoodsReceiptIndexRequest $request): AnonymousResourceCollection
    {
        return GoodsReceiptListResource::collection(
            $this->goodsReceipts->getPaginated($request)
        );
    }

    public function summary(Request $request): JsonResponse
    {
        return $this->success($this->goodsReceipts->getSummary($request));
    }

    public function options(): JsonResponse
    {
        return $this->success($this->goodsReceipts->getOptions());
    }

    public function productUnits(GoodsReceiptProductUnitsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        return $this->success(
            $this->goodsReceipts->searchProductUnits(
                $validated['search'] ?? '',
                isset($validated['supplier_id']) ? (int) $validated['supplier_id'] : null,
            )
        );
    }

    public function show(int $goodsReceipt): JsonResponse
    {
        return $this->success(new GoodsReceiptResource($this->goodsReceipts->find($goodsReceipt)));
    }

    public function store(StoreGoodsReceiptRequest $request): JsonResponse
    {
        $data = $request->validated();
        $receipt = $this->goodsReceipts->create($data, $data['items']);

        return $this->created(
            new GoodsReceiptResource($this->goodsReceipts->find($receipt->id)),
            'Draft penerimaan barang berhasil dibuat.'
        );
    }

    public function update(StoreGoodsReceiptRequest $request, int $goodsReceipt): JsonResponse
    {
        $data = $request->validated();
        $this->goodsReceipts->update($goodsReceipt, $data, $data['items']);

        return $this->success(
            new GoodsReceiptResource($this->goodsReceipts->find($goodsReceipt)),
            'Draft penerimaan barang berhasil diperbarui.'
        );
    }

    public function destroy(int $goodsReceipt): JsonResponse
    {
        $this->goodsReceipts->delete($goodsReceipt);

        return $this->noContent();
    }

    public function post(int $goodsReceipt): JsonResponse
    {
        $this->goodsReceipts->post($goodsReceipt);

        return $this->success(
            new GoodsReceiptResource($this->goodsReceipts->find($goodsReceipt)),
            'Penerimaan barang berhasil diposting.'
        );
    }

    public function void(VoidGoodsReceiptRequest $request, int $goodsReceipt): JsonResponse
    {
        $this->goodsReceipts->void($goodsReceipt, $request->validated('void_reason'));

        return $this->success(
            new GoodsReceiptResource($this->goodsReceipts->find($goodsReceipt)),
            'Penerimaan barang berhasil dibatalkan.'
        );
    }

    public function pdf(Request $request, int $goodsReceipt, PurchasePdfService $pdfs): Response
    {
        [$pdf, $filename] = $pdfs->goodsReceipt($goodsReceipt);

        return $pdfs->toResponse($pdf, $filename, $request->boolean('download'));
    }
}
