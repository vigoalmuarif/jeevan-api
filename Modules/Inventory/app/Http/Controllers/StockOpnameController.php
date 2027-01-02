<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Modules\Core\Abstracts\BaseController;
use Modules\Inventory\Http\Requests\AddStockOpnameItemsRequest;
use Modules\Inventory\Http\Requests\CancelStockOpnameRequest;
use Modules\Inventory\Http\Requests\ImportStockOpnameCsvRequest;
use Modules\Inventory\Http\Requests\PostStockOpnameRequest;
use Modules\Inventory\Http\Requests\RecountStockOpnameRequest;
use Modules\Inventory\Http\Requests\SaveStockOpnameCountsRequest;
use Modules\Inventory\Http\Requests\StockOpnameIndexRequest;
use Modules\Inventory\Http\Requests\StockOpnameItemsRequest;
use Modules\Inventory\Http\Requests\StoreStockOpnameRequest;
use Modules\Inventory\Http\Requests\SubmitStockOpnameRequest;
use Modules\Inventory\Http\Requests\UpdateStockOpnameRequest;
use Modules\Inventory\Services\InventoryPdfService;
use Modules\Inventory\Services\StockOpnameService;
use Modules\Inventory\Transformers\StockOpnameListResource;
use Modules\Inventory\Transformers\StockOpnameResource;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockOpnameController extends BaseController
{
    public function __construct(
        protected StockOpnameService $stockOpnameService,
        protected InventoryPdfService $pdfService,
    ) {}

    public function index(StockOpnameIndexRequest $request): AnonymousResourceCollection
    {
        return StockOpnameListResource::collection(
            $this->stockOpnameService->getPaginated($request)
        );
    }

    public function summary(StockOpnameIndexRequest $request): JsonResponse
    {
        return $this->success($this->stockOpnameService->getSummary($request));
    }

    public function options(): JsonResponse
    {
        return $this->success($this->stockOpnameService->getOptions());
    }

    public function productOptions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return $this->success($this->stockOpnameService->searchProductOptions(
            (int) $validated['warehouse_id'],
            (string) ($validated['search'] ?? ''),
            (int) ($validated['per_page'] ?? 20),
        ));
    }

    public function show(int $stockOpname): JsonResponse
    {
        return $this->success(
            new StockOpnameResource($this->stockOpnameService->findForCurrentMerchant($stockOpname))
        );
    }

    public function store(StoreStockOpnameRequest $request): JsonResponse
    {
        $result = $this->stockOpnameService->create($request->validated());

        return $this->created([
            'opname' => $result['primary'],
            'created_opnames' => $result['created_opnames'],
        ], count($result['created_opnames']) > 1
            ? 'Paket sesi Stock Opname cabang berhasil dibuat.'
            : 'Sesi Stock Opname berhasil dibuat.');
    }

    public function update(UpdateStockOpnameRequest $request, int $stockOpname): JsonResponse
    {
        return $this->success(
            new StockOpnameResource($this->stockOpnameService->update($stockOpname, $request->validated())),
            'Draft Stock Opname berhasil diperbarui.'
        );
    }

    public function destroy(int $stockOpname): JsonResponse
    {
        $this->stockOpnameService->delete($stockOpname);

        return $this->noContent();
    }

    public function start(int $stockOpname): JsonResponse
    {
        return $this->success(
            new StockOpnameResource($this->stockOpnameService->start($stockOpname)),
            'Sesi Stock Opname dimulai. Snapshot stok dan batch telah dibuat.'
        );
    }

    public function items(StockOpnameItemsRequest $request, int $stockOpname): JsonResponse
    {
        return $this->success($this->stockOpnameService->getItems($stockOpname, $request));
    }

    public function barcodeLookup(Request $request, int $stockOpname): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:100'],
            'auto_add' => ['nullable', 'boolean'],
        ]);

        return $this->success($this->stockOpnameService->lookupBarcode(
            $stockOpname,
            (string) $validated['code'],
            filter_var($validated['auto_add'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ));
    }

    public function addItems(AddStockOpnameItemsRequest $request, int $stockOpname): JsonResponse
    {
        return $this->success(
            $this->stockOpnameService->addItems($stockOpname, $request->validated('product_variant_ids')),
            'Produk berhasil ditambahkan ke sesi Stock Opname.'
        );
    }

    public function saveCounts(SaveStockOpnameCountsRequest $request, int $stockOpname): JsonResponse
    {
        return $this->success(
            $this->stockOpnameService->saveCounts($stockOpname, $request->validated('items')),
            'Hasil hitung fisik berhasil disimpan.'
        );
    }

    public function submit(SubmitStockOpnameRequest $request, int $stockOpname): JsonResponse
    {
        $data = $request->validated();

        return $this->success(
            new StockOpnameResource($this->stockOpnameService->submit(
                $stockOpname,
                filter_var($data['treat_uncounted_as_zero'] ?? false, FILTER_VALIDATE_BOOLEAN),
                filter_var($data['skip_uncounted'] ?? false, FILTER_VALIDATE_BOOLEAN),
            )),
            'Hasil hitung berhasil diajukan untuk review.'
        );
    }

    public function varianceReview(int $stockOpname): JsonResponse
    {
        return $this->success($this->stockOpnameService->getVarianceReview($stockOpname));
    }

    public function recount(RecountStockOpnameRequest $request, int $stockOpname): JsonResponse
    {
        $data = $request->validated();

        return $this->success(
            new StockOpnameResource($this->stockOpnameService->requestRecount(
                $stockOpname,
                $data['item_ids'],
                $data['recount_note'],
            )),
            'Permintaan hitung ulang telah dikirim ke sesi hitung.'
        );
    }

    public function post(PostStockOpnameRequest $request, int $stockOpname): JsonResponse
    {
        $allowFastTrack = filter_var($request->validated('allow_fast_track') ?? false, FILTER_VALIDATE_BOOLEAN);

        return $this->success(
            new StockOpnameResource($this->stockOpnameService->post($stockOpname, $allowFastTrack)),
            'Stock Opname berhasil diposting permanen ke buku besar stok.'
        );
    }

    public function cancel(CancelStockOpnameRequest $request, int $stockOpname): JsonResponse
    {
        return $this->success(
            new StockOpnameResource($this->stockOpnameService->cancel(
                $stockOpname,
                (string) $request->validated('cancel_reason'),
            )),
            'Sesi Stock Opname berhasil dibatalkan.'
        );
    }

    public function exportWorksheet(Request $request, int $stockOpname): StreamedResponse|BinaryFileResponse
    {
        if (strtolower((string) $request->query('format', 'csv')) === 'xlsx') {
            return $this->stockOpnameService->downloadExportWorksheetExcel($stockOpname);
        }

        return $this->stockOpnameService->streamExportWorksheetCsv($stockOpname);
    }

    public function importWorksheet(ImportStockOpnameCsvRequest $request, int $stockOpname): JsonResponse
    {
        return $this->success(
            $this->stockOpnameService->importWorksheetCsv($stockOpname, $request->file('file')),
            'Lembar kerja berhasil diimpor.'
        );
    }

    public function exportVariance(int $stockOpname): StreamedResponse
    {
        return $this->stockOpnameService->streamExportVarianceCsv($stockOpname);
    }

    public function pdf(Request $request, int $stockOpname): Response
    {
        [$pdf, $filename] = $this->pdfService->stockOpname($stockOpname);

        return $this->pdfService->toResponse($pdf, $filename, $request->boolean('download'));
    }
}
