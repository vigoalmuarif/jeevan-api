<?php

declare(strict_types=1);

namespace Modules\Product\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Product\Models\ProductImportJob;

/**
 * @mixin ProductImportJob
 */
class ProductImportJobResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $total = (int) $this->total_rows;
        $processed = (int) $this->processed_rows;
        $progress = $total > 0
            ? (int) min(100, round(($processed / $total) * 100))
            : ($this->status->value === 'completed' ? 100 : 0);

        return [
            'id' => (int) $this->id,
            'uuid' => (string) $this->uuid,
            'mode' => $this->mode->value,
            'mode_label' => $this->mode->label(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'is_in_progress' => $this->status->isInProgress(),
            'is_terminal' => $this->status->isTerminal(),
            'can_execute' => $this->status->canExecute(),
            'can_cancel' => $this->status->canCancel(),
            'original_filename' => (string) $this->original_filename,
            'has_error_report' => $this->error_report_path !== null,
            'options' => [
                'auto_create_categories' => (bool) ($this->options['auto_create_categories'] ?? false),
                'auto_create_brands' => (bool) ($this->options['auto_create_brands'] ?? false),
                'auto_post_opening_stock' => (bool) ($this->options['auto_post_opening_stock'] ?? false),
            ],
            'summary' => $this->summary,
            'total_rows' => $total,
            'processed_rows' => $processed,
            'failed_rows_count' => (int) $this->failed_rows_count,
            'progress_percentage' => $progress,
            'failure_message' => $this->failure_message,
            'uploaded_by' => $this->whenLoaded('user', fn () => $this->user ? [
                'id' => (int) $this->user->id,
                'name' => (string) $this->user->name,
                'email' => (string) $this->user->email,
            ] : null),
            'validated_at' => $this->validated_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
