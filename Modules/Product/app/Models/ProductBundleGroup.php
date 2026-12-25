<?php

declare(strict_types=1);

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;

class ProductBundleGroup extends BaseModel
{
    use BelongsToMerchant;

    protected $table = 'product_bundle_groups';

    protected function casts(): array
    {
        return [
            'min_select' => 'integer',
            'max_select' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(ProductBundle::class, 'product_bundle_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductBundleItem::class, 'product_bundle_group_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }
}
