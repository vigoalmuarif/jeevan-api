<?php

declare(strict_types=1);

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Sales\Enums\VoucherRedemptionStatus;

class VoucherRedemption extends Model
{
    use BelongsToMerchant;

    protected $table = 'voucher_redemptions';

    protected $fillable = [
        'voucher_id',
        'voucher_code_id',
        'sales_transaction_id',
        'customer_id',
        'code_used',
        'discount_amount',
        'status',
        'redeemed_at',
        'restored_at',
    ];

    protected function casts(): array
    {
        return [
            'voucher_code_id' => 'integer',
            'customer_id' => 'integer',
            'discount_amount' => 'decimal:2',
            'status' => VoucherRedemptionStatus::class,
            'redeemed_at' => 'datetime',
            'restored_at' => 'datetime',
        ];
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'voucher_id');
    }

    public function voucherCode(): BelongsTo
    {
        return $this->belongsTo(VoucherCode::class, 'voucher_code_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(SalesTransaction::class, 'sales_transaction_id');
    }
}
