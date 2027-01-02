<?php

declare(strict_types=1);

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;

class ProductImportError extends BaseModel
{
    use BelongsToMerchant;

    public const UPDATED_AT = null;

    protected $table = 'product_import_errors';

    protected $guarded = ['id', 'merchant_id'];

    protected function casts(): array
    {
        return [
            'row_number' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function importJob(): BelongsTo
    {
        return $this->belongsTo(ProductImportJob::class, 'product_import_job_id');
    }
}
