<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Exception;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Services\CacheManager;

class SchemaColumnInspector
{
    public static function tableHasColumn(Model $model, string $column): bool
    {
        try {
            $connection = DB::connection(DataLens::resolveConnectionFor($model));
        } catch (Exception) {
            return false;
        }

        return self::connectionTableHasColumn($connection, $model->getTable(), $column);
    }

    /**
     * The column a report is sorted by until someone picks another one.
     */
    public static function defaultSortColumn(Model $model): ?string
    {
        $columns = DB::connection(DataLens::resolveConnectionFor($model))
            ->getSchemaBuilder()
            ->getColumnListing($model->getTable());

        $primaryKey = $model->getKeyName();

        return $primaryKey && in_array($primaryKey, $columns, true) ? $primaryKey : ($columns[0] ?? null);
    }

    public static function connectionTableHasColumn(Connection $connection, string $table, string $column): bool
    {
        try {
            $key = "{$connection->getName()}:{$table}:{$column}";

            if (CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, $key) === true) {
                return true;
            }

            $hasColumn = $connection->getSchemaBuilder()->hasColumn($table, $column);

            // Only a found column is cached: a migration can add a missing one at any time.
            if ($hasColumn) {
                CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, $key, true);
            }

            return $hasColumn;
        } catch (Exception) {
            return false;
        }
    }
}
