<?php

declare(strict_types=1);

namespace Modules\Product\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Core\Traits\MerchantAwareJob;
use Modules\Product\Enums\ProductImportStatus;
use Modules\Product\Models\ProductImportJob;
use Modules\Product\Services\ProductImportExecutorService;

class ValidateProductImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, MerchantAwareJob, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public readonly int $importJobId,
        int $merchantId,
    ) {
        $this->initializeMerchantAwareJob($merchantId);
    }

    public function handle(ProductImportExecutorService $executorService): void
    {
        $job = ProductImportJob::query()
            ->where('merchant_id', $this->merchantId)
            ->find($this->importJobId);

        if ($job === null || $job->status === ProductImportStatus::Cancelled) {
            return;
        }

        $executorService->validateJob($job);
    }
}
