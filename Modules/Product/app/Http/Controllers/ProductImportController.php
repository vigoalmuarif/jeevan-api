<?php

declare(strict_types=1);

namespace Modules\Product\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Product\Enums\ProductImportMode;
use Modules\Product\Http\Requests\StoreProductImportRequest;
use Modules\Product\Services\ProductCatalogExportService;
use Modules\Product\Services\ProductImportService;
use Modules\Product\Transformers\ProductImportErrorResource;
use Modules\Product\Transformers\ProductImportJobResource;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductImportController extends BaseController
{
    public function __construct(
        private readonly ProductImportService $importService,
        private readonly ProductCatalogExportService $catalogExportService,
    ) {}

    public function downloadTemplate(): BinaryFileResponse
    {
        return $this->importService->downloadTemplate();
    }

    public function exportCatalog(Request $request): BinaryFileResponse
    {
        return $this->catalogExportService->exportCatalog($request);
    }

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->importService->listHistory($request);

        return $this->success([
            'items' => ProductImportJobResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreProductImportRequest $request): JsonResponse
    {
        $job = $this->importService->uploadAndValidate(
            file: $request->file('file'),
            validated: $request->validated(),
        );

        $message = match ($job->status->value) {
            'validated' => 'Validasi berhasil tanpa error. Siap untuk diimpor.',
            'validation_failed' => 'Ditemukan kesalahan validasi pada file Excel. Silakan periksa detail error.',
            'validating' => 'File berhasil diunggah dan sedang divalidasi di latar belakang.',
            default => 'File berhasil diunggah.',
        };

        return $this->created(new ProductImportJobResource($job), $message);
    }

    public function show(int $importJob): JsonResponse
    {
        return $this->success(new ProductImportJobResource($this->importService->find($importJob)));
    }

    public function errors(Request $request, int $importJob): JsonResponse
    {
        $paginator = $this->importService->listErrors($importJob, $request);

        return $this->success([
            'items' => ProductImportErrorResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function downloadErrorReport(int $importJob): StreamedResponse
    {
        return $this->importService->downloadErrorReport($importJob);
    }

    public function execute(Request $request, int $importJob): JsonResponse
    {
        $existing = $this->importService->find($importJob);
        $user = $request->user('merchant');

        if (
            $existing->mode === ProductImportMode::UpsertBySku
            && $user !== null
            && ! $user->hasRole('owner')
            && ! $user->can('product.update')
        ) {
            return $this->error(
                'Anda memerlukan izin product.update untuk mengeksekusi import mode perbarui via SKU.',
                403,
                null,
                'PERMISSION_DENIED',
            );
        }

        if (
            (bool) ($existing->options['auto_post_opening_stock'] ?? false)
            && $user !== null
            && ! $user->hasRole('owner')
            && ! ($user->can('inventory.adjustment.create') && $user->can('inventory.adjustment.approve') && $user->can('inventory.report'))
        ) {
            return $this->error(
                'Anda memerlukan izin Penyesuaian Stok (create, approve) dan Laporan Stok untuk langsung memposting Saldo Awal.',
                403,
                null,
                'PERMISSION_DENIED',
            );
        }

        $job = $this->importService->execute($importJob);

        $message = match ($job->status->value) {
            'completed' => 'Import produk berhasil diselesaikan.',
            'queued' => 'Import produk telah dimasukkan ke antrean pemrosesan.',
            'validation_failed' => 'Data berubah sejak validasi terakhir. Silakan periksa laporan error terbaru.',
            default => 'Proses import dijalankan.',
        };

        return $this->success(new ProductImportJobResource($job), $message);
    }

    public function cancel(int $importJob): JsonResponse
    {
        $job = $this->importService->cancel($importJob);

        return $this->success(new ProductImportJobResource($job), 'Sesi import berhasil dibatalkan.');
    }
}
