<?php

declare(strict_types=1);

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Sales\Enums\VoucherCodeStatus;

class VoucherCode extends Model
{
    use BelongsToMerchant;

    protected $table = 'voucher_codes';

    protected $fillable = [
        'voucher_id',
        'code',
        'status',
        'redeemed_by_customer_id',
        'redeemed_transaction_id',
        'redeemed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => VoucherCodeStatus::class,
            'redeemed_by_customer_id' => 'integer',
            'redeemed_transaction_id' => 'integer',
            'redeemed_at' => 'datetime',
        ];
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'voucher_id');
    }
}
