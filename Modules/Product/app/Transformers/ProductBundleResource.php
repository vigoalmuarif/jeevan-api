<?php

declare(strict_types=1);

namespace Modules\Product\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Product\Enums\BundlePricingMode;
use Modules\Product\Enums\BundleType;
use Modules\Product\Models\ProductBundleItem;

class ProductBundleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $product = $this->relationLoaded('product') ? $this->product : null;
        $defaultVariant = $product?->relationLoaded('variants')
            ? ($product->variants->firstWhere('is_default', true) ?? $product->variants->first())
            : null;
        $defaultUnit = $defaultVariant?->relationLoaded('units')
            ? ($defaultVariant->units->firstWhere('is_base', true) ?? $defaultVariant->units->first())
            : null;

        $bundleType = $this->bundle_type instanceof BundleType
            ? $this->bundle_type
            : (BundleType::tryFrom((string) $this->bundle_type) ?? BundleType::Fixed);

        $pricingMode = $this->pricing_mode instanceof BundlePricingMode
            ? $this->pricing_mode
            : (BundlePricingMode::tryFrom((string) $this->pricing_mode) ?? BundlePricingMode::FixedPrice);

        $formatItem = static function (ProductBundleItem $item): array {
            $vu = $item->relationLoaded('variantUnit') ? $item->variantUnit : null;
            $variant = $item->relationLoaded('variant') ? $item->variant : ($vu?->relationLoaded('variant') ? $vu->variant : null);
            $prod = $variant?->relationLoaded('product') ? $variant->product : null;
            $unit = $vu?->relationLoaded('unit') ? $vu->unit : null;

            return [
                'id' => (int) $item->id,
                'product_bundle_group_id' => $item->product_bundle_group_id ? (int) $item->product_bundle_group_id : null,
                'product_id' => $prod ? (int) $prod->id : ($variant ? (int) $variant->product_id : null),
                'product_variant_id' => (int) $item->product_variant_id,
                'product_variant_unit_id' => (int) $item->product_variant_unit_id,
                'product_name' => (string) ($prod?->name ?? ''),
                'variant_name' => $variant?->name,
                'sku' => $variant?->sku,
                'unit_name' => (string) ($unit?->name ?? 'Pcs'),
                'unit_code' => $unit?->code,
                'conversion_value' => $vu ? round((float) $vu->conversion_value, 4) : 1.0,
                'default_price' => $vu ? round((float) $vu->default_price, 2) : 0.0,
                'track_stock' => $prod ? (bool) $prod->track_stock : true,
                'quantity' => round((float) $item->quantity, 4),
                'upcharge_amount' => round((float) $item->upcharge_amount, 2),
                'is_default' => (bool) $item->is_default,
                'sort_order' => (int) $item->sort_order,
            ];
        };

        $fixedItems = $this->relationLoaded('fixedItems')
            ? $this->fixedItems->map($formatItem)->values()->all()
            : ($this->relationLoaded('items')
                ? $this->items->filter(fn (ProductBundleItem $i) => $i->product_bundle_group_id === null)->map($formatItem)->values()->all()
                : []);

        $groups = $this->relationLoaded('groups')
            ? $this->groups->map(fn ($group) => [
                'id' => (int) $group->id,
                'name' => (string) $group->name,
                'min_select' => (int) $group->min_select,
                'max_select' => (int) $group->max_select,
                'sort_order' => (int) $group->sort_order,
                'options' => $group->relationLoaded('items')
                    ? $group->items->map($formatItem)->values()->all()
                    : [],
            ])->values()->all()
            : [];

        $estimatedNormalPrice = 0.0;
        if ($bundleType === BundleType::Fixed) {
            foreach ($fixedItems as $fi) {
                $estimatedNormalPrice += $fi['default_price'] * $fi['quantity'];
            }
        } else {
            foreach ($groups as $g) {
                $opts = $g['options'] ?? [];
                $defaults = array_values(array_filter($opts, fn (array $o) => ! empty($o['is_default'])));
                $picked = ! empty($defaults) ? $defaults : array_slice($opts, 0, max(1, (int) $g['min_select']));
                foreach (array_slice($picked, 0, max(1, (int) $g['min_select'])) as $opt) {
                    $estimatedNormalPrice += ($opt['default_price'] * $opt['quantity']) + $opt['upcharge_amount'];
                }
            }
        }
        $estimatedNormalPrice = round($estimatedNormalPrice, 2);

        $price = $defaultUnit ? round((float) $defaultUnit->default_price, 2) : 0.0;
        $estimatedBundlePrice = $pricingMode === BundlePricingMode::FixedPrice
            ? $price
            : round(max(0.0, $estimatedNormalPrice - $this->computeBundleDiscount($estimatedNormalPrice)), 2);

        return [
            'id' => (int) $this->id,
            'product_id' => (int) $this->product_id,
            'product_variant_id' => $defaultVariant ? (int) $defaultVariant->id : null,
            'product_variant_unit_id' => $defaultUnit ? (int) $defaultUnit->id : null,
            'name' => (string) ($product?->name ?? ''),
            'sku' => $defaultVariant?->sku,
            'barcode' => $defaultUnit?->barcode,
            'description' => $product?->description,
            'base_unit_id' => $defaultUnit ? (int) $defaultUnit->unit_id : null,
            'unit_name' => $defaultUnit?->relationLoaded('unit') ? ($defaultUnit->unit?->name ?? 'Paket') : 'Paket',
            'bundle_type' => $bundleType->value,
            'bundle_type_label' => $bundleType->label(),
            'pricing_mode' => $pricingMode->value,
            'pricing_mode_label' => $pricingMode->label(),
            'price' => $price,
            'discount_type' => $this->discount_type,
            'discount_value' => round((float) $this->discount_value, 2),
            'estimated_normal_price' => $estimatedNormalPrice,
            'estimated_bundle_price' => $estimatedBundlePrice,
            'is_active' => (bool) $this->is_active,
            'is_taxable' => (bool) ($product?->is_taxable ?? false),
            'tax_id' => $product && isset($product->tax_id) && $product->tax_id !== null ? (int) $product->tax_id : null,
            'tax_rate' => $product?->tax_rate !== null ? round((float) $product->tax_rate, 2) : null,
            'categories' => $product?->relationLoaded('categories')
                ? $product->categories->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name])->values()->all()
                : [],
            'category_ids' => $product?->relationLoaded('categories')
                ? $product->categories->pluck('id')->map(fn ($id) => (int) $id)->values()->all()
                : [],
            'branch_ids' => array_values(array_map('intval', is_array($this->resolved_branch_ids ?? null) ? $this->resolved_branch_ids : [])),
            'fixed_items' => $fixedItems,
            'groups' => $groups,
            'items_count' => $bundleType === BundleType::Fixed ? count($fixedItems) : array_sum(array_map(fn (array $g) => count($g['options']), $groups)),
            'groups_count' => count($groups),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    private function computeBundleDiscount(float $baseAmount): float
    {
        $val = (float) $this->discount_value;
        if ($baseAmount <= 0 || $val <= 0) {
            return 0.0;
        }

        return match ((string) ($this->discount_type ?? '')) {
            'percentage' => round(min($baseAmount, $baseAmount * (min($val, 100.0) / 100)), 2),
            'fixed' => round(min($baseAmount, $val), 2),
            default => 0.0,
        };
    }
}
