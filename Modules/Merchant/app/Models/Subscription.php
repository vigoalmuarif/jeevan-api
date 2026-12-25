<?php

namespace Modules\Merchant\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Merchant\Services\ModuleEntitlementService;

class Subscription extends BaseModel
{
    public const GRACE_PERIOD_DAYS = 7;

    protected $casts = [
        'base_price_snapshot' => 'decimal:2',
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saved(function (self $subscription) {
            if ($subscription->merchant_id) {
                app(ModuleEntitlementService::class)->clearCache($subscription->merchant_id);
            }
        });

        static::deleted(function (self $subscription) {
            if ($subscription->merchant_id) {
                app(ModuleEntitlementService::class)->clearCache($subscription->merchant_id);
            }
        });
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isTrial(): bool
    {
        if ($this->status !== 'trial') {
            return false;
        }

        return $this->current_period_end === null || $this->current_period_end->isFuture();
    }

    public function isExpired(): bool
    {
        return $this->current_period_end?->isPast() ?? false;
    }

    public function gracePeriodEndsAt(): ?Carbon
    {
        if (! $this->current_period_end) {
            return null;
        }

        return $this->current_period_end->copy()->addDays(self::GRACE_PERIOD_DAYS);
    }

    public function isInGracePeriod(): bool
    {
        if ($this->status === 'cancelled') {
            return false;
        }

        $graceEnd = $this->gracePeriodEndsAt();
        if (! $graceEnd) {
            return $this->status === 'past_due';
        }

        $isPastPeriod = $this->current_period_end->isPast();

        return ($this->status === 'past_due' || $isPastPeriod) && now()->lte($graceEnd);
    }

    public function isReadOnly(): bool
    {
        if ($this->status === 'cancelled') {
            return true;
        }

        $graceEnd = $this->gracePeriodEndsAt();
        if (! $graceEnd) {
            return false;
        }

        return now()->gt($graceEnd);
    }

    public function accessMode(): string
    {
        if ($this->isReadOnly()) {
            return 'read_only';
        }

        if ($this->isInGracePeriod()) {
            return 'grace_period';
        }

        return 'full';
    }

    public function daysRemaining(): ?int
    {
        if ($this->isInGracePeriod() && $this->gracePeriodEndsAt()) {
            return max(0, (int) now()->diffInDays($this->gracePeriodEndsAt(), false));
        }

        if (! $this->current_period_end) {
            return null;
        }

        return max(0, (int) now()->diffInDays($this->current_period_end, false));
    }
}
