<?php

declare(strict_types=1);

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Core\Traits\HasAudit;

class Tax extends BaseModel
{
    use BelongsToMerchant, HasAudit, SoftDeletes;

    protected $table = 'taxes';

    protected $guarded = ['id', 'merchant_id'];

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:2',
            'is_default_sales' => 'boolean',
            'is_default_purchase' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function supportsSales(): bool
    {
        return in_array((string) $this->scope, ['sales', 'both'], true);
    }

    public function supportsPurchase(): bool
    {
        return in_array((string) $this->scope, ['purchase', 'both'], true);
    }
}
