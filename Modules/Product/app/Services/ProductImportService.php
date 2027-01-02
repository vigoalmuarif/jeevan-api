<?php

declare(strict_types=1);

namespace Modules\Product\Services;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Core\Helpers\MerchantContext;
use Modules\Product\Enums\ProductImportMode;
use Modules\Product\Enums\ProductImportStatus;
use Modules\Product\Excel\ProductImportSchema;
use Modules\Product\Excel\ProductTemplateExport;
use Modules\Product\Jobs\ExecuteProductImportJob;
use Modules\Product\Jobs\ValidateProductImportJob;
use Modules\Product\Models\ProductImportError;
use Modules\Product\Models\ProductImportJob;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductImportService
{
    public function __construct(
        private readonly ProductImportLookupService $lookupService,
        private readonly ProductImportExecutorService $executorService,
    ) {}

    public function downloadTemplate(): BinaryFileResponse
    {
        $merchantId = $this->requireMerchant();
        $references = $this->lookupService->templateReferences($merchantId);
        $filename = 'template-import-produk-'.now()->format('Ymd-His').'.xlsx';

        return Excel::download(new ProductTemplateExport($references), $filename);
    }

    public function listHistory(Request $request): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();
        $perPage = max(5, min(50, (int) $request->integer('per_page', 15)));

        return ProductImportJob::query()
            ->where('merchant_id', $merchantId)
            ->with('user:id,name,email')
            ->latest('id')
            ->paginate($perPage);
    }

    public function find(int $importJobId): ProductImportJob
    {
        $merchantId = $this->requireMerchant();

        return ProductImportJob::query()
            ->where('merchant_id', $merchantId)
            ->with('user:id,name,email')
            ->findOrFail($importJobId);
    }

    public function listErrors(int $importJobId, Request $request): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();
        $job = ProductImportJob::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($importJobId);

        $perPage = max(10, min(100, (int) $request->integer('per_page', 25)));
        $sheetFilter = trim((string) $request->input('sheet_name', ''));

        return ProductImportError::query()
            ->where('merchant_id', $merchantId)
            ->where('product_import_job_id', $job->id)
            ->when($sheetFilter !== '', fn ($q) => $q->where('sheet_name', $sheetFilter))
            ->orderBy('row_number')
            ->orderBy('id')
            ->paginate($perPage);
    }

    public function downloadErrorReport(int $importJobId): StreamedResponse
    {
        $merchantId = $this->requireMerchant();
        $job = ProductImportJob::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($importJobId);

        if ($job->error_report_path === null || ! Storage::disk('local')->exists($job->error_report_path)) {
            throw ValidationException::withMessages([
                'error_report' => 'Laporan error tidak tersedia untuk sesi import ini.',
            ]);
        }

        $safeBase = Str::slug(pathinfo($job->original_filename, PATHINFO_FILENAME)) ?: 'import-produk';

        return Storage::disk('local')->download(
            $job->error_report_path,
            "laporan-error-{$safeBase}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        );
    }

    /**
     * Unggah file Excel ke private storage, buat record job, dan jalankan validasi dry-run.
     *
     * @param  array<string, mixed>  $validated
     */
    public function uploadAndValidate(UploadedFile $file, array $validated): ProductImportJob
    {
        $merchantId = $this->requireMerchant();
        $uuid = (string) Str::uuid();
        $extension = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
        $storedPath = $file->storeAs(
            "merchants/{$merchantId}/product-imports",
            "{$uuid}.{$extension}",
            'local',
        );

        if (! $storedPath) {
            throw new \RuntimeException('File Excel gagal disimpan ke penyimpanan server.');
        }

        $mode = ProductImportMode::from((string) ($validated['mode'] ?? ProductImportMode::CreateOnly->value));
        $options = [
            'auto_create_categories' => (bool) ($validated['auto_create_categories'] ?? false),
            'auto_create_brands' => (bool) ($validated['auto_create_brands'] ?? false),
            'auto_post_opening_stock' => (bool) ($validated['auto_post_opening_stock'] ?? false),
        ];

        $job = new ProductImportJob;
        $job->uuid = $uuid;
        $job->merchant_id = $merchantId;
        $job->user_id = auth()->guard('merchant')->id();
        $job->mode = $mode;
        $job->status = ProductImportStatus::Uploaded;
        $job->original_filename = Str::limit($file->getClientOriginalName(), 255, '');
        $job->file_path = $storedPath;
        $job->options = $options;
        $job->save();

        if ($this->shouldProcessAsynchronously($file->getSize() ?: 0)) {
            $job->forceFill(['status' => ProductImportStatus::Validating])->save();
            ValidateProductImportJob::dispatch($job->id, $merchantId);

            return $job->refresh()->load('user:id,name,email');
        }

        return $this->executorService->validateJob($job)->load('user:id,name,email');
    }

    public function execute(int $importJobId): ProductImportJob
    {
        $merchantId = $this->requireMerchant();

        $job = DB::transaction(function () use ($merchantId, $importJobId): ProductImportJob {
            $job = ProductImportJob::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($importJobId);

            if (! $job->status->canExecute()) {
                throw ValidationException::withMessages([
                    'status' => "Sesi import berstatus '{$job->status->label()}' dan tidak dapat dieksekusi.",
                ]);
            }

            if (! Storage::disk('local')->exists($job->file_path)) {
                throw ValidationException::withMessages([
                    'file' => 'File Excel untuk sesi import ini sudah tidak tersedia. Silakan unggah ulang.',
                ]);
            }

            $job->forceFill(['status' => ProductImportStatus::Queued])->save();

            return $job;
        });

        $runAsync = $job->total_rows > ProductImportSchema::SYNC_ROW_THRESHOLD
            && config('queue.default') !== 'sync';

        if ($runAsync) {
            ExecuteProductImportJob::dispatch($job->id, $merchantId);

            return $job->refresh()->load('user:id,name,email');
        }

        return $this->executorService->executeJob($job)->load('user:id,name,email');
    }

    public function cancel(int $importJobId): ProductImportJob
    {
        $merchantId = $this->requireMerchant();

        return DB::transaction(function () use ($merchantId, $importJobId): ProductImportJob {
            $job = ProductImportJob::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($importJobId);

            if (! $job->status->canCancel()) {
                throw ValidationException::withMessages([
                    'status' => "Sesi import berstatus '{$job->status->label()}' tidak dapat dibatalkan.",
                ]);
            }

            $job->forceFill([
                'status' => ProductImportStatus::Cancelled,
                'finished_at' => now(),
            ])->save();

            return $job->refresh()->load('user:id,name,email');
        });
    }

    private function shouldProcessAsynchronously(int $fileBytes): bool
    {
        // File > 1 MB dan driver queue non-sync diproses di background agar request HTTP tetap responsif
        return $fileBytes > 1024 * 1024 && config('queue.default') !== 'sync';
    }

    private function requireMerchant(): int
    {
        abort_unless(MerchantContext::check(), 403, 'Merchant context is required.');

        return (int) MerchantContext::id();
    }
}
