<?php

declare(strict_types=1);

namespace Modules\Core\Models;

use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Core\Traits\HasAudit;

class DocumentNumberSeries extends BaseModel
{
    use BelongsToMerchant, HasAudit;

    protected $table = 'document_number_series';

    protected $guarded = ['id', 'merchant_id'];

    protected function casts(): array
    {
        return [
            'padding_length' => 'integer',
            'next_number' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
