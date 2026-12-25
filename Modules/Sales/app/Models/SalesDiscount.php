<?php

declare(strict_types=1);

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Core\Traits\HasAudit;
use Modules\Sales\Enums\DiscountScope;
use Modules\Sales\Enums\SalesDiscountType;

class SalesDiscount extends BaseModel
{
    use BelongsToMerchant, HasAudit, SoftDeletes;

    protected $table = 'sales_discounts';

    protected $guarded = ['id', 'merchant_id'];

    protected function casts(): array
    {
        return [
            'scope' => DiscountScope::class,
            'discount_type' => SalesDiscountType::class,
            'discount_value' => 'decimal:2',
            'max_discount_amount' => 'decimal:2',
            'min_order_amount' => 'decimal:2',
            'requires_pin' => 'boolean',
            'requires_reason' => 'boolean',
            'branch_ids' => 'array',
            'order_types' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function appliesToBranch(?int $branchId): bool
    {
        $allowed = $this->branch_ids;
        if (! is_array($allowed) || empty($allowed)) {
            return true;
        }

        if ($branchId === null) {
            return false;
        }

        return in_array($branchId, array_map('intval', $allowed), true);
    }

    public function appliesToOrderType(?string $orderType): bool
    {
        $allowed = $this->order_types;
        if (! is_array($allowed) || empty($allowed)) {
            return true;
        }

        if ($orderType === null || $orderType === '') {
            return false;
        }

        return in_array($orderType, array_map('strval', $allowed), true);
    }
}
