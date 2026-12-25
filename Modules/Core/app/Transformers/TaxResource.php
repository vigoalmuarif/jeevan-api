<?php

declare(strict_types=1);

namespace Modules\Core\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Enums\TaxScope;
use Modules\Core\Enums\TaxType;

class TaxResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $typeEnum = TaxType::tryFrom((string) $this->type);
        $scopeEnum = TaxScope::tryFrom((string) $this->scope);

        return [
            'id' => (int) $this->id,
            'code' => (string) $this->code,
            'name' => (string) $this->name,
            'rate' => (float) $this->rate,
            'type' => (string) $this->type,
            'type_label' => $typeEnum?->label() ?? (string) $this->type,
            'scope' => (string) $this->scope,
            'scope_label' => $scopeEnum?->label() ?? (string) $this->scope,
            'is_default_sales' => (bool) $this->is_default_sales,
            'is_default_purchase' => (bool) $this->is_default_purchase,
            'is_active' => (bool) $this->is_active,
            'description' => $this->description,
            'sort_order' => (int) $this->sort_order,
            'products_count' => $this->when(
                array_key_exists('products_count', $this->resource->getAttributes()),
                fn () => (int) $this->products_count,
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
