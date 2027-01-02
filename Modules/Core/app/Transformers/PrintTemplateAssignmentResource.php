<?php

declare(strict_types=1);

namespace Modules\Core\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Enums\PrintDocumentType;
use Modules\Core\Models\PrintTemplateAssignment;

/**
 * @mixin PrintTemplateAssignment
 */
class PrintTemplateAssignmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $docEnum = PrintDocumentType::tryFrom((string) $this->document_type);

        return [
            'id' => (int) $this->id,
            'document_type' => (string) $this->document_type,
            'document_type_label' => $docEnum?->label() ?? (string) $this->document_type,
            'scope_type' => (string) $this->scope_type,
            'scope_id' => (int) $this->scope_id,
            'print_template_id' => (int) $this->print_template_id,
            'template_name' => $this->whenLoaded('template', fn () => $this->template?->name),
            'paper_size' => $this->whenLoaded('template', fn () => $this->template?->paper_size),
            'layout_variant' => $this->whenLoaded('template', fn () => $this->template?->layout_variant),
            'overrides' => $this->overrides ?? [],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
