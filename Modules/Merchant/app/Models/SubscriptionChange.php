<?php

declare(strict_types=1);

namespace Modules\Merchant\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\User\Models\User;

class SubscriptionChange extends BaseModel
{
    use BelongsToMerchant;

    public const TYPE_PLAN_CHANGE = 'plan_change';

    public const TYPE_ADDON_PURCHASE = 'addon_purchase';

    public const TYPE_ADDON_DEACTIVATE = 'addon_deactivate';

    public const TYPE_PACKAGE_SUBSCRIBE = 'package_subscribe';

    public const TYPE_PACKAGE_UNSUBSCRIBE = 'package_unsubscribe';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'subscription_changes';

    protected $guarded = ['id', 'merchant_id'];

    protected $casts = [
        'quantity' => 'integer',
        'estimated_price' => 'decimal:2',
        'effective_at' => 'datetime',
        'applied_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function fromPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'from_plan_id');
    }

    public function toPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'to_plan_id');
    }

    public function addon(): BelongsTo
    {
        return $this->belongsTo(Addon::class);
    }

    public function industryPackage(): BelongsTo
    {
        return $this->belongsTo(IndustryPackage::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
