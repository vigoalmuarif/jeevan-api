<?php

declare(strict_types=1);

namespace Modules\Core\Helpers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * In-process + cross-request memoization for Schema::hasTable() and Schema::hasColumn().
 * Eliminates repeated pg_class / pg_attribute / information_schema introspection queries on hot paths.
 */
final class SchemaCache
{
    private const CACHE_KEY_PREFIX = 'core:schema_map:v1:';

    private const CACHE_TTL_SECONDS = 300;

    /** @var array<string, bool> */
    private static array $tables = [];

    /** @var array<string, bool> */
    private static array $columns = [];

    /** @var array<string, array{tables: array<string, true>, columns: array<string, array<string, true>>}> */
    private static array $loadedMaps = [];

    public static function hasTable(string $table, ?string $connection = null): bool
    {
        if (app()->runningUnitTests()) {
            $builder = $connection ? Schema::connection($connection) : Schema::getFacadeRoot();

            return $builder->hasTable($table);
        }

        $conn = $connection ?? DB::getDefaultConnection();
        $key = "{$conn}:{$table}";

        if (array_key_exists($key, self::$tables)) {
            return self::$tables[$key];
        }

        if (self::canUseBulkMap($conn)) {
            $map = self::loadBulkMap($conn);
            if ($map !== null) {
                return self::$tables[$key] = isset($map['tables'][$table]);
            }
        }

        $builder = $connection ? Schema::connection($connection) : Schema::getFacadeRoot();

        return self::$tables[$key] = $builder->hasTable($table);
    }

    public static function hasColumn(string $table, string $column, ?string $connection = null): bool
    {
        if (app()->runningUnitTests()) {
            $builder = $connection ? Schema::connection($connection) : Schema::getFacadeRoot();

            return $builder->hasColumn($table, $column);
        }

        $conn = $connection ?? DB::getDefaultConnection();
        $key = "{$conn}:{$table}.{$column}";

        if (array_key_exists($key, self::$columns)) {
            return self::$columns[$key];
        }

        if (self::canUseBulkMap($conn)) {
            $map = self::loadBulkMap($conn);
            if ($map !== null) {
                return self::$columns[$key] = isset($map['columns'][$table][$column]);
            }
        }

        $builder = $connection ? Schema::connection($connection) : Schema::getFacadeRoot();

        return self::$columns[$key] = $builder->hasColumn($table, $column);
    }

    public static function reset(): void
    {
        self::$tables = [];
        self::$columns = [];
        self::$loadedMaps = [];
    }

    private static function canUseBulkMap(string $connection): bool
    {
        if (app()->runningUnitTests()) {
            return false;
        }

        try {
            return DB::connection($connection)->getDriverName() === 'pgsql';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Load all table & column names for the current PostgreSQL schema in 1 fast catalog query, cached across requests.
     *
     * @return array{tables: array<string, true>, columns: array<string, array<string, true>>}|null
     */
    private static function loadBulkMap(string $connection): ?array
    {
        if (isset(self::$loadedMaps[$connection])) {
            return self::$loadedMaps[$connection];
        }

        try {
            $dbName = (string) DB::connection($connection)->getDatabaseName();
            $cacheKey = self::CACHE_KEY_PREFIX.md5("{$connection}:{$dbName}");

            $map = Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($connection) {
                $rows = DB::connection($connection)->select(
                    "SELECT c.relname AS table_name, a.attname AS column_name
                     FROM pg_class c
                     JOIN pg_namespace n ON n.oid = c.relnamespace
                     JOIN pg_attribute a ON a.attrelid = c.oid
                     WHERE n.nspname = current_schema()
                       AND c.relkind IN ('r', 'p', 'v', 'm')
                       AND a.attnum > 0
                       AND NOT a.attisdropped"
                );

                $tables = [];
                $columns = [];
                foreach ($rows as $row) {
                    $t = (string) $row->table_name;
                    $col = (string) $row->column_name;
                    $tables[$t] = true;
                    $columns[$t][$col] = true;
                }

                return ['tables' => $tables, 'columns' => $columns];
            });

            if (is_array($map) && isset($map['tables'], $map['columns'])) {
                return self::$loadedMaps[$connection] = $map;
            }
        } catch (\Throwable) {
            // Fall back gracefully to direct Schema introspection
        }

        return null;
    }
}
