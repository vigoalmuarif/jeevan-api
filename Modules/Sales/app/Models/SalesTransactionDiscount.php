<?php

declare(strict_types=1);

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Models\ReasonCode;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Enums\TransactionDiscountSource;
use Modules\User\Models\User;

class SalesTransactionDiscount extends BaseModel
{
    use BelongsToMerchant;

    protected $table = 'sales_transaction_discounts';

    protected $guarded = ['id', 'merchant_id'];

    protected function casts(): array
    {
        return [
            'source_type' => TransactionDiscountSource::class,
            'discount_type' => SalesDiscountType::class,
            'discount_value' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'metadata' => 'array',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(SalesTransaction::class, 'sales_transaction_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(SalesTransactionItem::class, 'sales_transaction_item_id');
    }

    public function reasonCode(): BelongsTo
    {
        return $this->belongsTo(ReasonCode::class, 'reason_code_id');
    }

    public function authorizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }
}
