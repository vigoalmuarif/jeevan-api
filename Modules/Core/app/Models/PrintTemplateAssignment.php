<?php

declare(strict_types=1);

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Core\Traits\HasAudit;

class PrintTemplateAssignment extends BaseModel
{
    use BelongsToMerchant, HasAudit;

    protected $table = 'print_template_assignments';

    protected $guarded = ['id', 'merchant_id'];

    protected function casts(): array
    {
        return [
            'scope_id' => 'integer',
            'print_template_id' => 'integer',
            'overrides' => 'array',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(PrintTemplate::class, 'print_template_id');
    }
}
