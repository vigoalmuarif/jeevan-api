<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Core\Traits\HasAudit;
use Modules\Inventory\Enums\StockTransferStatus;
use Modules\Operational\Models\Warehouse;
use Modules\User\Models\User;

/**
 * Transfer stok antar gudang. Field alur kerja (status, shipped_*, received_*, cancelled_*,
 * receive_notes) sengaja TIDAK fillable; hanya diubah StockTransferService.
 */
class StockTransfer extends BaseModel
{
    use BelongsToMerchant, HasAudit, SoftDeletes;

    public ?string $fromWarehouseRole = null;

    public ?string $fromWarehouseRoleLabel = null;

    public ?string $toWarehouseRole = null;

    public ?string $toWarehouseRoleLabel = null;

    public ?bool $canViewCost = null;

    public bool $hasVariance = false;

    public ?bool $canEdit = null;

    public ?bool $canDelete = null;

    public ?bool $canShip = null;

    public ?bool $canReceive = null;

    public ?bool $canCancel = null;

    protected $fillable = ['document_number', 'stock_request_id', 'from_warehouse_id', 'to_warehouse_id', 'transfer_date', 'notes'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'transfer_date' => 'date',
            'status' => StockTransferStatus::class,
            'shipped_at' => 'datetime',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function stockRequest(): BelongsTo
    {
        return $this->belongsTo(StockRequest::class, 'stock_request_id');
    }

    public function fromWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function shipper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shipped_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
