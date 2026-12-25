<?php

declare(strict_types=1);

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Sales\Enums\VoucherCodeType;

class Voucher extends Model
{
    use BelongsToMerchant, SoftDeletes;

    protected $table = 'vouchers';

    protected $fillable = [
        'promotion_id',
        'name',
        'description',
        'code_type',
        'public_code',
        'code_prefix',
        'total_quota',
        'used_count',
        'per_customer_limit',
        'allow_promo_stacking',
        'starts_at',
        'ends_at',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'code_type' => VoucherCodeType::class,
            'total_quota' => 'integer',
            'used_count' => 'integer',
            'per_customer_limit' => 'integer',
            'allow_promo_stacking' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class, 'promotion_id');
    }

    public function codes(): HasMany
    {
        return $this->hasMany(VoucherCode::class, 'voucher_id');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(VoucherRedemption::class, 'voucher_id');
    }
}
