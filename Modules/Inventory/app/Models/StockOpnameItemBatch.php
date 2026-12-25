<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;

class StockOpnameItemBatch extends BaseModel
{
    use BelongsToMerchant;

    protected $table = 'stock_opname_item_batches';

    protected $fillable = [
        'stock_opname_item_id',
        'stock_batch_id',
        'batch_number',
        'expiry_date',
        'system_quantity',
        'counted_quantity',
        'variance_quantity',
        'is_new_batch',
        'expired_action',
        'writeoff_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'system_quantity' => 'decimal:4',
            'counted_quantity' => 'decimal:4',
            'variance_quantity' => 'decimal:4',
            'is_new_batch' => 'boolean',
        ];
    }

    public function opnameItem(): BelongsTo
    {
        return $this->belongsTo(StockOpnameItem::class, 'stock_opname_item_id');
    }

    public function stockBatch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }

    public function writeoff(): BelongsTo
    {
        return $this->belongsTo(StockExpiryWriteoff::class, 'writeoff_id');
    }
}
