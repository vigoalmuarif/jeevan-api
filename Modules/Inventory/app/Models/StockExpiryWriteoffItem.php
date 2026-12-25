<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;

class StockExpiryWriteoffItem extends BaseModel
{
    protected $table = 'stock_expiry_writeoff_items';

    protected $fillable = [
        'stock_expiry_writeoff_id',
        'stock_batch_id',
        'quantity',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
        ];
    }

    public function writeoff(): BelongsTo
    {
        return $this->belongsTo(StockExpiryWriteoff::class, 'stock_expiry_writeoff_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }
}
