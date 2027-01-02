<?php

declare(strict_types=1);

namespace Modules\Partner\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Partner\Http\Requests\PartnerImportRequest;
use Modules\Partner\Services\CustomerImportExportService;
use Modules\Partner\Services\SupplierImportExportService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PartnerImportController extends BaseController
{
    public function __construct(
        private readonly SupplierImportExportService $supplierImportService,
        private readonly CustomerImportExportService $customerImportService,
    ) {}

    public function supplierTemplate(): BinaryFileResponse
    {
        return $this->supplierImportService->downloadTemplate();
    }

    public function supplierExport(Request $request): BinaryFileResponse
    {
        return $this->supplierImportService->exportExisting($request);
    }

    public function supplierPreview(PartnerImportRequest $request): JsonResponse
    {
        $result = $this->supplierImportService->preview(
            file: $request->file('file'),
            options: $request->validated(),
        );

        return $this->success(
            $result,
            $result['valid'] ? 'Validasi berhasil tanpa error.' : 'Ditemukan kesalahan validasi pada file Excel.',
        );
    }

    public function supplierImport(PartnerImportRequest $request): JsonResponse
    {
        $result = $this->supplierImportService->import(
            file: $request->file('file'),
            options: $request->validated(),
        );

        return $this->created($result, 'Import data pemasok berhasil diselesaikan.');
    }

    public function customerTemplate(): BinaryFileResponse
    {
        return $this->customerImportService->downloadTemplate();
    }

    public function customerExport(Request $request): BinaryFileResponse
    {
        return $this->customerImportService->exportExisting($request);
    }

    public function customerPreview(PartnerImportRequest $request): JsonResponse
    {
        $result = $this->customerImportService->preview(
            file: $request->file('file'),
            options: $request->validated(),
        );

        return $this->success(
            $result,
            $result['valid'] ? 'Validasi berhasil tanpa error.' : 'Ditemukan kesalahan validasi pada file Excel.',
        );
    }

    public function customerImport(PartnerImportRequest $request): JsonResponse
    {
        $result = $this->customerImportService->import(
            file: $request->file('file'),
            options: $request->validated(),
        );

        return $this->created($result, 'Import data pelanggan berhasil diselesaikan.');
    }
}
