<?php

declare(strict_types=1);

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Core\Traits\HasAudit;

class PaymentMethod extends BaseModel
{
    use BelongsToMerchant, HasAudit, SoftDeletes;

    protected $table = 'payment_methods';

    protected $guarded = ['id', 'merchant_id'];

    protected function casts(): array
    {
        return [
            'mdr_rate' => 'decimal:2',
            'fixed_fee' => 'decimal:2',
            'requires_reference' => 'boolean',
            'is_default_sales' => 'boolean',
            'is_default_purchase' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function cashBankAccount(): BelongsTo
    {
        return $this->belongsTo(CashBankAccount::class);
    }

    public function isCash(): bool
    {
        return (string) $this->category === 'cash';
    }

    public function supportsSales(): bool
    {
        return in_array((string) $this->scope, ['sales', 'both'], true);
    }

    public function supportsPurchase(): bool
    {
        return in_array((string) $this->scope, ['purchase', 'both'], true);
    }

    public function toSalesPaymentMethod(): string
    {
        return match ((string) $this->category) {
            'cash', 'qris', 'bank_transfer', 'debit_card', 'credit_card', 'ewallet' => (string) $this->category,
            default => 'bank_transfer',
        };
    }

    public function toPurchasePaymentMethod(): string
    {
        return match ((string) $this->category) {
            'cash' => 'cash',
            'bank_transfer' => 'transfer',
            'giro' => 'giro',
            default => 'other',
        };
    }
}
