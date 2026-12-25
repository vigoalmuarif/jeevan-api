<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Operational\Models\Warehouse;

class StockExpiryWriteoff extends BaseModel
{
    use BelongsToMerchant, SoftDeletes;

    protected $table = 'stock_expiry_writeoffs';

    protected $fillable = [
        'warehouse_id',
        'reference_no',
        'note',
        'created_by',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockExpiryWriteoffItem::class, 'stock_expiry_writeoff_id');
    }
}
