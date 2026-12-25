<?php

declare(strict_types=1);

namespace Modules\Core\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Enums\ReasonCategory;

class ReasonCodeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $categoryEnum = ReasonCategory::tryFrom((string) $this->category);

        return [
            'id' => (int) $this->id,
            'code' => (string) $this->code,
            'name' => (string) $this->name,
            'category' => (string) $this->category,
            'category_label' => $categoryEnum?->label() ?? (string) $this->category,
            'requires_note' => (bool) $this->requires_note,
            'requires_approval' => (bool) $this->requires_approval,
            'affects_inventory' => (bool) $this->affects_inventory,
            'is_system' => (bool) $this->is_system,
            'is_active' => (bool) $this->is_active,
            'description' => $this->description,
            'sort_order' => (int) $this->sort_order,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
