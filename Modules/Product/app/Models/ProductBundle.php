<?php

declare(strict_types=1);

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Product\Enums\BundlePricingMode;
use Modules\Product\Enums\BundleType;

class ProductBundle extends BaseModel
{
    use BelongsToMerchant, SoftDeletes;

    protected $table = 'product_bundles';

    protected function casts(): array
    {
        return [
            'bundle_type' => BundleType::class,
            'pricing_mode' => BundlePricingMode::class,
            'discount_value' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function groups(): HasMany
    {
        return $this->hasMany(ProductBundleGroup::class, 'product_bundle_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductBundleItem::class, 'product_bundle_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function fixedItems(): HasMany
    {
        return $this->hasMany(ProductBundleItem::class, 'product_bundle_id')
            ->whereNull('product_bundle_group_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }
}
