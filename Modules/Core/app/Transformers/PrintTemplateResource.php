<?php

declare(strict_types=1);

namespace Modules\Core\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Enums\PrintDocumentType;
use Modules\Core\Enums\PrintLayoutVariant;
use Modules\Core\Enums\PrintPaperSize;
use Modules\Core\Models\PrintTemplate;
use Modules\Core\Services\PrintTemplateConfigSanitizer;

/**
 * @mixin PrintTemplate
 */
class PrintTemplateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $docEnum = PrintDocumentType::tryFrom((string) $this->document_type);
        $paperEnum = PrintPaperSize::tryFrom((string) $this->paper_size);
        $layoutEnum = PrintLayoutVariant::tryFrom((string) $this->layout_variant);

        $mergedConfig = $docEnum !== null
            ? app(PrintTemplateConfigSanitizer::class)->mergeWithDefaults($docEnum, $this->config)
            : ($this->config ?? []);

        return [
            'id' => (int) $this->id,
            'document_type' => (string) $this->document_type,
            'document_type_label' => $docEnum?->label() ?? (string) $this->document_type,
            'category' => $docEnum?->category() ?? 'general',
            'name' => (string) $this->name,
            'paper_size' => (string) $this->paper_size,
            'paper_size_label' => $paperEnum?->label() ?? (string) $this->paper_size,
            'layout_variant' => (string) $this->layout_variant,
            'layout_variant_label' => $layoutEnum?->label() ?? (string) $this->layout_variant,
            'config' => $mergedConfig,
            'raw_config' => $this->config ?? [],
            'is_default' => (bool) $this->is_default,
            'is_active' => (bool) $this->is_active,
            'assignments_count' => (int) ($this->assignments_count ?? 0),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
