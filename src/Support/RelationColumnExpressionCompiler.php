<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Closure;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Exceptions\UnsupportedRelationException;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Throwable;

/**
 * Compiles a column on a to-one related model into a correlated subquery.
 *
 * Qualifying the column with the relation name — `user.name` — emits SQL for a
 * table that is not in the query, so a relationship source has to correlate
 * instead. Only the first hop references the outer row; every later hop is an
 * ordinary join inside the subquery, which is the most portable shape.
 *
 * To-many relations are refused rather than resolved with an arbitrary
 * `limit 1`: "the first of many" is a value nobody asked for, and picking one
 * silently is how a report ends up quietly wrong. Aggregating over a to-many
 * relation is a separate source type.
 *
 * One-of-many and HasOneThrough hops go through Laravel's
 * getRelationExistenceQuery() + mergeConstraintsFrom() so ofMany aggregate
 * joins and relation-query wheres travel with the operand. At the end of a path
 * that query reads the field itself. In the middle it reads only the key of the
 * row the relation resolves, and the related table joins the path on that key,
 * so the "which row" rule stays Laravel's at every depth. An ordered to-one hop
 * in the middle does the same, because a plain join would let a later hop drop
 * the row the order puts first. So does a hop with raw SQL, an extra join or an
 * offset, which an alias cannot carry. Other to-one hops (including nested /
 * morph-branch / self-referential) use an aliased join path and merge the relation
 * query's own wheres and ordering plus the related model's global scopes onto that
 * alias. A morph branch has no existence query, so names in its raw SQL are
 * rewritten to the alias.
 *
 * Neither path can honour every query state. Anything it would silently drop,
 * such as a having, makes the operand degrade to NULL instead. Answering with a
 * row the relation excludes is the failure this whole class exists to avoid.
 */
class RelationColumnExpressionCompiler
{
    private const string ALIAS_PREFIX = 'dl_fb_';

    private const string BASE_ALIAS = 'dl_fb_base';

    public static function compile(Model $baseModel, string $relationship, string $field): ?CompiledExpression
    {
        if ($relationship === '' || $field === '') {
            return null;
        }

        return self::attempt($baseModel, $relationship, $field);
    }

    /**
     * The key of the related row the path resolves. Internal to query building, so the
     * field exclusions that guard a displayed column do not apply to it.
     */
    public static function compileKey(Model $baseModel, string $relationship): ?CompiledExpression
    {
        return $relationship === '' ? null : self::attempt($baseModel, $relationship, null);
    }

    private static function attempt(Model $baseModel, string $relationship, ?string $field): ?CompiledExpression
    {
        try {
            return self::build($baseModel, $relationship, $field);
        } catch (Throwable $e) {
            Log::warning('DataLens: could not compile relationship column expression', [
                'relationship' => $relationship,
                'field' => $field,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private static function build(Model $baseModel, string $relationship, ?string $field): ?CompiledExpression
    {
        if (! ModelService::isRelationshipAllowed($baseModel, $relationship)) {
            return null;
        }

        $segments = RelationshipPathSegment::decodedPath($relationship);

        if ($segments === []) {
            return null;
        }

        return self::compileViaAliasedJoins($baseModel, $segments, $field);
    }

    /**
     * @param  array<int, array{0: string, 1: ?string}>  $segments
     */
    private static function compileViaAliasedJoins(Model $baseModel, array $segments, ?string $field): ?CompiledExpression
    {
        $currentModel = $baseModel;
        $subQuery = null;
        $alias = '';

        foreach ($segments as $index => [$segment, $morphTarget]) {
            $relation = ModelService::resolveRelation($currentModel, $segment);

            if (! $relation instanceof Relation) {
                return null;
            }

            $relatedModel = self::relatedModelFor($currentModel, $segment, $relation, $morphTarget);

            if (! $relatedModel instanceof Model) {
                return null;
            }

            $relatedModel = clone $relatedModel;
            $resolvedConnection = DataLens::resolveConnectionFor($relatedModel);
            if ($resolvedConnection !== null) {
                $relatedModel->setConnection($resolvedConnection);
            }

            $previousAlias = $alias;
            $alias = self::ALIAS_PREFIX . $index;
            $isLast = $index === count($segments) - 1;

            $relationQuery = $relation->getQuery()->getQuery();
            $scopedQuery = self::scopedQuery($relation, $relatedModel);

            $hidesParent = $subQuery === null && self::readsTable($relation, $currentModel->getTable(), $relationQuery, $scopedQuery);

            if (self::usesExistenceQuery($relation)
                || (self::needsResolvedRow($relation, $relationQuery, $scopedQuery, $isLast)
                    && (($subQuery === null && ! $hidesParent) || self::canStandUnderAlias($currentModel)))) {
                $relatedField = self::readableField($relatedModel, $isLast ? $field : null);

                if ($relatedField === null || (! $isLast && ! SchemaColumnInspector::tableHasColumn($relatedModel, $relatedField))) {
                    return null;
                }

                $resolved = self::resolveRow($subQuery, $currentModel, $relation, $segment, $previousAlias, $relatedModel, $alias, $relatedField, $isLast, $hidesParent && (self::isOneOfMany($relation) || self::canStandUnderAlias($currentModel)));

                if ($resolved === null || ! self::hasStoredKeys($currentModel, $relation, $relatedModel)) {
                    return null;
                }

                if (! $resolved instanceof Builder) {
                    return $resolved;
                }

                // The existence query already applied the related model's scopes and the
                // relation's own constraints when it picked the row.
                $subQuery = $resolved;
                $currentModel = $relatedModel;

                continue;
            }

            if (! self::hasOnlyExpressibleQueryState($relationQuery, $segment, 'relation')
                || ! self::hasOnlyExpressibleQueryState($scopedQuery, $relatedModel::class, 'global scope')
                || ! self::hasStoredKeys($currentModel, $relation, $relatedModel)) {
                return null;
            }

            $aliased = $relatedModel->getTable() . ' as ' . $alias;

            if ($index === 0) {
                $subQuery = $relatedModel->getConnection()->table($aliased);
                self::correlateToOuterRow($subQuery, $relation, $baseModel->getTable(), $alias, $morphTarget);
            } else {
                self::joinHop($subQuery, $relation, $previousAlias, $aliased, $alias, $morphTarget);
            }

            // The relation's own ordering first, then the related model's scopes, as Eloquent applies them.
            self::applyConstraints($subQuery, $relationQuery, $relatedModel->getTable(), $alias);
            self::applyConstraints($subQuery, $scopedQuery, $relatedModel->getTable(), $alias);

            $currentModel = $relatedModel;
        }

        $field = self::readableField($currentModel, $field);

        if (! $subQuery instanceof Builder || $field === null) {
            return null;
        }

        $subQuery
            ->selectRaw(SafeIdentifierEscaper::buildColumnReference($field, $alias))
            ->limit(1);

        return new CompiledExpression('(' . $subQuery->toSql() . ')', $subQuery->getBindings());
    }

    /**
     * Read the one row the relation resolves for the previous hop, through a correlated
     * existence query whose parent is the previous hop's alias. The last hop selects its
     * field from that query. A hop in the middle joins the related table on the row's key.
     */
    private static function resolveRow(
        ?Builder $subQuery,
        Model $currentModel,
        Relation $relation,
        string $segment,
        string $previousAlias,
        Model $relatedModel,
        string $alias,
        string $field,
        bool $isLast,
        bool $hidesParent,
    ): Builder | CompiledExpression | null {
        $parent = self::onReportingConnection($currentModel);
        $parentTable = $currentModel->getTable();

        if ($subQuery instanceof Builder) {
            $parentTable = $previousAlias;
        } elseif ($hidesParent) {
            // Inside the existence query a table the relation reads would hide the outer row of
            // the same name, so the outer row is read again under an alias.
            $parentTable = self::BASE_ALIAS;
            $key = $currentModel->getKeyName();

            if (! SchemaColumnInspector::tableHasColumn($currentModel, $key)) {
                return null;
            }

            $subQuery = $relatedModel->getConnection()
                ->table($currentModel->getTable() . ' as ' . $parentTable)
                ->whereColumn("{$parentTable}.{$key}", "{$currentModel->getTable()}.{$key}");
        }

        $parent->setTable($parentTable);

        // A model that computes its table name ignores setTable(), and would correlate to the wrong row.
        if ($parent->getTable() !== $parentTable) {
            return null;
        }

        $relation = ModelService::resolveRelation($parent, $segment);

        if (! $relation instanceof Relation) {
            return null;
        }

        $value = self::compileViaExistenceQuery($parent, $relation, $field);

        if (! $value instanceof CompiledExpression) {
            return null;
        }

        if ($isLast) {
            if (! $subQuery instanceof Builder) {
                return $value;
            }

            $subQuery->selectRaw($value->sql, $value->bindings)->limit(1);

            return new CompiledExpression('(' . $subQuery->toSql() . ')', $subQuery->getBindings());
        }

        $aliased = $relatedModel->getTable() . ' as ' . $alias;
        $subQuery = $subQuery instanceof Builder
            ? $subQuery->crossJoin($aliased)
            : $relatedModel->getConnection()->table($aliased);

        return $subQuery->whereRaw(SafeIdentifierEscaper::buildColumnReference($field, $alias) . ' = ' . $value->sql, $value->bindings);
    }

    /**
     * A one-of-many relation creates its aggregate subquery when it is defined, on the
     * connection its related model inherits, so the parent has to be there first.
     */
    private static function onReportingConnection(Model $model): Model
    {
        $resolved = $model->newInstance();
        $resolved->setConnection(DataLens::resolveConnectionFor($model));

        return $resolved;
    }

    private static function readsTable(Relation $relation, string $table, Builder $relationQuery, Builder $scopedQuery): bool
    {
        if ($relation->getRelated()->getTable() === $table) {
            return true;
        }

        foreach ([...$relationQuery->joins ?? [], ...$scopedQuery->joins ?? []] as $join) {
            if (is_string($join->table) && Str::afterLast(strtolower($join->table), ' as ') === strtolower($table)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A model that computes its table name ignores setTable(), so it cannot stand in for an aliased row.
     */
    private static function canStandUnderAlias(Model $model): bool
    {
        return $model->newInstance()->setTable(self::BASE_ALIAS)->getTable() === self::BASE_ALIAS;
    }

    private static function readableField(Model $model, ?string $field): ?string
    {
        if ($field === null) {
            return $model->getKeyName();
        }

        return ModelService::isFieldAllowed($model, $field) ? $field : null;
    }

    /**
     * @param  Model  $resolvedBase  already on its resolved connection; it is not resolved again
     */
    private static function compileViaExistenceQuery(Model $resolvedBase, Relation $relation, string $field): ?CompiledExpression
    {
        // The related model inherits the resolved base connection, so ask the resolver about
        // a fresh instance, as every other call site does. No answer keeps the inherited one.
        $related = clone $relation->getRelated();
        $relatedConnection = DataLens::resolveConnectionFor(new ($related::class));

        if ($relatedConnection !== null) {
            $related->setConnection($relatedConnection);
        }

        // A related model that pins its own connection keeps the aggregate there, and Laravel
        // qualifies it with that database's name, so the latest row would come from the wrong data.
        if (self::isOneOfMany($relation)
            && $relation->getRelated()->getConnection()->getDatabaseName() !== $related->getConnection()->getDatabaseName()) {
            Log::warning('DataLens: one-of-many relation is defined on a different database than the reporting connection', [
                'relation' => $relation::class,
                'related' => $related::class,
            ]);

            return null;
        }

        $selectColumn = SafeIdentifierEscaper::escapeTableName($related->getTable())
            . '.'
            . SafeIdentifierEscaper::escapeColumnName($field);

        $subQuery = $relation->getRelationExistenceQuery(
            $related->newQuery(),
            $resolvedBase->newQuery(),
            [new Expression($selectColumn)],
        )->limit(1);

        // Match QueriesRelationships::withAggregate / addHasWhere — relation
        // query wheres (non-ofMany constraints) live on $relation->getQuery().
        $subQuery->mergeConstraintsFrom($relation->getQuery());

        $relationQuery = $relation->getQuery()->getQuery();

        // Without its grouping a relation still gives the same first row, unless raw SQL orders
        // it by a total or an offset skips groups.
        $needsGroups = ! empty($relationQuery->offset)
            || collect($relationQuery->orders)->contains(fn (array $order): bool => isset($order['sql']) || ($order['column'] ?? null) instanceof ExpressionContract);

        if (! self::hasOnlyExpressibleQueryState($relationQuery, $relation::class, 'relation', ['havings', 'unions', ...$needsGroups ? ['groups'] : []])) {
            return null;
        }

        self::carryJoins($subQuery->getQuery(), $relationQuery, $relation);
        $subQuery->getQuery()->offset = $relationQuery->offset;

        // mergeConstraintsFrom copies wheres only, so an ordered relation
        // (`->latest()`, `->orderByDesc(...)`) would otherwise resolve whichever
        // row the engine returns first. A one-of-many keeps its rule in the
        // aggregate join instead, so it has nothing to carry here.
        self::carryOrders($subQuery->getQuery(), $relationQuery);

        // Applied here, not when the SQL is built: a scope that selects columns or sets its own
        // limit would otherwise turn this into more than one value.
        $query = $subQuery->applyScopes()->getQuery();

        // Resetting the columns below would take away the name a having reads.
        $selectsMore = count($query->columns ?? []) > 1;

        if (! self::hasOnlyExpressibleQueryState($query, $related::class, 'global scope', $selectsMore ? ['havings', 'unions'] : ['unions'])) {
            return null;
        }

        $query->bindings['select'] = [];
        $query->columns = [new Expression($selectColumn)];
        $query->limit(1);

        self::requalifySelfRelation($query, $related->getTable(), $field);

        return new CompiledExpression('(' . $query->toSql() . ')', $query->getBindings());
    }

    /**
     * The existence query already has the joins the relation type adds itself: a one-of-many's
     * aggregate, and every table a through relation crosses. The relation query starts with those
     * tables, but where the existence query puts them and which alias it gives them depends on
     * the Laravel version.
     */
    private static function carryJoins(Builder $target, Builder $source, Relation $relation): void
    {
        $joins = $source->joins ?? [];
        $ownBindings = 0;

        if ($relation instanceof HasOneThrough) {
            self::joinThroughTablesFirst($target);

            $ownTables = array_filter(array_map(self::joinedTable(...), $target->joins ?? []));

            while ($joins !== [] && ($index = array_search(self::joinedTable($joins[0]), $ownTables, true)) !== false) {
                $ownBindings += count(array_shift($joins)->getBindings());
                unset($ownTables[$index]);
            }
        }

        if ($joins === []) {
            return;
        }

        $target->joins = [...$target->joins ?? [], ...$joins];
        $target->addBinding(array_slice($source->getRawBindings()['join'], $ownBindings), 'join');
    }

    /**
     * Laravel 12 joins a one-of-many's aggregate before the through table its condition names,
     * which no database accepts.
     */
    private static function joinThroughTablesFirst(Builder $query): void
    {
        [$tables, $aggregates] = collect($query->joins ?? [])->partition(fn (JoinClause $join): bool => self::joinedTable($join) !== null);

        if ($aggregates->isEmpty() || $aggregates->keys()->first() > $tables->keys()->last()) {
            return;
        }

        $bindings = $query->getRawBindings()['join'];
        $tableBindings = $tables->sum(fn (JoinClause $join): int => count($join->getBindings()));
        $aggregateBindings = count($bindings) - $tableBindings;

        $query->joins = [...$tables, ...$aggregates];
        $query->setBindings([...array_slice($bindings, $aggregateBindings), ...array_slice($bindings, 0, $aggregateBindings)], 'join');
    }

    private static function joinedTable(JoinClause $join): ?string
    {
        return is_string($join->table) ? Str::before(strtolower($join->table), ' as ') : null;
    }

    /**
     * getRelationExistenceQueryForSelfRelation aliases FROM to
     * `{table} as laravel_reserved_N` but leaves a SELECT that still names
     * `{table}.{field}`, which binds to the outer row in a correlated
     * scalar subquery. Point the SELECT at the alias instead.
     */
    private static function requalifySelfRelation(Builder $query, string $table, string $field): void
    {
        if (! is_string($query->from)) {
            return;
        }

        if (! preg_match('/^' . preg_quote($table, '/') . '\s+as\s+(\S+)$/i', $query->from, $matches)) {
            return;
        }

        $alias = $matches[1];
        $query->columns = [
            new Expression(
                SafeIdentifierEscaper::escapeTableName($alias)
                . '.'
                . SafeIdentifierEscaper::escapeColumnName($field)
            ),
        ];
        $query->orders = self::requalifyOrders($query->orders ?? [], $table, $alias);
    }

    /**
     * One predicate owns the routing decision: only a relation that resolves to
     * a single row, and whose "which row" rule lives somewhere hand-built SQL
     * cannot reach, needs Laravel's existence query.
     */
    private static function usesExistenceQuery(Relation $relation): bool
    {
        if (! self::isSingleResultRelation($relation)) {
            return false;
        }

        if ($relation instanceof HasOneThrough) {
            return true;
        }

        return self::isOneOfMany($relation);
    }

    /**
     * A plain to-one hop that has to be resolved to its row before the path goes on, or
     * whose query only makes sense against the related table's own name.
     */
    private static function needsResolvedRow(Relation $relation, Builder $relationQuery, Builder $scopedQuery, bool $isLast): bool
    {
        if (! self::isSingleResultRelation($relation)) {
            return false;
        }

        $isOrdered = ! empty($relationQuery->orders) || ! empty($scopedQuery->orders);

        if ($isOrdered && ! $isLast && ! $relation instanceof BelongsTo) {
            return true;
        }

        return collect([$relationQuery, $scopedQuery])->contains(
            fn (Builder $query): bool => ! empty($query->joins) || ! empty($query->offset) || self::hasRawSql($query),
        );
    }

    private static function hasRawSql(Builder $query): bool
    {
        foreach ([...$query->wheres ?? [], ...$query->orders ?? []] as $clause) {
            if (strtolower((string) ($clause['type'] ?? '')) === 'raw') {
                return true;
            }

            foreach (Arr::flatten($clause) as $value) {
                if ($value instanceof EloquentBuilder) {
                    $value = $value->getQuery();
                }

                if ($value instanceof ExpressionContract || ($value instanceof Builder && self::isRawSubQuery($value))) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isRawSubQuery(Builder $query): bool
    {
        return ! empty($query->joins)
            || ! empty($query->havings)
            || collect($query->columns)->contains(fn (mixed $column): bool => $column instanceof ExpressionContract)
            || self::hasRawSql($query);
    }

    private static function isSingleResultRelation(Relation $relation): bool
    {
        if ($relation instanceof MorphTo) {
            return false;
        }

        if ($relation instanceof HasOne || $relation instanceof MorphOne || $relation instanceof BelongsTo) {
            return true;
        }

        return $relation instanceof HasOneThrough;
    }

    private static function isOneOfMany(Relation $relation): bool
    {
        return method_exists($relation, 'isOneOfMany') && $relation->isOneOfMany();
    }

    /**
     * The aliased path can requalify wheres and orders and nothing else. A
     * relation carrying state outside that set would be compiled without it,
     * which means answering with a row the relation never selects — refuse
     * instead, exactly as a to-many operand is refused.
     */
    private static function hasOnlyExpressibleQueryState(Builder $query, string $subject, string $origin, array $refused = ['joins', 'groups', 'havings', 'unions', 'offset']): bool
    {
        $lost = array_filter(
            $refused,
            fn (string $clause): bool => ! empty($query->{$clause}),
        );

        if (self::ordersBySelectedAlias($query)) {
            $lost[] = 'orders';
        }

        if (self::readsSubQuery($query)) {
            $lost[] = 'from';
        }

        if ($query->limit === 0) {
            $lost[] = 'limit';
        }

        if ($query->distinct && ! empty($query->offset)) {
            $lost[] = 'distinct';
        }

        if ($lost === []) {
            return true;
        }

        Log::warning('DataLens: relationship operand carries query state that cannot be replayed', [
            'subject' => $subject,
            'origin' => $origin,
            'clause' => implode(', ', $lost),
        ]);

        return false;
    }

    /**
     * The operand selects one column, so an order on a name the relation selected would point at nothing.
     */
    private static function ordersBySelectedAlias(Builder $query): bool
    {
        $aliases = [];

        foreach ($query->columns ?? [] as $column) {
            $sql = $column instanceof ExpressionContract ? $column->getValue($query->getGrammar()) : $column;

            if (is_string($sql) && preg_match('/\bas\s+[`"\[]?(\w+)[`"\]]?\s*$/i', $sql, $matches) === 1) {
                $aliases[] = $matches[1];
            }
        }

        if ($aliases === []) {
            return false;
        }

        $namesAlias = '/(?<![\w.`"])[`"]?(?:' . implode('|', $aliases) . ')\b/i';

        return collect($query->orders ?? [])->contains(function (array $order) use ($aliases, $namesAlias, $query): bool {
            $column = $order['sql'] ?? $order['column'] ?? null;

            if ($column instanceof ExpressionContract) {
                $column = $column->getValue($query->getGrammar());
            } elseif (! isset($order['sql'])) {
                return in_array($column, $aliases, true);
            }

            return preg_match($namesAlias, (string) $column) === 1;
        });
    }

    private static function readsSubQuery(Builder $query): bool
    {
        return $query->from instanceof ExpressionContract
            && str_starts_with(ltrim((string) $query->from->getValue($query->getGrammar())), '(');
    }

    /**
     * A raw connection builder applies no global scopes, so soft deletes, tenant scoping and
     * every other scope on the related model would vanish from the sub-query. This is the
     * scoped query to replay them from, without the scopes the relation removed.
     */
    private static function scopedQuery(Relation $relation, Model $relatedModel): Builder
    {
        $query = $relatedModel->newQuery();

        // A MorphTo keeps some calls, such as withTrashed(), to repeat for each target.
        if ($relation instanceof MorphTo) {
            // The method is protected before Laravel 13, where calling it from here does nothing.
            Closure::bind(fn (MorphTo $morphTo): EloquentBuilder => $morphTo->replayMacros($query), null, MorphTo::class)($relation);
        }

        $query->withoutGlobalScopes($relation->getQuery()->removedScopes());

        // applyScopes(), not newQuery() alone: newQuery() only *registers* the
        // global scopes on the Eloquent builder, and they are not folded into
        // the underlying query until it is compiled.
        return $query->applyScopes()->getQuery();
    }

    /**
     * Copy wheres and ordering onto the aliased subquery, rewriting `{table}.col` and
     * `col` to `{alias}.col`. A relation query is obtained via noConstraints, so the
     * parent-key equality from addConstraints is not present.
     */
    private static function applyConstraints(Builder $subQuery, Builder $source, string $table, string $alias): void
    {
        if (! empty($source->wheres)) {
            // Grouped, so an `or` in one hop cannot widen another hop or the correlation.
            $subQuery->addNestedWhereQuery($subQuery->forNestedWhere()->mergeWheres(
                self::requalifyWheres($source->wheres, $table, $alias),
                $source->getRawBindings()['where'],
            ));
        }

        self::carryOrders($subQuery, $source, $table, $alias);
    }

    private static function carryOrders(
        Builder $target,
        Builder $source,
        ?string $table = null,
        ?string $alias = null,
    ): void {
        $orders = $source->orders ?? [];

        if ($orders === []) {
            return;
        }

        $target->orders = array_merge(
            $target->orders ?? [],
            $table !== null && $alias !== null
                ? self::requalifyOrders($orders, $table, $alias)
                : $orders,
        );

        foreach ($source->getRawBindings()['order'] as $binding) {
            $target->addBinding($binding, 'order');
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $orders
     * @return array<int, array<string, mixed>>
     */
    private static function requalifyOrders(array $orders, string $table, string $alias): array
    {
        return array_map(
            function (array $order) use ($table, $alias): array {
                if (isset($order['sql']) && is_string($order['sql'])) {
                    $order['sql'] = self::requalifyRawSql($order['sql'], $table, $alias);
                }

                if (isset($order['column']) && is_string($order['column'])) {
                    $order['column'] = self::requalifyIdentifier($order['column'], $table, $alias);
                }

                return $order;
            },
            $orders,
        );
    }

    /**
     * Rewrite `{related_table}.col` and a bare `col` to `{alias}.col` across a where list.
     * A bare name is ambiguous as soon as a second hop has a column of the same name.
     *
     * Closure constraints are stored by Laravel as `Nested` entries holding a
     * child Builder rather than a string, and the array form of whereColumn
     * nests the same way. Rewriting only top-level strings would leave those
     * children pointing at the un-aliased table, which the aliased sub-query no
     * longer exposes — so recurse into them.
     *
     * Identifiers are not always top-level strings. `whereBetweenColumns` keeps
     * its two bounds in `values` (which the grammar wraps as identifiers, not
     * as bindings), and `whereRowValues`/`whereFullText` keep theirs in a
     * `columns` array. Those need requalifying too, while genuinely literal
     * arrays — `whereIn`, `whereBetween` — must be left alone.
     *
     * Inside a sub-query (`whereHas`) a bare name belongs to that query's own
     * table, so only names with the related table in front are rewritten there.
     *
     * @param  array<int, array<string, mixed>>  $wheres
     * @return array<int, array<string, mixed>>
     */
    private static function requalifyWheres(array $wheres, string $table, string $alias, bool $ownsBareNames = true): array
    {
        $requalified = [];

        foreach ($wheres as $where) {
            $copy = [];
            $type = $where['type'] ?? null;

            foreach ($where as $key => $value) {
                if ($key === 'values') {
                    $copy[$key] = $type === 'betweenColumns' && is_array($value)
                        ? self::requalifyIdentifiers($value, $table, $alias, $ownsBareNames)
                        : $value;

                    continue;
                }

                if ($key === 'columns' && is_array($value) && in_array($type, ['RowValues', 'Fulltext', 'valueBetween'], true)) {
                    $copy[$key] = self::requalifyIdentifiers($value, $table, $alias, $ownsBareNames);

                    continue;
                }

                if ($value instanceof Builder) {
                    $value->wheres = self::requalifyWheres($value->wheres ?? [], $table, $alias, $ownsBareNames && $type === 'Nested');
                    $copy[$key] = $value;

                    continue;
                }

                if ($value instanceof EloquentBuilder) {
                    $base = $value->getQuery();
                    $base->wheres = self::requalifyWheres($base->wheres ?? [], $table, $alias, $ownsBareNames && $type === 'Nested');
                    $copy[$key] = $value;

                    continue;
                }

                if ($key === 'sql' && is_string($value)) {
                    $copy[$key] = self::requalifyRawSql($value, $table, $alias);

                    continue;
                }

                $copy[$key] = is_string($value) && in_array($key, ['column', 'first', 'second'], true)
                    ? self::requalifyIdentifier($value, $table, $alias, $ownsBareNames)
                    : $value;
            }

            $requalified[] = $copy;
        }

        return $requalified;
    }

    /**
     * @param  array<int|string, mixed>  $identifiers
     * @return array<int|string, mixed>
     */
    private static function requalifyIdentifiers(array $identifiers, string $table, string $alias, bool $ownsBareNames): array
    {
        return array_map(
            fn (mixed $identifier): mixed => is_string($identifier)
                ? self::requalifyIdentifier($identifier, $table, $alias, $ownsBareNames)
                : $identifier,
            $identifiers,
        );
    }

    private static function requalifyIdentifier(string $identifier, string $table, string $alias, bool $ownsBareNames = true): string
    {
        if (str_starts_with($identifier, $table . '.')) {
            return $alias . '.' . Str::after($identifier, $table . '.');
        }

        return $ownsBareNames && ! str_contains(Str::before($identifier, '->'), '.')
            ? $alias . '.' . $identifier
            : $identifier;
    }

    /**
     * Point `{table}.` at the alias, quoted or not, outside string literals.
     */
    private static function requalifyRawSql(string $sql, string $table, string $alias): string
    {
        $name = preg_quote($table, '/');

        return (string) preg_replace(
            "/'(?:[^'\\\\]|''|\\\\.)*'(*SKIP)(*FAIL)|(?<![\\w.`\"])([`\"]?){$name}\\1(?=\\s*\\.)/s",
            '${1}' . $alias . '${1}',
            $sql,
        );
    }

    /**
     * The only reference to the outer query. Everything downstream joins
     * normally, so drivers never have to resolve an outer name inside a join.
     */
    private static function correlateToOuterRow(
        Builder $subQuery,
        Relation $relation,
        string $outerTable,
        string $alias,
        ?string $morphTarget,
    ): void {
        if ($relation instanceof MorphTo) {
            if ($morphTarget === null) {
                throw new UnsupportedRelationException(MorphTo::class);
            }

            $subQuery
                ->whereColumn("{$alias}." . ($relation->getOwnerKeyName() ?? (new $morphTarget)->getKeyName()), "{$outerTable}.{$relation->getForeignKeyName()}")
                ->where("{$outerTable}.{$relation->getMorphType()}", (new $morphTarget)->getMorphClass());

            return;
        }

        if ($relation instanceof BelongsTo) {
            $subQuery->whereColumn(
                "{$alias}.{$relation->getOwnerKeyName()}",
                "{$outerTable}.{$relation->getForeignKeyName()}",
            );

            return;
        }

        self::guardToOne($relation);

        $subQuery->whereColumn(
            "{$alias}.{$relation->getForeignKeyName()}",
            "{$outerTable}.{$relation->getLocalKeyName()}",
        );

        if ($relation instanceof MorphOne) {
            $subQuery->where("{$alias}.{$relation->getMorphType()}", $relation->getMorphClass());
        }
    }

    private static function joinHop(
        Builder $subQuery,
        Relation $relation,
        string $previousAlias,
        string $aliased,
        string $alias,
        ?string $morphTarget,
    ): void {
        if ($relation instanceof MorphTo) {
            if ($morphTarget === null) {
                throw new UnsupportedRelationException(MorphTo::class);
            }

            $subQuery->join($aliased, function (JoinClause $join) use ($alias, $previousAlias, $relation, $morphTarget): void {
                $join
                    ->on("{$alias}." . ($relation->getOwnerKeyName() ?? (new $morphTarget)->getKeyName()), '=', "{$previousAlias}.{$relation->getForeignKeyName()}")
                    ->where("{$previousAlias}.{$relation->getMorphType()}", (new $morphTarget)->getMorphClass());
            });

            return;
        }

        if ($relation instanceof BelongsTo) {
            $subQuery->join(
                $aliased,
                "{$alias}.{$relation->getOwnerKeyName()}",
                '=',
                "{$previousAlias}.{$relation->getForeignKeyName()}",
            );

            return;
        }

        self::guardToOne($relation);

        $subQuery->join($aliased, function (JoinClause $join) use ($alias, $previousAlias, $relation): void {
            $join->on("{$alias}.{$relation->getForeignKeyName()}", '=', "{$previousAlias}.{$relation->getLocalKeyName()}");

            if ($relation instanceof MorphOne) {
                $join->where("{$alias}.{$relation->getMorphType()}", $relation->getMorphClass());
            }
        });
    }

    private static function guardToOne(Relation $relation): void
    {
        if ($relation instanceof HasOne || $relation instanceof MorphOne) {
            return;
        }

        throw new UnsupportedRelationException($relation::class);
    }

    /**
     * A relation can name a key a table does not have, and one unknown column in the
     * report's own SQL makes the whole report fail.
     */
    private static function hasStoredKeys(Model $currentModel, Relation $relation, Model $relatedModel): bool
    {
        $keys = match (true) {
            $relation instanceof BelongsTo => [
                [$currentModel, $relation->getForeignKeyName()],
                [$relatedModel, $relation->getOwnerKeyName() ?? $relatedModel->getKeyName()],
            ],
            $relation instanceof HasOne, $relation instanceof MorphOne => [
                [$currentModel, $relation->getLocalKeyName()],
                [$relatedModel, $relation->getForeignKeyName()],
            ],
            // A subclass can cross more tables, and a key that names its table can belong to any joined one.
            $relation::class === HasOneThrough::class => array_filter([
                [$currentModel, $relation->getLocalKeyName()],
                [$relation->getParent(), $relation->getFirstKeyName()],
                [$relation->getParent(), $relation->getSecondLocalKeyName()],
                [$relatedModel, $relation->getForeignKeyName()],
            ], fn (array $key): bool => ! str_contains($key[1], '.')),
            default => [],
        };

        if ($relation instanceof MorphTo || $relation instanceof MorphOne) {
            $keys[] = [$relation instanceof MorphTo ? $currentModel : $relatedModel, $relation->getMorphType()];
        }

        return collect($keys)->every(fn (array $key): bool => SchemaColumnInspector::tableHasColumn(...$key));
    }

    /**
     * A MorphTo has no single related model, so the declared branch is the only
     * thing that can answer which table to read.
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
}
