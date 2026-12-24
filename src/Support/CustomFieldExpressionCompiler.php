<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Exceptions\UnsupportedRelationException;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Throwable;

/**
 * Compiles a custom field reference into a correlated subquery.
 *
 * The subquery is always built from the CustomFieldValue model — via
 * $customField->values()->getRelated()->newQuery() — so that the package's
 * TenantScope global scope applies. Building it by hand with
 * DB::table('custom_field_values') would silently bypass tenant isolation.
 *
 * The id constraint is a whereIn over every custom field row sharing the
 * requested code (ModelService::getCustomFieldIds()), not just the single row
 * ModelService::getCustomField() resolves for its definition. Form versioning
 * can clone a field's code across sibling rows with different ids, and a
 * given record's value may live on any one of them.
 */
class CustomFieldExpressionCompiler
{
    /**
     * @param  CompiledExpression|null  $ownerKey  the key of the related row to read, when the caller already resolved the path to one row
     */
    public static function compile(
        Model $baseModel,
        string $field,
        ?string $relationship = null,
        ?CompiledExpression $ownerKey = null,
    ): ?CompiledExpression {
        if (! ModelService::isCustomField($field)) {
            return null;
        }

        if (! Utils::integrationCustomFieldsEnabled()) {
            return null;
        }

        try {
            return self::build($baseModel, $field, $relationship, $ownerKey);
        } catch (Throwable $e) {
            Log::warning('DataLens: could not compile custom field expression', [
                'field' => $field,
                'relationship' => $relationship,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private static function build(Model $baseModel, string $field, ?string $relationship, ?CompiledExpression $ownerKey): ?CompiledExpression
    {
        // Keep the morph-target encoding: stripping it here made the compiler
        // resolve a MorphTo via getRelated() with no branch context, which
        // returns a different model than the one the column displays.
        $segments = RelationshipPathSegment::decodedPath($relationship);

        $owner = $segments === []
            ? $baseModel
            : self::resolveRelatedModel($baseModel, $segments);

        if (! $owner instanceof Model) {
            return null;
        }

        $customField = ModelService::getCustomField($owner, $field);

        if ($customField === null) {
            return null;
        }

        $customFieldIds = ModelService::getCustomFieldIds($owner, $field);

        $subQuery = match (true) {
            $segments === [] => self::directSubQuery($baseModel, $customField, $customFieldIds),
            $ownerKey instanceof CompiledExpression => self::ownerKeySubQuery($ownerKey, $customField, $customFieldIds),
            default => self::relationSubQuery($baseModel, $segments, $customField, $customFieldIds),
        };

        if ($subQuery === null) {
            return null;
        }

        return new CompiledExpression('(' . $subQuery->toSql() . ')', $subQuery->getBindings());
    }

    /**
     * @param  array<int, int>  $customFieldIds
     */
    private static function directSubQuery(Model $baseModel, mixed $customField, array $customFieldIds)
    {
        $table = $baseModel->getTable();
        $key = $baseModel->getKeyName();
        $valuesTable = self::valuesTable($customField);

        // getRelated()->newQuery() instead of values()->getQuery(): the latter
        // hard-constrains to this single row's custom_field_id, which is
        // exactly what sibling-row resolution needs to widen. Building fresh
        // off the related model (rather than DB::table()) keeps TenantScope
        // applied — see the class docblock.
        // orderBy(custom_field_id): a record should only ever have a value on
        // one sibling row, but without an explicit order a multi-id whereIn
        // makes limit(1) pick whichever row storage happens to return first.
        // Lowest custom_field_id wins, matching TableColumnConfigurator's
        // matchCustomFieldForRecord() rule so the rendered value can't
        // disagree with this column's own sort/filter for the same record.
        return $customField->values()->getRelated()->newQuery()
            ->select($customField->getValueColumn())
            ->whereIn("{$valuesTable}.custom_field_id", $customFieldIds)
            ->whereColumn("{$valuesTable}.entity_id", "{$table}.{$key}")
            ->orderBy("{$valuesTable}.custom_field_id")
            ->limit(1);
    }

    /**
     * @param  array<int, int>  $customFieldIds
     */
    private static function ownerKeySubQuery(CompiledExpression $ownerKey, mixed $customField, array $customFieldIds)
    {
        $valuesTable = self::valuesTable($customField);

        return $customField->values()->getRelated()->newQuery()
            ->select($customField->getValueColumn())
            ->whereIn("{$valuesTable}.custom_field_id", $customFieldIds)
            ->whereRaw(SafeIdentifierEscaper::buildColumnReference('entity_id', $valuesTable) . ' = ' . $ownerKey->sql, $ownerKey->bindings)
            ->orderBy("{$valuesTable}.custom_field_id")
            ->limit(1);
    }

    /**
     * @param  array<int, array{0: string, 1: ?string}>  $segments
     * @param  array<int, int>  $customFieldIds
     */
    private static function relationSubQuery(Model $baseModel, array $segments, mixed $customField, array $customFieldIds)
    {
        $valuesTable = self::valuesTable($customField);

        $subQuery = $customField->values()->getRelated()->newQuery()
            ->select($customField->getValueColumn())
            ->whereIn("{$valuesTable}.custom_field_id", $customFieldIds);

        $currentModel = $baseModel;
        // Each hop gets its own alias. Without one, a self-referential relation
        // reuses the outer table's name and the correlation becomes ambiguous;
        // a repeated segment emits the table twice and fails outright.
        $previousTable = $baseModel->getTable();

        foreach ($segments as $index => [$segment, $morphTarget]) {
            $relation = ModelService::resolveRelation($currentModel, $segment);

            if (! $relation instanceof Relation) {
                return null;
            }

            $relatedModel = self::relatedModelFor($currentModel, $segment, $relation, $morphTarget);

            if (! $relatedModel instanceof Model) {
                return null;
            }

            $alias = 'dl_rel_' . $index;

            self::joinSegment($subQuery, $relation, $previousTable, $relatedModel->getTable(), $alias, $morphTarget);

            $currentModel = $relatedModel;
            $previousTable = $alias;
        }

        // Same determinism/consistency rationale as directSubQuery() above.
        return $subQuery
            ->whereColumn("{$valuesTable}.entity_id", "{$previousTable}.{$currentModel->getKeyName()}")
            ->orderBy("{$valuesTable}.custom_field_id")
            ->limit(1);
    }

    private static function joinSegment(
        $subQuery,
        Relation $relation,
        string $previousTable,
        string $relatedTable,
        string $alias,
        ?string $morphTarget,
    ): void {
        $aliased = "{$relatedTable} as {$alias}";

        if ($relation instanceof MorphTo) {
            if ($morphTarget === null) {
                throw new UnsupportedRelationException(MorphTo::class);
            }

            $subQuery->join(
                $aliased,
                "{$previousTable}.{$relation->getForeignKeyName()}",
                '=',
                "{$alias}." . ($relation->getOwnerKeyName() ?? (new $morphTarget)->getKeyName()),
            )->where("{$previousTable}.{$relation->getMorphType()}", (new $morphTarget)->getMorphClass());

            return;
        }

        if ($relation instanceof BelongsTo) {
            $subQuery->join(
                $aliased,
                "{$previousTable}.{$relation->getForeignKeyName()}",
                '=',
                "{$alias}.{$relation->getOwnerKeyName()}",
            );

            return;
        }

        if ($relation instanceof MorphMany || $relation instanceof MorphOne) {
            $subQuery->join(
                $aliased,
                "{$alias}.{$relation->getForeignKeyName()}",
                '=',
                "{$previousTable}.{$relation->getLocalKeyName()}",
            )->where("{$alias}.{$relation->getMorphType()}", $relation->getMorphClass());

            return;
        }

        if (! $relation instanceof HasOne && ! $relation instanceof HasMany) {
            throw new UnsupportedRelationException($relation::class);
        }

        $subQuery->join(
            $aliased,
            "{$alias}.{$relation->getForeignKeyName()}",
            '=',
            "{$previousTable}.{$relation->getLocalKeyName()}",
        );
    }

    /**
     * A MorphTo has no single related model, so getRelated() cannot answer this
     * without the declared branch. The encoded target is authoritative.
     */
    private static function relatedModelFor(Model $currentModel, string $segment, Relation $relation, ?string $morphTarget): ?Model
    {
        if ($relation instanceof MorphTo) {
            if (! MorphTargetResolver::isAllowedTarget($currentModel::class, $segment, $morphTarget)) {
                return null;
            }

            return new $morphTarget;
        }

        $related = $relation->getRelated();

        return ModelService::isModelExcluded($related::class) ? null : $related;
    }

    /**
     * @param  array<int, array{0: string, 1: ?string}>  $segments
     */
    private static function resolveRelatedModel(Model $baseModel, array $segments): ?Model
    {
        $currentModel = $baseModel;

        foreach ($segments as [$segment, $morphTarget]) {
            $relation = ModelService::resolveRelation($currentModel, $segment);

            if (! $relation instanceof Relation) {
                return null;
            }

            $currentModel = self::relatedModelFor($currentModel, $segment, $relation, $morphTarget);

            if (! $currentModel instanceof Model) {
                return null;
            }
        }

        return $currentModel;
    }

    private static function valuesTable(mixed $customField): string
    {
        return $customField->values()->getRelated()->getTable();
    }
}
