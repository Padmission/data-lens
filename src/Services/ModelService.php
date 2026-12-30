<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use ArrayObject;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Padmission\DataLens\Contracts\HasDataLensVirtualColumns;
use Padmission\DataLens\Data\VirtualColumnDefinition;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportRevision;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleHistory;
use Padmission\DataLens\Models\CustomReportScheduleRecipient;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Models\CustomReportUser;
use Padmission\DataLens\Models\DataLensDashboardWidgetConfiguration;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\ModelInfo\ModelFinder;
use Padmission\DataLens\Services\ModelInfo\ModelInfo;
use Padmission\DataLens\Services\ModelInfo\Relations\Relation as RelationInfo;
use Padmission\DataLens\Services\ModelInfo\Relations\RelationType;
use Padmission\DataLens\Support\ModelLabelResolver;
use Padmission\DataLens\Support\MorphTargetResolver;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Support\Utils;
use PhpToken;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use Relaticle\CustomFields\Models\Contracts\HasCustomFields;
use Throwable;

class ModelService
{
    private const string DISCOVERY_CACHE = 'data-lens.model-discovery';

    /** @var array<string, bool> */
    private static array $dataLensModelMemo = [];

    /** @var array<string, bool> */
    private static array $relationMethodMemo = [];

    // A report built on these, or on the configured report models, would list other users' reports, so no config can allow them.
    private const array PACKAGE_MODELS = [
        CustomReport::class,
        CustomReportRevision::class,
        CustomReportSchedule::class,
        CustomReportScheduleHistory::class,
        CustomReportScheduleRecipient::class,
        CustomReportSummary::class,
        CustomReportUser::class,
        DataLensDashboardWidgetConfiguration::class,
        DataLensExport::class,
    ];

    public static function getAllModels(): array
    {
        return self::discoveredModels()
            ->filter(fn (string $modelClass): bool => self::passesModelFilters($modelClass))
            ->mapWithKeys(function (string $modelClass): array {
                $displayName = ModelLabelResolver::singular($modelClass);

                return [$modelClass => $displayName];
            })
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->toArray();
    }

    public static function isModelAllowed(string $modelClass): bool
    {
        return self::passesModelFilters($modelClass)
            && self::discoveredModels()->contains($modelClass);
    }

    /**
     * Scoped so a queued job or an Octane request rescans; keyed by directories so a changed list does too.
     *
     * @return Collection<int, class-string<Model>>
     */
    private static function discoveredModels(): Collection
    {
        $directories = Utils::getModelDirectories();

        app()->scopedIf(self::DISCOVERY_CACHE, fn (): ArrayObject => new ArrayObject);

        /** @var ArrayObject<string, Collection<int, class-string<Model>>> $cache */
        $cache = app(self::DISCOVERY_CACHE);

        return $cache[base_path() . '|' . implode('|', $directories)] ??= self::scanModelDirectories($directories);
    }

    /**
     * @param  array<int, string>  $directories
     * @return Collection<int, class-string<Model>>
     */
    private static function scanModelDirectories(array $directories): Collection
    {
        $allModels = collect();

        foreach ($directories as $directory) {
            $directoryPath = str_starts_with((string) $directory, base_path())
                ? $directory
                : base_path($directory);

            if (File::isDirectory($directoryPath) === false) {
                continue;
            }

            $allModels = $allModels->merge(ModelFinder::all($directoryPath, base_path(), ''));
        }

        return $allModels->unique()->values();
    }

    private static function passesModelFilters(string $modelClass): bool
    {
        if (self::isDataLensModel($modelClass)) {
            return false;
        }

        $plugin = DataLensPlugin::get();

        if ($plugin->hasModelsAllowlist() && ! in_array($modelClass, $plugin->getIncludedModels())) {
            return false;
        }

        return ! in_array($modelClass, $plugin->getExcludedModels());
    }

    public static function isModelExcluded(string $modelClass): bool
    {
        if (self::isDataLensModel($modelClass)) {
            return true;
        }

        return in_array($modelClass, DataLensPlugin::get()->getExcludedModels(), true);
    }

    public static function isFieldAllowed(Model | string $model, string $field): bool
    {
        $modelClass = is_string($model) ? $model : $model::class;

        if (self::isModelExcluded($modelClass)) {
            return false;
        }

        $trimmedField = trim($field);

        if (preg_match('/^(.+)\.(custom_fields(?:::|__).*)$/s', $trimmedField, $customField) === 1) {
            $relatedClass = self::isRelationshipAllowed($modelClass, $customField[1])
                ? self::getClassFromRelationship($modelClass, $customField[1])
                : null;

            return $relatedClass !== null && self::isFieldAllowed($relatedClass, $customField[2]);
        }

        if ($trimmedField === '' || self::isVirtualColumn($trimmedField) || self::isCustomField($trimmedField)) {
            return $trimmedField !== '';
        }

        // Handle table-qualified or relationship-qualified paths (e.g., users.password, orders.users.PASSWORD).
        if (str_contains($trimmedField, '.')) {
            $prefix = Str::beforeLast($trimmedField, '.');
            $leaf = Str::afterLast($trimmedField, '.');

            if ($leaf === '') {
                return false;
            }

            // Pivot columns (e.g. pivot.hours_worked) reference the pivot table of an already-validated relation.
            if (strtolower($prefix) === 'pivot') {
                return self::isFieldAllowed($modelClass, $leaf);
            }

            // If prefix matches this model's own table name (case-insensitively), check the leaf directly.
            if (class_exists($modelClass) && is_subclass_of($modelClass, Model::class)) {
                $ownTable = (new $modelClass)->getTable();
                if (strtolower($prefix) === strtolower($ownTable)) {
                    return self::isFieldAllowed($modelClass, $leaf);
                }
            }

            if (! self::isRelationshipAllowed($modelClass, $prefix)) {
                return false;
            }

            $relatedClass = self::getClassFromRelationship($modelClass, $prefix);
            if ($relatedClass === null) {
                return false;
            }

            return self::isFieldAllowed($relatedClass, $leaf);
        }

        // For JSON paths (e.g., meta->secret), evaluate the underlying column name too.
        $normalizedField = strtolower(Str::before($trimmedField, '->'));

        $plugin = DataLensPlugin::get();
        $includedColumns = $plugin->getIncludedColumns();

        $allExclusions = array_map(strtolower(...), $plugin->getExcludedColumnsForModel($modelClass));

        if (in_array($normalizedField, $allExclusions, true)) {
            return false;
        }

        $hasModelAllowlist = $plugin->hasModelColumnsAllowlist($modelClass);
        $hasGlobalAllowlist = $plugin->hasGlobalColumnsAllowlist();

        if ($hasModelAllowlist) {
            $allowedModelCols = array_map(strtolower(...), $includedColumns['models'][$modelClass] ?? []);

            return in_array($normalizedField, $allowedModelCols, true);
        }

        if ($hasGlobalAllowlist) {
            $allowedGlobalCols = array_map(strtolower(...), $includedColumns['global']);

            return in_array($normalizedField, $allowedGlobalCols, true);
        }

        return true;
    }

    public static function isRelationMethod(string $modelClass, string $name): bool
    {
        if ($name === '' || ! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            return false;
        }

        $memoKey = $modelClass . '::' . $name;
        $memo = self::$relationMethodMemo[$memoKey] ?? null;

        if ($memo === true) {
            return true;
        }

        // resolveRelationUsing() can register a relation after a rejected lookup.
        if ((new $modelClass)->relationResolver($modelClass, $name) !== null) {
            return self::$relationMethodMemo[$memoKey] = true;
        }

        if ($memo === false) {
            return false;
        }

        if (! method_exists($modelClass, $name)) {
            return self::$relationMethodMemo[$memoKey] = false;
        }

        try {
            $reflection = new ReflectionClass($modelClass);
            $method = $reflection->getMethod($name);
        } catch (Throwable) {
            return self::$relationMethodMemo[$memoKey] = false;
        }

        // Only the declared spelling: PHP would resolve `Country` to country(), which slips
        // past case-sensitive exclusion lists and splits cache and eager-load keys.
        if ($method->getName() !== $name || ! $method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
            return self::$relationMethodMemo[$memoKey] = false;
        }

        // Never invoke Eloquent/framework methods (delete, save, push, touch, forceDelete, etc.).
        // Note: PHP names anonymous subclasses `<ParentClass>@anonymous...`, so skip the prefix check for anonymous classes.
        $declaringClass = $method->getDeclaringClass();
        if (! $declaringClass->isAnonymous() && str_starts_with($declaringClass->getName(), 'Illuminate\\')) {
            return self::$relationMethodMemo[$memoKey] = false;
        }

        $returnType = $method->getReturnType();

        if ($returnType instanceof ReflectionNamedType) {
            return self::$relationMethodMemo[$memoKey] = is_a($returnType->getName(), Relation::class, true);
        }

        if ($returnType instanceof ReflectionUnionType) {
            foreach ($returnType->getTypes() as $type) {
                if ($type instanceof ReflectionNamedType && is_a($type->getName(), Relation::class, true)) {
                    return self::$relationMethodMemo[$memoKey] = true;
                }
            }

            return self::$relationMethodMemo[$memoKey] = false;
        }

        // Untyped model method: allow only when its body visibly builds an Eloquent Relation
        // (or delegates directly to another relation method on the same model).
        // Rejected while its own body is checked, so methods that delegate to each other end the cycle as false.
        self::$relationMethodMemo[$memoKey] = false;

        return self::$relationMethodMemo[$memoKey] = self::methodBodyReturnsEloquentRelation($modelClass, $method);
    }

    private static function methodBodyReturnsEloquentRelation(string $modelClass, ReflectionMethod $method): bool
    {
        $fileName = $method->getFileName();
        $startLine = $method->getStartLine();
        $endLine = $method->getEndLine();

        if (! is_string($fileName) || $startLine === false || $endLine === false || ! is_file($fileName)) {
            return false;
        }

        $lines = file($fileName);
        if (! is_array($lines)) {
            return false;
        }

        $body = self::executableCode(implode('', array_slice($lines, $startLine - 1, $endLine - $startLine + 1)));

        // A return statement must end after the relation call and its query constraints, so a
        // wrapper such as `return $this->items()->delete();` is never invoked as a relation.
        $arguments = '(?(DEFINE)(?<arguments>\((?:[^()]++|(?&arguments))*\)))';
        $constraints = '(?:\s*->\s*(?:where\w*|orWhere\w*|orderBy\w*|latest\w*|oldest\w*|ofMany|one|withDefault|withPivot\w*|withTimestamps|withTrashed|onlyTrashed|without\w*|with|with(?:Count|Sum|Avg|Min|Max|Exists|Aggregate)|select\w*|addSelect|from|fromSub|fromRaw|join|joinSub|joinWhere|leftJoin\w*|rightJoin\w*|crossJoin\w*|groupBy\w*|having\w*|orHaving\w*|distinct|limit|take|skip|offset|using|as|has|orHas|doesntHave|orDoesntHave|chaperone|inverse)\s*(?&arguments))*\s*;';
        $builders = 'hasOne|hasMany|belongsTo|belongsToMany|morphTo|morphOne|morphMany|morphToMany|morphedByMany|hasOneThrough|hasManyThrough|hasManyDeep|hasOneDeep|belongsToThrough|hasManyJson|belongsToJson';

        $returnCount = preg_match_all('/\breturn\b/i', $body);
        $builtCount = preg_match_all('/' . $arguments . '\breturn\s+\$this\s*->\s*(?:' . $builders . ')\s*(?&arguments)' . $constraints . '/i', $body);
        $delegatedCount = preg_match_all('/' . $arguments . '\breturn\s+\$this\s*->\s*(?<method>[a-zA-Z_][a-zA-Z0-9_]*)\s*\(\s*\)' . $constraints . '/', $body, $delegations);

        if ($returnCount === 0 || $builtCount + $delegatedCount !== $returnCount) {
            return false;
        }

        foreach ($delegations['method'] ?? [] as $delegated) {
            if (! self::isRelationMethod($modelClass, $delegated)) {
                return false;
            }
        }

        return true;
    }

    private static function executableCode(string $source): string
    {
        $code = '';

        foreach (PhpToken::tokenize('<?php ' . $source) as $token) {
            $code .= match (true) {
                $token->is(T_OPEN_TAG) => '',
                $token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE]) => ' ',
                $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) => "''",
                default => $token->text,
            };
        }

        return $code;
    }

    public static function resolveRelation(Model | string $model, string $name, bool $useProvidedInstance = false): ?Relation
    {
        $modelClass = is_string($model) ? $model : $model::class;

        if (! self::isRelationMethod($modelClass, $name)) {
            return null;
        }

        try {
            if ($useProvidedInstance && $model instanceof Model) {
                $relation = $model->{$name}();

                return $relation instanceof Relation ? $relation : null;
            }

            // Use the provided unsaved template instance when present (preserves
            // runtime properties on anonymous/test models), but never invoke
            // metadata lookups on a persisted DB record.
            $target = ($model instanceof Model && ! $model->exists) ? $model : new $modelClass;
            $relation = Relation::noConstraints(fn (): mixed => $target->{$name}());

            return $relation instanceof Relation ? $relation : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, mixed>  $haystack
     */
    private static function inArrayIgnoringCase(string $needle, array $haystack): bool
    {
        $needle = strtolower($needle);

        foreach ($haystack as $item) {
            if (is_string($item) && strtolower($item) === $needle) {
                return true;
            }
        }

        return false;
    }

    public static function isRelationshipAllowed(Model | string $model, string $relationship): bool
    {
        $modelClass = is_string($model) ? $model : $model::class;

        if ($relationship === '' || self::isModelExcluded($modelClass)) {
            return false;
        }

        $plugin = DataLensPlugin::get();
        $includedRelationships = $plugin->getIncludedRelationships();
        $excludedRelationships = $plugin->getExcludedRelationships();
        $hasRelationshipsAllowlist = $plugin->hasRelationshipsAllowlist();

        $currentModel = new $modelClass;
        $segments = RelationshipPathSegment::decodedPath($relationship);

        if ($segments === []) {
            return false;
        }

        foreach ($segments as [$part, $morphTarget]) {
            if (! self::isValidRelationshipPart($part)) {
                return false;
            }

            // Configured lists are compared without case; resolveRelation() below accepts only
            // the declared spelling of a relation method.
            if ($hasRelationshipsAllowlist && ! self::inArrayIgnoringCase($part, $includedRelationships)) {
                return false;
            }

            if (self::inArrayIgnoringCase($part, $excludedRelationships)) {
                return false;
            }

            $relation = self::resolveRelation($currentModel, $part);

            if (! $relation instanceof Relation) {
                return false;
            }

            if ($relation instanceof MorphTo) {
                if (! MorphTargetResolver::isAllowedTarget($currentModel::class, $part, $morphTarget)) {
                    return false;
                }

                $currentModel = app($morphTarget);
            } else {
                $currentModel = $relation->getRelated();
            }

            if (self::isModelExcluded($currentModel::class)) {
                return false;
            }
        }

        return true;
    }

    public static function isToOnePath(Model | string $model, string $relationship): bool
    {
        $walk = self::walkRelationPath(self::ensureModelInstance($model), $relationship, skipCollectionIndexes: false);

        if (! $walk['complete'] || $walk['refused'] || $walk['steps'] === []) {
            return false;
        }

        foreach ($walk['steps'] as [$relation]) {
            // MorphTo is a BelongsTo.
            if (! $relation instanceof BelongsTo
                && ! $relation instanceof HasOne
                && ! $relation instanceof MorphOne
                && ! $relation instanceof HasOneThrough) {
                return false;
            }
        }

        return true;
    }

    public static function isDataLensModel(string $modelClass): bool
    {
        $configured = [
            DataLens::customReportModel(),
            DataLens::customReportUserModel(),
            DataLens::customReportScheduleModel(),
            DataLens::customReportScheduleRecipientModel(),
            DataLens::customReportScheduleHistoryModel(),
            DataLens::customReportSummaryModel(),
        ];

        // The key holds every input, so a process-wide memo cannot go stale when a host swaps a model.
        return self::$dataLensModelMemo[$modelClass . '|' . implode('|', $configured)] ??= self::extendsAny($modelClass, [...self::PACKAGE_MODELS, ...$configured]);
    }

    /**
     * @param  array<int, class-string>  $classes
     */
    private static function extendsAny(string $modelClass, array $classes): bool
    {
        foreach ($classes as $class) {
            if (is_a($modelClass, $class, true)) {
                return true;
            }
        }

        return false;
    }

    public static function getClassFromRelationship(Model | string $model, string $relationship): ?string
    {
        return self::withRelationshipCache(
            CacheManager::TYPE_RELATIONSHIP_CLASS,
            $model,
            $relationship,
            function (Model $resolvedModel) use ($relationship): ?string {
                $result = self::traverseRelationshipPath($resolvedModel, $relationship);

                return $result instanceof Model ? $result::class : null;
            }
        );
    }

    public static function getRelationshipType(Model | string $model, string $relationship): ?string
    {
        return self::withRelationshipCache(
            CacheManager::TYPE_RELATIONSHIP_TYPE,
            $model,
            $relationship,
            function (Model $resolvedModel) use ($relationship): ?string {
                $result = self::getLastRelationFromPath($resolvedModel, $relationship);

                return $result instanceof Relation ? RelationType::of($result) : null;
            }
        );
    }

    public static function getRelationships(Model | string $model, ?string $type = 'singular'): array
    {
        $modelClass = is_string($model) ? $model : $model::class;
        // Relationships are class-reflection metadata, not schema, so they never
        // vary by connection. They do vary by panel data-access config.
        $cacheKey = self::getPanelCacheKeyPrefix() . ':' . str_replace('\\', '_', $modelClass) . ':' . $type;

        $cachedRelationships = CacheManager::get(CacheManager::TYPE_MODEL_RELATIONSHIPS, $cacheKey);
        if ($cachedRelationships !== null) {
            return $cachedRelationships;
        }

        $plugin = DataLensPlugin::get();
        $includedRelationships = $plugin->getIncludedRelationships();
        $excludedRelationships = $plugin->getExcludedRelationships();
        $hasRelationshipsAllowlist = $plugin->hasRelationshipsAllowlist();
        $eligibleRelationships = config('data-lens.eligible_relationships', []);

        $singularTypes = [
            BelongsTo::class,
            HasOne::class,
            HasOneThrough::class,
            MorphOne::class,
            MorphTo::class,
        ];

        $pluralTypes = [
            HasMany::class,
            HasManyThrough::class,
            BelongsToMany::class,
            MorphMany::class,
            MorphToMany::class,
        ];

        $filteredEligibleRelationships = $eligibleRelationships;
        if ($type === 'singular') {
            $filteredEligibleRelationships = array_intersect($eligibleRelationships, $singularTypes);
        } elseif ($type === 'plural') {
            $filteredEligibleRelationships = array_intersect($eligibleRelationships, $pluralTypes);
        }

        $modelInfo = ModelInfo::forModel($modelClass);

        $relationships = $modelInfo->relations
            ->filter(function (RelationInfo $relationInfo) use ($filteredEligibleRelationships, $hasRelationshipsAllowlist, $includedRelationships, $excludedRelationships, $modelClass): bool {
                $name = $relationInfo->name;

                if (self::isModelExcluded($relationInfo->related)) {
                    return false;
                }

                // Check if relationship type is eligible
                if (! in_array($relationInfo->type, $filteredEligibleRelationships)) {
                    return false;
                }

                // MorphTo relations require explicit host-model declaration
                // via the HasDataLensMorphTargets trait. Without declared
                // targets we cannot enumerate the concrete branches, so
                // the relation stays hidden.
                if ($relationInfo->type === MorphTo::class
                    && ! MorphTargetResolver::isSupported($modelClass, $name)) {
                    return false;
                }

                // Apply inclusion filter first (if an allowlist was configured)
                if ($hasRelationshipsAllowlist && ! self::inArrayIgnoringCase($name, $includedRelationships)) {
                    return false;
                }

                // Apply exclusion filter
                return ! self::inArrayIgnoringCase($name, $excludedRelationships);
            })
            ->sortBy('name')
            ->mapWithKeys(fn ($relationInfo): array => [$relationInfo->name => self::createLabelFromRelationship($relationInfo->name)])
            ->toArray();

        CacheManager::put(CacheManager::TYPE_MODEL_RELATIONSHIPS, $cacheKey, $relationships);

        return $relationships;
    }

    /**
     * True when reading this plain field off a record would run a model method rather than
     * read an attribute: Eloquent's getAttribute() falls back to `$model->{$field}()` for a
     * relation or any public zero-argument method, which can dump a related model (with its
     * hidden columns) or trigger a side effect. Real schema columns, accessors and casts are
     * read as attributes and stay allowed.
     */
    public static function fieldInvokesModelMethod(Model | string $model, string $field): bool
    {
        $field = trim($field);

        if ($field === '' || $field === '*' || str_contains($field, '.') || str_contains($field, '->')
            || self::isCustomField($field) || self::isVirtualColumn($field)) {
            return false;
        }

        $modelClass = is_string($model) ? $model : $model::class;

        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            return false;
        }

        $instance = is_string($model) ? new $modelClass : $model;

        // A relation registered with resolveRelationUsing() has no declared method, but
        // getAttribute() still resolves and loads it.
        $isDynamicRelation = $instance->relationResolver($modelClass, $field) !== null;

        if (! $isDynamicRelation && ! method_exists($modelClass, $field)) {
            return false;
        }

        if ($instance->hasGetMutator($field) || $instance->hasAttributeMutator($field) || $instance->hasCast($field)) {
            return false;
        }

        // The schema decides whether getAttribute() reads a column; the allowlist only decides access.
        // Exact spelling: getAttribute() matches the key case-sensitively, then falls back to the method.
        return ! self::isStoredColumn($instance, $field);
    }

    public static function isStoredColumn(Model $model, string $field): bool
    {
        $connection = DataLens::resolvedConnectionName($model);
        $columns = CacheManager::remember(
            CacheManager::TYPE_MODEL_FIELDS,
            'schema-columns:' . $connection . ':' . $model->getTable(),
            fn (): array => Schema::connection($connection)->getColumnListing($model->getTable()),
        );

        return in_array($field, $columns, true);
    }

    public static function getModelFields(Model | string $model): array
    {
        $cacheKey = self::cacheKeyForModel($model);

        return CacheManager::remember(CacheManager::TYPE_MODEL_FIELDS, $cacheKey, fn (): array => self::computeModelFields($model));
    }

    private static function computeModelFields(Model | string $model): array
    {
        $modelClass = is_string($model) ? $model : $model::class;
        /** @var Model $modelInstance */
        $modelInstance = is_string($model) ? app($model) : $model;
        $table = $modelInstance->getTable();
        $schema = Schema::connection(DataLens::resolveConnectionFor($modelInstance));
        $columns = $schema->getColumnListing($table);
        $fields = [];

        $plugin = DataLensPlugin::get();
        $includedColumns = $plugin->getIncludedColumns();

        // Get inclusion configuration
        $globalInclusions = $includedColumns['global'];
        $modelSpecificInclusions = $includedColumns['models'][$modelClass] ?? [];

        $allExclusions = $plugin->getExcludedColumnsForModel($modelClass);

        // Allowlist mode is derived from the originally configured base config so
        // that plugin-level exclusions cannot silently disable the allowlist by
        // emptying the merged list.
        $hasGlobalAllowlist = $plugin->hasGlobalColumnsAllowlist();
        $hasModelAllowlist = $plugin->hasModelColumnsAllowlist($modelClass);

        foreach ($columns as $column) {
            if ($hasGlobalAllowlist || $hasModelAllowlist) {
                // Model-specific allowlist (if originally configured) takes precedence over the global allowlist.
                if ($hasModelAllowlist) {
                    if (! in_array($column, $modelSpecificInclusions, true)) {
                        continue;
                    }
                } elseif ($hasGlobalAllowlist && ! in_array($column, $globalInclusions, true)) {
                    continue;
                }
            }

            // Apply exclusion filter
            if (in_array($column, $allExclusions, true)) {
                continue;
            }

            $label = self::createLabelFromColumn($column);
            $fields[$column] = $label;
        }

        if (Utils::integrationCustomFieldsEnabled() &&
            interface_exists(HasCustomFields::class) &&
            $modelInstance instanceof HasCustomFields) {
            $customFields = self::computeCustomFields($modelInstance);
            $fields = array_merge($fields, $customFields);
        }

        if (is_subclass_of($modelClass, HasDataLensVirtualColumns::class)) {
            $virtualColumns = self::computeVirtualColumns($modelClass);
            $fields = array_merge($fields, $virtualColumns);
        }

        // Append synthetic {morph}_type fields for any declared MorphTo relations
        $fields = array_merge($fields, MorphTargetResolver::syntheticFieldLabels($modelClass));

        return $fields;
    }

    /**
     * @return array<string, VirtualColumnDefinition>
     */
    public static function getVirtualColumnDefinitions(string $modelClass): array
    {
        if (! is_subclass_of($modelClass, HasDataLensVirtualColumns::class)) {
            return [];
        }

        return $modelClass::dataLensVirtualColumns();
    }

    public static function isVirtualColumn(string $fieldName): bool
    {
        return str_starts_with($fieldName, 'virtual::');
    }

    /**
     * Build a cache-key prefix that scopes per-panel results so panels with
     * different data access configuration do not share cached metadata.
     *
     * In CLI/queue contexts there is no current panel; fall back to the
     * resolved default panel so the cache key lines up with the plugin
     * instance that DataLensPlugin::get() actually returns.
     */
    public static function getPanelCacheKeyPrefix(): string
    {
        try {
            $panel = filament()->getCurrentPanel() ?? filament()->getDefaultPanel();

            return $panel?->getId() ?? 'default';
        } catch (Throwable $e) {
            report($e);

            return 'default';
        }
    }

    public static function getVirtualColumnKey(string $fieldName): string
    {
        return str_replace('virtual::', '', $fieldName);
    }

    private static function computeVirtualColumns(string $modelClass): array
    {
        $definitions = $modelClass::dataLensVirtualColumns();
        $fields = [];

        foreach ($definitions as $key => $definition) {
            $label = $definition->getLabel();
            $fields['virtual::' . $key] = $label !== '' ? $label : self::createLabelFromColumn($key);
        }

        return $fields;
    }

    private static function computeCustomFields(Model $model): array
    {
        $customFields = $model->customFields()->get();
        $fields = [];

        foreach ($customFields as $customField) {
            $fields['custom_fields::' . $customField->code] = $customField->name;
        }

        return $fields;
    }

    public static function isCustomField(string $fieldName): bool
    {
        // Handle both canonical '::' format and display '__' format for backward compatibility
        // Storage uses '::', but Filament display uses '__' to avoid sort delimiter conflicts
        if (str($fieldName)->startsWith('custom_fields::') || str($fieldName)->startsWith('custom_fields__')) {
            return true;
        }

        return str_contains($fieldName, '.custom_fields::') || str_contains($fieldName, '.custom_fields__');
    }

    public static function normalizeCustomFieldName(string $fieldName): string
    {
        // Convert display format '__' back to canonical storage format '::'
        return str_replace('custom_fields__', 'custom_fields::', $fieldName);
    }

    public static function getCustomField(Model $model, string $fieldName): mixed
    {
        // Normalize field name to handle both '::' and '__' formats
        $normalizedName = self::normalizeCustomFieldName($fieldName);

        $fieldCode = str($normalizedName)
            ->after('custom_fields::')
            ->toString();

        return $model->customFields()
            ->where('code', $fieldCode)
            ->first();
    }

    /**
     * Every custom field row sharing $fieldName's code for the model's entity
     * type. Form versioning can clone a field's code
     * across sibling rows with different ids, so value resolution must read
     * every id here rather than pinning to the single row getCustomField()
     * returns.
     *
     * @return array<int, int>
     */
    public static function getCustomFieldIds(Model $model, string $fieldName): array
    {
        if (! $model instanceof HasCustomFields) {
            return [];
        }

        $normalizedName = self::normalizeCustomFieldName($fieldName);

        $fieldCode = str($normalizedName)
            ->after('custom_fields::')
            ->toString();

        $query = $model->customFields()->where('code', $fieldCode);

        return $query->pluck($query->getModel()->getKeyName())->all();
    }

    public static function isThroughRelationship(Model | string $model, string $relationship): bool
    {
        $type = self::getRelationshipType($model, $relationship);

        return $type === HasOneThrough::class || $type === HasManyThrough::class;
    }

    public static function getThroughRelationshipMetadata(Model | string $model, string $relationshipName): ?array
    {
        try {
            $relation = self::resolveRelation($model, $relationshipName);

            if ($relation instanceof HasOneThrough || $relation instanceof HasManyThrough) {
                return [
                    'type' => $relation instanceof HasOneThrough ? 'HasOneThrough' : 'HasManyThrough',
                    'through_model' => $relation->getParent()::class,
                    'far_model' => $relation->getRelated()::class,
                    'local_key' => $relation->getLocalKeyName(),
                    'first_key' => $relation->getFirstKeyName(),
                    'second_key' => $relation->getSecondLocalKeyName(),
                    'far_key' => $relation->getForeignKeyName(),
                ];
            }

            return null;
        } catch (Exception $e) {
            Log::warning('Error getting through relationship metadata: ' . $e->getMessage(), [
                'model' => is_string($model) ? $model : $model::class,
                'relationship' => $relationshipName,
            ]);

            return null;
        }
    }

    public static function createLabelFromColumn(?string $column = null): string
    {
        if ($column === null) {
            return '';
        }

        if (self::isVirtualColumn($column)) {
            $column = self::getVirtualColumnKey($column);
        } elseif (self::isCustomField($column)) {
            // Normalize to canonical '::' format first, then extract code
            $normalizedColumn = self::normalizeCustomFieldName($column);
            $column = str($normalizedColumn)
                ->after('custom_fields::')
                ->toString();
        }

        return Str::title(str_replace(['_', '.'], ' ', $column));
    }

    public static function createLabelFromRelationship(string $relationship): string
    {
        return Str::title(str_replace(['_', '.'], ' ', Str::snake($relationship)));
    }

    private static function ensureModelInstance(Model | string $model): Model
    {
        if ($model instanceof Model && ! $model->exists) {
            return $model;
        }

        $modelClass = is_string($model) ? $model : $model::class;

        return new $modelClass;
    }

    private static function buildCacheKey(Model | string $model, string $relationship): string
    {
        $modelClass = is_string($model) ? $model : $model::class;

        return $modelClass . '|' . $relationship;
    }

    private static function isValidRelationshipPart(string $part): bool
    {
        return $part !== '' && $part !== '0';
    }

    /**
     * data_get() steps through these into a related collection, so a guard must too.
     */
    private static function isCollectionIndex(string $part): bool
    {
        return ctype_digit($part) || in_array($part, ['*', '{first}', '{last}'], true);
    }

    private static function withRelationshipCache(string $cacheType, Model | string $model, string $relationship, callable $resolver): mixed
    {
        $cacheKey = self::buildCacheKey($model, $relationship);

        $cachedResult = CacheManager::get($cacheType, $cacheKey);
        if ($cachedResult !== null) {
            return $cachedResult;
        }

        try {
            $modelInstance = self::ensureModelInstance($model);
            $result = $resolver($modelInstance);

            CacheManager::put($cacheType, $cacheKey, $result);

            return $result;
        } catch (Exception $e) {
            self::logRelationshipError('resolving relationship', $model, $relationship, $e);
            CacheManager::put($cacheType, $cacheKey, null);

            return null;
        }
    }

    public static function reachesDataLensModel(Model | string $model, string $relationship): bool
    {
        return self::walkRelationPath(self::ensureModelInstance($model), $relationship, skipCollectionIndexes: true)['refused'];
    }

    public static function fieldReachesDataLensModel(Model | string $model, string $field, ?string $relationship = null): bool
    {
        $fieldPath = str_contains($field, '.') ? str($field)->beforeLast('.')->toString() : null;

        $path = match (true) {
            filled($relationship) && $fieldPath !== null => $relationship . '.' . $fieldPath,
            filled($relationship) => $relationship,
            default => $fieldPath,
        };

        return $path !== null && self::reachesDataLensModel($model, $path);
    }

    /**
     * True when the field's path crosses a morphTo with no named target, so the model it reaches depends on each record.
     */
    public static function fieldCrossesUntargetedMorph(Model | string $model, string $field): bool
    {
        if (! str_contains($field, '.')) {
            return false;
        }

        $walk = self::walkRelationPath(self::ensureModelInstance($model), str($field)->beforeLast('.')->toString(), skipCollectionIndexes: true);

        foreach ($walk['steps'] as [$relation, $morphTarget]) {
            if ($relation instanceof MorphTo && $morphTarget === null) {
                return true;
            }
        }

        return false;
    }

    public static function recordPathReachesDataLensModel(Model $record, string $field): bool
    {
        $segments = explode('.', $field);
        array_pop($segments);

        foreach (array_keys($segments) as $index) {
            if (self::holdsDataLensModel(data_get($record, implode('.', array_slice($segments, 0, $index + 1))))) {
                return true;
            }
        }

        return false;
    }

    public static function holdsDataLensModel(mixed $value): bool
    {
        if ($value instanceof Model) {
            return self::isDataLensModel($value::class);
        }

        if (is_iterable($value)) {
            foreach ($value as $item) {
                if (self::holdsDataLensModel($item)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function relatedModelOf(Model $currentModel, string $relationName, Relation $relation, ?string $morphTarget): ?Model
    {
        if ($relation instanceof MorphTo) {
            if ($morphTarget === null) {
                return $relation->getRelated();
            }

            if (! MorphTargetResolver::isAllowedTarget($currentModel::class, $relationName, $morphTarget)) {
                return null;
            }

            return app($morphTarget);
        }

        return $relation->getRelated();
    }

    private static function traverseRelationshipPath(Model $model, string $relationship): ?Model
    {
        $walk = self::walkRelationPath($model, $relationship, skipCollectionIndexes: false);

        if (! $walk['complete'] || $walk['refused']) {
            return null;
        }

        return $walk['steps'] === [] ? $model : end($walk['steps'])[2];
    }

    private static function getLastRelationFromPath(Model $model, string $relationship): ?Relation
    {
        $walk = self::walkRelationPath($model, $relationship, skipCollectionIndexes: false);

        if (! $walk['complete'] || $walk['refused'] || $walk['steps'] === []) {
            return null;
        }

        return end($walk['steps'])[0];
    }

    /**
     * The one place that walks a relationship path and decides whether it reaches a Data Lens
     * model. Steps stop at the first segment that is not a relation; a refused path stops there.
     *
     * @return array{steps: list<array{0: Relation, 1: ?string, 2: Model}>, complete: bool, refused: bool}
     */
    private static function walkRelationPath(Model $model, string $path, bool $skipCollectionIndexes): array
    {
        $steps = [];
        $currentModel = self::ensureModelInstance($model);

        foreach (RelationshipPathSegment::decodedPath($path) as [$part, $morphTarget]) {
            if (! self::isValidRelationshipPart($part) || ($skipCollectionIndexes && self::isCollectionIndex($part))) {
                continue;
            }

            $relation = self::resolveRelation($currentModel, $part);

            if (! $relation instanceof Relation) {
                return ['steps' => $steps, 'complete' => false, 'refused' => false];
            }

            if ($relation instanceof MorphTo && $morphTarget !== null && self::isDataLensModel($morphTarget)) {
                return ['steps' => $steps, 'complete' => false, 'refused' => true];
            }

            $nextModel = self::relatedModelOf($currentModel, $part, $relation, $morphTarget);

            if (! $nextModel instanceof Model) {
                return ['steps' => $steps, 'complete' => false, 'refused' => false];
            }

            $currentModel = $nextModel;
            $steps[] = [$relation, $morphTarget, $currentModel];

            if (self::isDataLensModel($currentModel::class)) {
                return ['steps' => $steps, 'complete' => false, 'refused' => true];
            }
        }

        return ['steps' => $steps, 'complete' => true, 'refused' => false];
    }

    private static function logRelationshipError(string $operation, Model | string $model, string $relationship, Exception $e): void
    {
        Log::warning("Error {$operation}: {$e->getMessage()}", [
            'model' => is_string($model) ? $model : $model::class,
            'relationship' => $relationship,
            'exception' => $e,
        ]);
    }

    private static function cacheKeyForModel(Model | string $model): string
    {
        $modelClass = is_string($model) ? $model : $model::class;
        $modelInstance = is_string($model) ? app($model) : $model;
        $connection = DataLens::resolvedConnectionName($modelInstance);

        return self::getPanelCacheKeyPrefix() . ':' . $connection . ':' . str_replace('\\', '_', $modelClass);
    }
}
