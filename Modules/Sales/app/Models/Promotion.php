<?php

declare(strict_types=1);

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Core\Traits\HasAudit;
use Modules\Sales\Enums\PromotionStackingMode;
use Modules\Sales\Enums\PromotionTriggerMode;
use Modules\Sales\Enums\PromotionType;
use Modules\Sales\Enums\SalesDiscountType;

class Promotion extends BaseModel
{
    use BelongsToMerchant, HasAudit, SoftDeletes;

    protected $table = 'promotions';

    protected $guarded = ['id', 'merchant_id'];

    protected function casts(): array
    {
        return [
            'promo_type' => PromotionType::class,
            'trigger_mode' => PromotionTriggerMode::class,
            'discount_type' => SalesDiscountType::class,
            'stacking_mode' => PromotionStackingMode::class,
            'discount_value' => 'decimal:2',
            'max_discount_amount' => 'decimal:2',
            'min_order_amount' => 'decimal:2',
            'min_order_qty' => 'decimal:4',
            'rules' => 'array',
            'priority' => 'integer',
            'allow_manual_discount_stacking' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'active_days' => 'array',
            'max_uses_total' => 'integer',
            'used_count' => 'integer',
            'max_uses_per_customer' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function scopes(): HasMany
    {
        return $this->hasMany(PromotionScope::class, 'promotion_id')->orderBy('id');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(PromotionTarget::class, 'promotion_id')->orderBy('id');
    }
}
