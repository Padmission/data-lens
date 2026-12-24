<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Data\FallbackSourceData;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Throwable;

/**
 * Compiles an ordered source list into a COALESCE expression.
 *
 * Sources are emitted in the order the user arranged them; the first one that
 * is not NULL wins. When treatBlankAsMissing is set, text sources are wrapped
 * in NULLIF(TRIM(x), '') so that an empty string counts as missing — which is
 * what "blank" means to a report reader, and what plain COALESCE does not do.
 * In a text column each source also shows its label, see FallbackSourceDisplay.
 */
class FallbackExpressionCompiler
{
    public const string DRIVER_MYSQL = 'mysql';

    private const string DRIVER_MARIADB = 'mariadb';

    public const string DRIVER_PGSQL = 'pgsql';

    private const string DRIVER_SQLITE = 'sqlite';

    public static function compile(
        FallbackDefinition $definition,
        Model $baseModel,
        ColumnType $outputType,
        ?string $driver = null,
    ): CompiledExpression {
        $driver = self::normalizeDriver($driver);

        $branches = [];
        $bindings = [];

        foreach ($definition->sources as $source) {
            $branch = self::compileSource($source, $baseModel);

            if (! $branch instanceof CompiledExpression) {
                continue;
            }

            if (! $source->isLiteral() && self::isTextual($outputType)) {
                $branch = self::withLabels($branch, $source, $baseModel, $driver);
            }

            $sql = self::applyBlankHandling($branch->sql, $source, $definition, $outputType, $driver);

            $branches[] = $sql;
            $bindings = [...$bindings, ...$branch->bindings];
        }

        if ($branches === []) {
            return CompiledExpression::null();
        }

        // SQLite rejects a one-argument COALESCE outright, and it is pointless
        // on the drivers that tolerate it. One branch is not only what a
        // single-source column compiles to — a longer chain lands here too once
        // its other sources drop out (custom fields with the integration off, a
        // deleted field, a refused relationship).
        if (count($branches) === 1) {
            return new CompiledExpression($branches[0], $bindings);
        }

        return new CompiledExpression('COALESCE(' . implode(', ', $branches) . ')', $bindings);
    }

    /**
     * True when a fallback over this field shows the same thing a normal column on the model does.
     */
    public static function canDisplaySource(string $modelClass, string $field): bool
    {
        return FallbackSourceDisplay::displayableFields($modelClass, [$field]) !== [];
    }

    /**
     * Sources the compiler cannot resolve against this model.
     *
     * A source that will not compile is skipped at query time, which changes
     * what the column means without saying so. Callers use this to tell the
     * report author while they are still editing.
     *
     * @return array<int, FallbackSourceData>
     */
    public static function unresolvableSources(FallbackDefinition $definition, Model $baseModel): array
    {
        $unresolvable = [];

        foreach ($definition->sources as $source) {
            if (! self::compileSource($source, $baseModel) instanceof CompiledExpression) {
                $unresolvable[] = $source;
            }
        }

        return $unresolvable;
    }

    private static function compileSource(FallbackSourceData $source, Model $baseModel): ?CompiledExpression
    {
        if ($source->isLiteral()) {
            if (trim((string) $source->literal) === '') {
                return null;
            }

            return new CompiledExpression('?', [$source->literal]);
        }

        if ($source->field === null || $source->field === '') {
            return null;
        }

        if ($source->isCustomField()) {
            return self::compileCustomField($source, $baseModel);
        }

        if (ModelService::isVirtualColumn($source->field)) {
            return self::compileVirtualColumn($source, $baseModel);
        }

        if ($source->relationship !== null && $source->relationship !== '') {
            return RelationColumnExpressionCompiler::compile($baseModel, $source->relationship, $source->field);
        }

        if (! ModelService::isFieldAllowed($baseModel, $source->field)) {
            return null;
        }

        return new CompiledExpression(
            SafeIdentifierEscaper::buildColumnReference($source->field, $baseModel->getTable()),
        );
    }

    private static function compileCustomField(FallbackSourceData $source, Model $baseModel): ?CompiledExpression
    {
        if ($source->relationship === null || $source->relationship === '') {
            return CustomFieldExpressionCompiler::compile($baseModel, (string) $source->field);
        }

        if (! ModelService::isRelationshipAllowed($baseModel, $source->relationship)) {
            return null;
        }

        if (! ModelService::isToOnePath($baseModel, $source->relationship)) {
            return CustomFieldExpressionCompiler::compile($baseModel, (string) $source->field, $source->relationship);
        }

        // Reads the value of the row the path resolves, so a one-of-many or ordered relation
        // picks the same record for a custom field as for an ordinary one.
        $ownerKey = RelationColumnExpressionCompiler::compileKey($baseModel, $source->relationship);

        return $ownerKey instanceof CompiledExpression
            ? CustomFieldExpressionCompiler::compile($baseModel, (string) $source->field, $source->relationship, $ownerKey)
            : null;
    }

    /**
     * A virtual column's SQL is written against the report's own table, and nothing makes a
     * host's expression safe to point at a related table's alias, so only the report's own
     * virtual columns compile.
     */
    private static function compileVirtualColumn(FallbackSourceData $source, Model $baseModel): ?CompiledExpression
    {
        if ($source->relationship !== null && $source->relationship !== '') {
            return null;
        }

        $sql = self::virtualColumnSql($baseModel, (string) $source->field);

        return $sql === null ? null : new CompiledExpression("({$sql})");
    }

    /**
     * @internal
     */
    public static function virtualColumnSql(Model $model, string $field): ?string
    {
        try {
            $definition = ModelService::getVirtualColumnDefinitions($model::class)[ModelService::getVirtualColumnKey($field)] ?? null;
            $sql = trim((string) $definition?->toSql($model->getTable()));
        } catch (Throwable $e) {
            Log::warning('DataLens: could not compile virtual column fallback source', [
                'field' => $field,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return $sql === '' ? null : $sql;
    }

    private static function withLabels(CompiledExpression $branch, FallbackSourceData $source, Model $baseModel, string $driver): CompiledExpression
    {
        $ownerClass = blank($source->relationship)
            ? $baseModel::class
            : ModelService::getClassFromRelationship($baseModel, $source->relationship);

        if ($ownerClass === null) {
            return $branch;
        }

        return FallbackSourceDisplay::withLabels(
            $branch,
            blank($source->relationship) ? $baseModel : app($ownerClass),
            (string) $source->field,
            $driver,
        );
    }

    /**
     * Only text branches get the blank wrapper. Postgres raises an error for
     * TRIM() over a non-text column, so this must be type-gated rather than
     * applied unconditionally.
     */
    private static function applyBlankHandling(
        string $sql,
        FallbackSourceData $source,
        FallbackDefinition $definition,
        ColumnType $outputType,
        string $driver,
    ): string {
        if (! self::isTextual($outputType) || $source->isLiteral()) {
            return $sql;
        }

        // Postgres also refuses a COALESCE over branches of different types.
        if ($driver === self::DRIVER_PGSQL) {
            $sql = "({$sql})::text";
        }

        return $definition->treatBlankAsMissing ? "NULLIF(TRIM({$sql}), '')" : $sql;
    }

    private static function isTextual(ColumnType $type): bool
    {
        return match ($type) {
            ColumnType::TEXT, ColumnType::BADGE => true,
            ColumnType::NUMBER, ColumnType::DATE, ColumnType::DATE_TIME,
            ColumnType::MONEY, ColumnType::BOOLEAN => false,
        };
    }

    private static function normalizeDriver(?string $driver): string
    {
        return match (strtolower((string) $driver)) {
            self::DRIVER_PGSQL, 'postgres', 'postgresql' => self::DRIVER_PGSQL,
            self::DRIVER_SQLITE => self::DRIVER_SQLITE,
            self::DRIVER_MARIADB => self::DRIVER_MYSQL,
            default => self::DRIVER_MYSQL,
        };
    }
}
