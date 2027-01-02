<?php

declare(strict_types=1);

namespace Modules\Product\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Modules\Product\Enums\ProductImportStatus;
use Modules\Product\Models\ProductImportJob;

class PruneProductImportFilesCommand extends Command
{
    protected $signature = 'products:prune-import-files {--days=30 : Hapus file Excel import yang lebih lama dari jumlah hari ini}';

    protected $description = 'Menghapus file Excel sementara (.xlsx/.xls) & laporan error dari sesi import produk lama tanpa menghapus riwayat audit database.';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);

        $prunableStatuses = [
            ProductImportStatus::Completed->value,
            ProductImportStatus::Failed->value,
            ProductImportStatus::Cancelled->value,
            ProductImportStatus::ValidationFailed->value,
        ];

        $disk = Storage::disk('local');
        $prunedFiles = 0;
        $prunedJobs = 0;

        ProductImportJob::withoutGlobalScopes()
            ->whereIn('status', $prunableStatuses)
            ->where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->chunkById(200, function ($jobs) use ($disk, &$prunedFiles, &$prunedJobs): void {
                foreach ($jobs as $job) {
                    $deletedForJob = false;

                    if (! empty($job->file_path) && $disk->exists($job->file_path)) {
                        $disk->delete($job->file_path);
                        $prunedFiles++;
                        $deletedForJob = true;
                    }

                    if (! empty($job->error_report_path)) {
                        if ($disk->exists($job->error_report_path)) {
                            $disk->delete($job->error_report_path);
                            $prunedFiles++;
                        }
                        $job->forceFill(['error_report_path' => null])->save();
                        $deletedForJob = true;
                    }

                    if ($deletedForJob) {
                        $prunedJobs++;
                    }
                }
            });

        $this->info("Prune selesai: {$prunedFiles} file sementara dari {$prunedJobs} sesi import (> {$days} hari) telah dihapus.");

        return self::SUCCESS;
    }
}
