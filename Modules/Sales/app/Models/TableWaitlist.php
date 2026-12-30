<?php

declare(strict_types=1);

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Operational\Models\Branch;
use Modules\Partner\Models\Customer;
use Modules\Sales\Enums\TableWaitlistStatus;
use Modules\User\Models\User;

class TableWaitlist extends BaseModel
{
    use BelongsToMerchant, SoftDeletes;

    protected $table = 'table_waitlists';

    protected function casts(): array
    {
        return [
            'guest_count' => 'integer',
            'estimated_wait_minutes' => 'integer',
            'status' => TableWaitlistStatus::class,
            'notified_at' => 'datetime',
            'seated_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
