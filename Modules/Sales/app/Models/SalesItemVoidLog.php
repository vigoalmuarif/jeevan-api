<?php

declare(strict_types=1);

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Operational\Models\Branch;
use Modules\User\Models\User;

class SalesItemVoidLog extends BaseModel
{
    use BelongsToMerchant;

    protected $table = 'sales_item_void_logs';

    /** @var array<string, string> */
    public const REASON_LABELS = [
        'wrong_input' => 'Salah Input Kasir',
        'guest_cancelled' => 'Tamu Membatalkan',
        'out_of_stock' => 'Bahan / Menu Habis',
        'kitchen_issue' => 'Kendala Dapur / Kualitas',
        'other' => 'Lainnya',
    ];

    protected function casts(): array
    {
        return [
            'voided_qty' => 'decimal:4',
            'unit_price' => 'decimal:2',
            'voided_amount' => 'decimal:2',
        ];
    }

    public static function reasonLabel(?string $code): string
    {
        if (! $code) {
            return 'Lainnya';
        }

        return self::REASON_LABELS[$code] ?? $code;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(SalesTransaction::class, 'sales_transaction_id');
    }

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function authorizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }
}
