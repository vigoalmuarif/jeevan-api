<?php

namespace Modules\Operational\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Merchant\Models\Merchant;

class Warehouse extends BaseModel
{
    use BelongsToMerchant, SoftDeletes;

    protected $casts = [
        'metadata' => 'array',
        'is_active' => 'boolean',
        'is_system_outlet' => 'boolean',
    ];

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_warehouses')
            ->withPivot(['merchant_id', 'is_primary', 'is_active'])
            ->withTimestamps();
    }

    public function regions(): BelongsToMany
    {
        return $this->belongsToMany(Region::class, 'warehouse_regions')
            ->wherePivot('merchant_id', MerchantContext::id())
            ->withPivot('merchant_id')
            ->withTimestamps();
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(
            Merchant::class
        );
    }

    public function isActive(): bool
    {
        return $this->is_active === true;
    }

    public function isSystemOutlet(): bool
    {
        return (bool) ($this->is_system_outlet ?? false);
    }

    public function scopePhysical(Builder $query): Builder
    {
        if (Schema::hasColumn($this->getTable(), 'is_system_outlet')) {
            $query->where($this->getTable().'.is_system_outlet', false);
        }

        return $query;
    }

    public function scopeSystemOutlets(Builder $query): Builder
    {
        if (Schema::hasColumn($this->getTable(), 'is_system_outlet')) {
            $query->where($this->getTable().'.is_system_outlet', true);
        }

        return $query;
    }
}
