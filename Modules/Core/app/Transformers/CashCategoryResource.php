<?php

declare(strict_types=1);

namespace Modules\Core\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\CashCategory;

/**
 * @mixin CashCategory
 */
class CashCategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'code' => $this->code,
            'name' => (string) $this->name,
            'direction' => (string) $this->direction,
            'classification' => $this->classification->value,
            'classification_label' => $this->classification->label(),
            'affects_profit_loss' => $this->classification->affectsProfitLoss(),
            'external_account_code' => $this->external_account_code,
            'description' => $this->description,
            'is_system' => (bool) $this->is_system,
            'is_active' => (bool) $this->is_active,
            'sort_order' => (int) $this->sort_order,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
