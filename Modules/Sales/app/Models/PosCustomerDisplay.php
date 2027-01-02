<?php

declare(strict_types=1);

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Merchant\Models\Merchant;
use Modules\Operational\Models\Branch;
use Modules\Sales\Enums\PosCustomerDisplayStatus;

class PosCustomerDisplay extends BaseModel
{
    use BelongsToMerchant, SoftDeletes;

    protected $table = 'pos_customer_displays';

    protected $guarded = [
        'id',
        'merchant_id',
        'token_hash',
        'pairing_code_hash',
    ];

    protected $hidden = [
        'token_hash',
        'pairing_code_hash',
    ];

    protected function casts(): array
    {
        return [
            'status' => PosCustomerDisplayStatus::class,
            'device_meta' => 'array',
            'pairing_code_expires_at' => 'datetime',
            'paired_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function posDevice(): BelongsTo
    {
        return $this->belongsTo(PosDevice::class, 'pos_device_id');
    }

    public function hasValidPairingCode(): bool
    {
        return filled($this->pairing_code_hash)
            && $this->pairing_code_expires_at !== null
            && $this->pairing_code_expires_at->isFuture();
    }
}
