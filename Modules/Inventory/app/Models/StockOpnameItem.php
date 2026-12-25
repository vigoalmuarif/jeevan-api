<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Inventory\Enums\StockOpnameItemCountStatus;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Models\Unit;
use Modules\User\Models\User;

class StockOpnameItem extends BaseModel
{
    use BelongsToMerchant;

    protected $table = 'stock_opname_items';

    protected $fillable = [
        'stock_opname_id',
        'product_variant_id',
        'unit_id',
        'conversion_rate',
        'is_batch_tracked',
        'system_quantity',
        'system_avg_cost',
        'counted_unit_quantity',
        'counted_base_quantity',
        'variance_base_quantity',
        'posted_delta_quantity',
        'variance_value',
        'has_batch_drift',
        'unbatched_system_quantity',
        'count_status',
        'counted_at',
        'counted_by',
        'recount_note',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'conversion_rate' => 'decimal:4',
            'is_batch_tracked' => 'boolean',
            'system_quantity' => 'decimal:4',
            'system_avg_cost' => 'decimal:4',
            'counted_unit_quantity' => 'decimal:4',
            'counted_base_quantity' => 'decimal:4',
            'variance_base_quantity' => 'decimal:4',
            'posted_delta_quantity' => 'decimal:4',
            'variance_value' => 'decimal:4',
            'has_batch_drift' => 'boolean',
            'unbatched_system_quantity' => 'decimal:4',
            'count_status' => StockOpnameItemCountStatus::class,
            'counted_at' => 'datetime',
        ];
    }

    public function opname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class, 'stock_opname_id');
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function counter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(StockOpnameItemBatch::class)->orderBy('expiry_date')->orderBy('id');
    }
}
