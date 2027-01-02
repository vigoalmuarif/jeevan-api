<?php

declare(strict_types=1);

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Operational\Models\Branch;
use Modules\Sales\Enums\PosCustomerDisplayStatus;
use Modules\Sales\Enums\PosDeviceStatus;
use Modules\User\Models\User;

class PosDevice extends BaseModel
{
    use BelongsToMerchant, SoftDeletes;

    protected $table = 'pos_devices';

    protected $guarded = [
        'id',
        'merchant_id',
        'token_hash',
        'pairing_code_hash',
    ];

    protected $hidden = [
        'token_hash',
        'pairing_code_hash',
        'active_session_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => PosDeviceStatus::class,
            'device_fingerprint_meta' => 'array',
            'pairing_code_expires_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'active_session_touched_at' => 'datetime',
            'activated_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function activeUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'active_user_id');
    }

    public function activatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }

    public function revokedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PosDeviceEvent::class, 'pos_device_id')->orderByDesc('created_at')->orderByDesc('id');
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(CashierShift::class, 'pos_device_id');
    }

    public function activeCustomerDisplay(): HasOne
    {
        return $this->hasOne(PosCustomerDisplay::class, 'pos_device_id')
            ->where('pos_customer_displays.status', PosCustomerDisplayStatus::Active->value)
            ->orderByDesc('pos_customer_displays.id');
    }

    public function hasValidPairingCode(): bool
    {
        return filled($this->pairing_code_hash)
            && $this->pairing_code_expires_at !== null
            && $this->pairing_code_expires_at->isFuture();
    }
}
