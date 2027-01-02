<?php

namespace Modules\Core\Abstracts;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Helpers\SchemaCache;

abstract class BaseModel extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    /**
     * Avoid per-request pg_attribute / information_schema queries when checking $guarded columns.
     */
    protected function isGuardableColumn($key)
    {
        if (! app()->runningUnitTests()) {
            return SchemaCache::hasColumn($this->getTable(), (string) $key, $this->getConnectionName());
        }

        return parent::isGuardableColumn($key);
    }

    public static function clearGuardableColumnsCache(): void
    {
        static::$guardableColumns = [];
    }
}
