<?php

declare(strict_types=1);

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Enums\CashCategoryClassification;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Core\Traits\HasAudit;

class CashCategory extends BaseModel
{
    use BelongsToMerchant, HasAudit, SoftDeletes;

    protected $table = 'cash_categories';

    protected $guarded = ['id', 'merchant_id'];

    protected function casts(): array
    {
        return [
            'classification' => CashCategoryClassification::class,
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function cashTransactions(): HasMany
    {
        return $this->hasMany(CashTransaction::class, 'cash_category_id');
    }
}
