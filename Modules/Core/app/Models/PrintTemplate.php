<?php

declare(strict_types=1);

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Core\Traits\HasAudit;

class PrintTemplate extends BaseModel
{
    use BelongsToMerchant, HasAudit, SoftDeletes;

    protected $table = 'print_templates';

    protected $guarded = ['id', 'merchant_id'];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(PrintTemplateAssignment::class, 'print_template_id');
    }
}
