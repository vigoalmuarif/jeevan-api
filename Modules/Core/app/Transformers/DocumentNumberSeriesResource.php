<?php

declare(strict_types=1);

namespace Modules\Core\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Enums\DocumentSeriesType;
use Modules\Core\Services\DocumentNumberSeriesService;

class DocumentNumberSeriesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $typeEnum = DocumentSeriesType::tryFrom((string) $this->document_type);
        $seriesService = app(DocumentNumberSeriesService::class);

        return [
            'id' => (int) $this->id,
            'document_type' => (string) $this->document_type,
            'module' => (string) $this->module,
            'module_label' => $typeEnum?->moduleLabel() ?? (string) $this->module,
            'name' => (string) $this->name,
            'prefix' => (string) $this->prefix,
            'separator' => (string) ($this->separator ?? ''),
            'date_format' => (string) $this->date_format,
            'reset_period' => (string) $this->reset_period,
            'padding_length' => (int) $this->padding_length,
            'next_number' => (int) $this->next_number,
            'is_active' => (bool) $this->is_active,
            'preview_number' => $seriesService->formatPreview($this->resource),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
