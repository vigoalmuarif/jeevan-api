<?php

declare(strict_types=1);

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;

class ProductBundleItem extends BaseModel
{
    use BelongsToMerchant;

    protected $table = 'product_bundle_items';

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'upcharge_amount' => 'decimal:2',
            'is_default' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(ProductBundle::class, 'product_bundle_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ProductBundleGroup::class, 'product_bundle_group_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function variantUnit(): BelongsTo
    {
        return $this->belongsTo(ProductVariantUnit::class, 'product_variant_unit_id');
    }
}
