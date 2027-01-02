<?php

declare(strict_types=1);

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Product\Enums\ProductImportMode;
use Modules\Product\Enums\ProductImportStatus;
use Modules\User\Models\User;

class ProductImportJob extends BaseModel
{
    use BelongsToMerchant;

    protected $table = 'product_import_jobs';

    protected $guarded = ['id', 'merchant_id'];

    protected function casts(): array
    {
        return [
            'mode' => ProductImportMode::class,
            'status' => ProductImportStatus::class,
            'options' => 'array',
            'summary' => 'array',
            'total_rows' => 'integer',
            'processed_rows' => 'integer',
            'failed_rows_count' => 'integer',
            'validated_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function errors(): HasMany
    {
        return $this->hasMany(ProductImportError::class, 'product_import_job_id')
            ->orderBy('id');
    }
}
