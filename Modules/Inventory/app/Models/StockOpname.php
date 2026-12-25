<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Inventory\Enums\StockOpnameCountMode;
use Modules\Inventory\Enums\StockOpnameReconciliationMode;
use Modules\Inventory\Enums\StockOpnameStatus;
use Modules\Inventory\Enums\StockOpnameType;
use Modules\Operational\Models\Warehouse;
use Modules\User\Models\User;

class StockOpname extends BaseModel
{
    use BelongsToMerchant, SoftDeletes;

    protected $table = 'stock_opnames';

    protected $fillable = [
        'document_number',
        'session_group_code',
        'warehouse_id',
        'opname_date',
        'opname_type',
        'count_mode',
        'reconciliation_mode',
        'scope_filters',
        'assigned_to',
        'created_by',
        'updated_by',
        'notes',
    ];

    protected $attributes = [
        'status' => 'draft',
        'opname_type' => 'full',
        'count_mode' => 'guided',
        'reconciliation_mode' => 'delta_from_count_time',
    ];

    protected function casts(): array
    {
        return [
            'opname_date' => 'date',
            'opname_type' => StockOpnameType::class,
            'count_mode' => StockOpnameCountMode::class,
            'reconciliation_mode' => StockOpnameReconciliationMode::class,
            'status' => StockOpnameStatus::class,
            'scope_filters' => 'array',
            'started_at' => 'datetime',
            'submitted_at' => 'datetime',
            'posted_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockOpnameItem::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
