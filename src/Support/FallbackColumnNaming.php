<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Exception;
use Illuminate\Support\Str;
use Padmission\DataLens\Data\ColumnAliasData;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\VirtualColumnQueryModifier;

/**
 * Single source of truth for a fallback column's SQL alias.
 *
 * The query modifier selects under this name and the table column reads and
 * sorts by it, so the two must never drift.
 */
class FallbackColumnNaming
{
    public static function alias(ColumnData $columnData): string
    {
        if ($columnData->alias instanceof ColumnAliasData && ! in_array($columnData->alias->alias, [null, '', '0'], true)) {
            return self::sanitize(Str::snake($columnData->alias->alias));
        }

        return self::sanitize('fallback_' . Str::snake($columnData->field));
    }

    /**
     * The names the fallback columns are selected under, without any that would read the model's own data.
     *
     * @param  iterable<mixed>  $columns
     * @return array<int, string>
     */
    public static function ownNames(iterable $columns, string $dataModel): array
    {
        return collect($columns)
            ->map(function (mixed $column): ?ColumnData {
                try {
                    return ColumnData::from($column);
                } catch (Exception) {
                    return null;
                }
            })
            ->filter(fn (?ColumnData $column): bool => $column?->classification === ColumnClassification::FALLBACK
                && $column->fallback instanceof FallbackDefinition)
            ->map(self::alias(...))
            ->reject(fn (string $name): bool => self::readsModel($dataModel, $name))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * True when the model itself has something under this name, which the selected value would replace or run through.
     */
    public static function readsModel(string $dataModel, string $name): bool
    {
        $model = app($dataModel);

        return ModelService::isCustomField($name)
            || ModelService::isStoredColumn($model, $name)
            || $model->hasGetMutator($name)
            || $model->hasAttributeMutator($name)
            || $model->hasCast($name)
            || $model->relationResolver($dataModel, $name) !== null
            || method_exists($model, $name)
            || collect(ModelService::getVirtualColumnDefinitions($dataModel))->keys()
                ->contains(fn (int | string $key): bool => VirtualColumnQueryModifier::getAlias((string) $key) === $name);
    }

    public static function sanitize(string $alias): string
    {
        $sanitized = (string) preg_replace('/[^a-zA-Z0-9_]/', '_', $alias);

        if (preg_match('/^\d/', $sanitized)) {
            $sanitized = '_' . $sanitized;
        }

        return substr($sanitized, 0, 63);
    }
}
