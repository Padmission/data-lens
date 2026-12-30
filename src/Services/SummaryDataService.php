<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use BackedEnum;
use Carbon\Carbon;
use DateTimeInterface;
use Error;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Columns\Table\TableColumnConfigurator;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Support\CustomFieldTenantConstraint;
use Padmission\DataLens\Support\FallbackColumnNaming;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Support\TenantColumnInspector;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Relaticle\CustomFields\Services\ValueResolver\LookupMultiValueResolver;
use Relaticle\CustomFields\Services\ValueResolver\LookupSingleValueResolver;
use Throwable;
use UnitEnum;

class SummaryDataService
{
    /**
     * Sibling custom field rows sharing a code, keyed by model class + code +
     * tenant. Instance-scoped (this service is a container singleton, fresh
     * per request/test) rather than static, so it needs no explicit clear.
     *
     * @var array<string, Collection<int|string, Model>>
     */
    private array $siblingCustomFieldsCache = [];

    /**
     * A path through an untargeted morphTo reaches whatever each record points at, so only other paths are cached.
     *
     * @var array<string, bool>
     */
    private array $reachesDataLensModelCache = [];

    /** @var array<string, bool> */
    private array $reachesDependsOnRecordCache = [];

    // Cleared at the start of every run, so an exclusion changed between runs applies on the next one.
    /** @var array<string, bool> */
    private array $guardMemo = [];

    // Selected by the report itself, so the model's own column lists say nothing about them.
    /** @var array<int, string> */
    private array $fallbackNames = [];

    public function __construct(
        private readonly ReportDataService $reportDataService,
        private readonly EnumService $enumService
    ) {}

    /**
     * Get summary data with intelligent caching
     */
    public function getSummaryData(CustomReportSummary $summary): Collection
    {
        try {
            return $this->resolveSummaryData($summary);
        } catch (InvalidReportDefinition) {
            return collect();
        }
    }

    /**
     * Run the summary against a capped sample, uncached, to prove it hydrates and queries.
     */
    public function testRun(CustomReportSummary $summary, ?int $sampleRows = null): void
    {
        $report = $summary->customReport;

        if (! $report) {
            return;
        }

        $sampleRows ??= max(1, (int) config('data-lens.builder.summary_test_rows', 100));
        $config = $summary->configuration;

        try {
            $this->processWithRegularCollections(
                $this->buildOptimizedQuery($report, $config)->limit($sampleRows),
                $config
            );
        } catch (InvalidReportDefinition) {
            return;
        }
    }

    private function resolveSummaryData(CustomReportSummary $summary): Collection
    {
        if (! $summary->cache_enabled || ! CacheManager::isSummaryDataCacheEnabled()) {
            return $this->generateSummaryDataOptimized($summary);
        }

        $summaryData = $summary->getSummaryData();

        // Built once per read: it compiles the viewer's query, which the lookup and the write share.
        $cacheKey = $this->fingerprintedCacheKey($summary);

        // Check if we can use cached data
        if ($summaryData->shouldUseCache() && ! empty($summary->cached_data)) {
            $readKey = $cacheKey ?? $this->viewerCacheKey($summary);
            $cachedData = $readKey === null ? null : $this->getCachedData($summary, $readKey);
            if ($cachedData instanceof Collection) {
                return $cachedData;
            }
        }

        // Do not overwrite cached summary data with an empty result when the
        // parent report is unavailable (e.g. hidden by a scope or tenantless read).
        if (! $summary->customReport instanceof CustomReport) {
            return collect();
        }

        // Generate fresh data
        $freshData = $this->generateSummaryDataOptimized($summary);

        // Cache the generated data using memory cache with custom TTL
        $this->cacheGeneratedData($summary, $freshData, $summaryData->getCacheTtl(), $cacheKey);

        return $freshData;
    }

    /**
     * Get paginated summary data with sorting and search support
     */
    public function getPaginatedSummaryData(
        CustomReportSummary $summary,
        int $page = 1,
        int $recordsPerPage = 10,
        ?string $sortColumn = null,
        ?string $sortDirection = 'asc',
        ?string $search = null
    ): LengthAwarePaginator {
        // Get all summary data first (this handles caching internally)
        $allData = $this->getSummaryData($summary);

        // Apply search filtering if specified
        if (! in_array($search, [null, '', '0'], true)) {
            $allData = $this->applySearchFiltering($allData, $summary, $search);
        }

        // Apply sorting if specified
        if (! in_array($sortColumn, [null, '', '0'], true)) {
            $allData = $allData->sortBy(
                $sortColumn,
                SORT_REGULAR,
                $sortDirection === 'desc'
            )->values();
        }

        $total = $allData->count();
        $offset = ($page - 1) * $recordsPerPage;
        $items = $allData->slice($offset, $recordsPerPage)->values();

        return new LengthAwarePaginator(
            items: $items,
            total: $total,
            perPage: $recordsPerPage,
            currentPage: $page,
            options: [
                'path' => request()->url(),
                'pageName' => 'page',
            ]
        );
    }

    /**
     * Generate summary data with performance optimizations
     */
    private function generateSummaryDataOptimized(CustomReportSummary $summary): Collection
    {
        $config = $summary->configuration;
        $report = $summary->customReport;

        // Return empty collection if parent report is not accessible (tenant scoping)
        if (! $report) {
            return collect();
        }

        // Get optimized query with eager loading
        $query = $this->buildOptimizedQuery($report, $config);

        // Determine processing strategy based on expected dataset size
        $estimatedCount = $this->estimateResultCount($query);
        $lazyThreshold = max(0, (int) config('data-lens.cache.lazy_collection_threshold', 10000));

        if ($estimatedCount > $lazyThreshold) {
            // Use streaming chunked aggregation for large datasets
            return $this->processWithLazyCollections($query, $config);
        }

        // Use regular collections for smaller datasets
        return $this->processWithRegularCollections($query, $config);
    }

    /**
     * Build optimized query with proper eager loading
     */
    private function buildOptimizedQuery(CustomReport $report, array $config): Builder
    {
        $query = $this->reportDataService->buildQuery($report);
        $this->fallbackNames = FallbackColumnNaming::ownNames($report->columns ?? [], $report->data_model);

        // Identify required relationships for eager loading
        $relationships = $this->identifyRequiredRelationships($config);

        $this->ensureRelationshipsAllowedWithoutTenant($report, $relationships);

        if ($relationships !== []) {
            $query->with($relationships);
        }

        return $query;
    }

    /**
     * When running in tenant-aware mode without a tenant and without a host
     * cross-tenant allowance, refuse summary eager loads that traverse into
     * tenant-owned related models from a global base model.
     *
     * @param  array<int, string>  $relationships
     */
    private function ensureRelationshipsAllowedWithoutTenant(CustomReport $report, array $relationships): void
    {
        if (! TenantResolver::refusesQueryWithoutTenant() || $relationships === []) {
            return;
        }

        $baseModel = $report->data_model;
        if (! is_string($baseModel) || $baseModel === '' || ! class_exists($baseModel)) {
            return;
        }

        foreach ($relationships as $relationship) {
            if ($relationship === 'customFieldValues') {
                continue;
            }

            $relatedClass = ModelService::getClassFromRelationship($baseModel, $relationship);
            if ($relatedClass === null || ! class_exists($relatedClass) || ! is_subclass_of($relatedClass, Model::class)) {
                continue;
            }

            if (TenantColumnInspector::modelHasTenantColumn(app($relatedClass))) {
                TenantResolver::tenantIdForQuery();
            }
        }
    }

    /**
     * Process data using chunked streaming accumulators for memory efficiency
     */
    private function processWithLazyCollections(Builder $query, array $config): Collection
    {
        $this->guardMemo = [];

        $groupColumns = $config['grouping']['columns'] ?? [];
        $aggregations = $config['aggregations'] ?? [];
        $chunkSize = max(1, (int) config('data-lens.cache.chunk_size', 1000));
        $maxGroups = (int) config('data-lens.cache.summary_max_groups', 50000);

        // Initialize streaming group accumulators so memory scales with distinct
        // groups rather than total rows processed.
        $groups = [];

        $query->chunk($chunkSize, function ($records) use (&$groups, $groupColumns, $aggregations, $maxGroups): void {
            foreach ($records as $record) {
                $groupValues = $this->groupValues($record, $groupColumns);
                $groupKey = serialize($groupValues);

                if (! isset($groups[$groupKey])) {
                    if ($maxGroups > 0 && count($groups) >= $maxGroups) {
                        continue;
                    }

                    $groups[$groupKey] = [
                        'group_values' => $groupValues,
                        'count' => 0,
                        'accumulators' => $this->initializeStreamingAccumulators($aggregations),
                    ];
                }

                // Increment record count for this group
                $groups[$groupKey]['count']++;

                // Update streaming accumulators for each non-COUNT aggregation
                foreach ($aggregations as $agg) {
                    $function = $agg['function'];
                    if ($function === AggregateFunction::COUNT->value) {
                        continue;
                    }

                    $value = $this->extractFieldValue($record, $agg['source_column']);
                    $this->updateStreamingAccumulator($groups[$groupKey]['accumulators'][$agg['id']], $function, $value);
                }
            }
        });

        // Build final results from streaming accumulators
        $results = collect();
        foreach ($groups as $groupData) {
            $result = [];

            // Add group column values
            foreach ($groupColumns as $index => $column) {
                $fieldName = is_array($column) ? $column['field_name'] : $column;
                // Normalize to canonical format for backward compatibility with configs using either '::' or '__'
                $fieldName = ModelService::normalizeCustomFieldName((string) $fieldName);
                $safeKey = $this->toSafeKey($fieldName);
                $result[$safeKey] = $groupData['group_values'][$index] ?? 'NULL';
            }

            // Finalize aggregations from accumulators
            foreach ($aggregations as $agg) {
                $aggId = $agg['id'];
                $function = $agg['function'];

                if ($function === AggregateFunction::COUNT->value) {
                    $result[$aggId] = $groupData['count'];
                } else {
                    $result[$aggId] = $this->finalizeStreamingAccumulator($groupData['accumulators'][$aggId], $function);
                }
            }

            $results->push($result);
        }

        return $this->applySorting($results, $config);
    }

    /**
     * @param  array<int, array<string, mixed>>  $aggregations
     * @return array<string, array<string, mixed>>
     */
    private function initializeStreamingAccumulators(array $aggregations): array
    {
        $accumulators = [];

        foreach ($aggregations as $agg) {
            $accumulators[$agg['id']] = match ($agg['function']) {
                AggregateFunction::COUNT->value => [],
                AggregateFunction::COUNT_DISTINCT->value => ['distinct' => []],
                AggregateFunction::MIN->value => ['min' => null],
                AggregateFunction::MAX->value => ['max' => null],
                default => ['sum' => 0, 'numeric_count' => 0],
            };
        }

        return $accumulators;
    }

    /**
     * @param  array<string, mixed>  $accumulator
     */
    private function updateStreamingAccumulator(array &$accumulator, string $function, mixed $value): void
    {
        if ($function === AggregateFunction::COUNT_DISTINCT->value) {
            if ($value !== null && $value !== '') {
                $distinctKey = match (true) {
                    is_bool($value) => $value ? '1' : '0',
                    // Collection::unique() compares loosely, so '1', '01' and '1.0' are one value there.
                    is_numeric($value) => (string) ($value + 0),
                    is_scalar($value) => $value,
                    $value instanceof BackedEnum => (string) $value->value,
                    $value instanceof UnitEnum => $value->name,
                    default => serialize($value),
                };
                $accumulator['distinct'][$distinctKey] = true;
            }

            return;
        }

        if ($function === AggregateFunction::MIN->value) {
            if ($value !== null && $value !== '' && ! is_array($value) && ($accumulator['min'] === null || $value < $accumulator['min'])) {
                $accumulator['min'] = $value;
            }

            return;
        }

        if ($function === AggregateFunction::MAX->value) {
            if ($value !== null && $value !== '' && ! is_array($value) && ($accumulator['max'] === null || $value > $accumulator['max'])) {
                $accumulator['max'] = $value;
            }

            return;
        }

        if (is_numeric($value)) {
            $accumulator['sum'] += $value;
            $accumulator['numeric_count']++;
        }
    }

    /**
     * @param  array<string, mixed>  $accumulator
     */
    private function finalizeStreamingAccumulator(array $accumulator, string $function): mixed
    {
        return match ($function) {
            AggregateFunction::COUNT_DISTINCT->value => count($accumulator['distinct']),
            AggregateFunction::MIN->value => $accumulator['min'],
            AggregateFunction::MAX->value => $accumulator['max'],
            AggregateFunction::AVG->value => $accumulator['numeric_count'] > 0
                ? $accumulator['sum'] / $accumulator['numeric_count']
                : null,
            default => $accumulator['sum'],
        };
    }

    /**
     * Process data using regular collections for smaller datasets
     */
    private function processWithRegularCollections(Builder $query, array $config): Collection
    {
        $this->guardMemo = [];

        $groupColumns = $config['grouping']['columns'] ?? [];
        $aggregations = $config['aggregations'] ?? [];

        // Load all data with relationships
        $data = $query->get();

        // Group data
        $groupValuesByKey = [];

        $grouped = $data->groupBy(function (Model $record) use ($groupColumns, &$groupValuesByKey): string {
            $groupValues = $this->groupValues($record, $groupColumns);
            $groupKey = serialize($groupValues);

            $groupValuesByKey[$groupKey] ??= $groupValues;

            return $groupKey;
        });

        // Calculate aggregations
        $results = $grouped->map(function (Collection | \Illuminate\Database\Eloquent\Collection $group, string $groupKey) use ($groupColumns, $aggregations, $groupValuesByKey): array {
            $result = [];
            $groupValues = $groupValuesByKey[$groupKey];

            // Add group column values
            foreach ($groupColumns as $index => $column) {
                $fieldName = is_array($column) ? $column['field_name'] : $column;
                // Normalize to canonical format for backward compatibility with configs using either '::' or '__'
                $fieldName = ModelService::normalizeCustomFieldName((string) $fieldName);
                $safeKey = $this->toSafeKey($fieldName);
                $result[$safeKey] = $groupValues[$index] ?? 'NULL';
            }

            // Calculate aggregations
            foreach ($aggregations as $agg) {
                $result[$agg['id']] = $this->calculateAggregation($group, $agg);
            }

            return $result;
        });

        return $this->applySorting($results->values(), $config);
    }

    /**
     * @return array<int, string>
     */
    private function groupValues(Model $record, array $groupColumns): array
    {
        $groupValues = [];

        foreach ($groupColumns as $column) {
            $fieldName = is_array($column) ? $column['field_name'] : $column;
            // Normalize to canonical format for backward compatibility with configs using either '::' or '__'
            $fieldName = ModelService::normalizeCustomFieldName((string) $fieldName);
            $groupBy = is_array($column) ? ($column['group_by'] ?? null) : null;

            $value = $this->extractFieldValue($record, $fieldName);

            // Handle enums BEFORE date grouping
            if ($value instanceof UnitEnum) {
                $value = $this->enumService->getEnumLabel($value);
            }

            $groupValues[] = $this->applyDateGrouping($value, $groupBy);
        }

        return $groupValues;
    }

    /**
     * Extract field value from record, handling relationships and custom fields
     */
    private function extractFieldValue($record, string $fieldName)
    {
        if ($record instanceof Model && in_array($fieldName, $this->fallbackNames, true)) {
            return $record->getAttribute($fieldName);
        }

        if ($record instanceof Model && $this->fieldReachesDataLensModel($record, $fieldName)) {
            return null;
        }

        if (! ModelService::isCustomField($fieldName)) {
            if ($record instanceof Model) {
                $value = $this->extractSafeModelPath($record, $fieldName);
            } else {
                $value = data_get($record, $fieldName);
            }

            return ModelService::holdsDataLensModel($value) ? null : $this->withoutExcludedColumns($value);
        }

        return $this->extractCustomFieldValue($record, $fieldName);
    }

    /**
     * A relation-valued field used to render through the model's own JSON, which carries excluded columns.
     */
    private function withoutExcludedColumns(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Model, $value instanceof Collection => json_encode($this->allowedAttributes($value)),
            is_array($value) => $this->allowedAttributes($value),
            default => $value,
        };
    }

    private function allowedAttributes(mixed $value): mixed
    {
        if ($value instanceof Model) {
            return array_filter(
                $value->attributesToArray(),
                fn (string $attribute): bool => $this->guardMemo['field|' . $value::class . '|' . $attribute] ??= ModelService::isFieldAllowed($value, $attribute),
                ARRAY_FILTER_USE_KEY,
            );
        }

        if ($value instanceof Collection || is_array($value)) {
            return array_map($this->allowedAttributes(...), $value instanceof Collection ? $value->all() : $value);
        }

        return $value;
    }

    /**
     * Traverse a dotted / morph-targeted field path on an Eloquent model without
     * exposing excluded columns, disallowed relationships, or invoking arbitrary
     * 0-arg Eloquent methods (such as delete/forceDelete/save) via data_get().
     */
    private function extractSafeModelPath(Model $record, string $fieldName): mixed
    {
        $fieldName = trim($fieldName);
        if ($fieldName === '') {
            return null;
        }

        $segments = explode('.', $fieldName);
        $lastIndex = count($segments) - 1;
        $current = $record;

        foreach ($segments as $index => $segment) {
            if ($current === null) {
                return null;
            }

            $isLast = $index === $lastIndex;

            if ($current instanceof Model) {
                if ($isLast) {
                    return $this->readAllowedModelAttribute($current, $segment);
                }

                $current = RelationshipPathSegment::morphTarget($segment) === null
                    ? $this->readAllowedModelAttribute($current, $segment)
                    : $this->traverseAllowedModelRelation($current, $segment);

                continue;
            }

            if ($current instanceof Collection || is_array($current)) {
                $items = $current instanceof Collection ? $current->all() : $current;

                if ($segment === '{first}' || $segment === '{last}') {
                    $current = $items === [] ? null : ($segment === '{first}' ? reset($items) : end($items));

                    continue;
                }

                if ($segment === '*') {
                    $remainingPath = implode('.', array_slice($segments, $index + 1));

                    return array_map(fn (mixed $item): mixed => match (true) {
                        $item instanceof Model => $remainingPath === '' ? null : $this->extractSafeModelPath($item, $remainingPath),
                        is_array($item) => $remainingPath === '' ? $item : data_get($item, $remainingPath),
                        default => null,
                    }, array_values($items));
                }

                // Numeric index access (e.g. orders.0.total)
                if (ctype_digit($segment) && array_key_exists((int) $segment, $items)) {
                    $current = $items[(int) $segment];

                    continue;
                }

                if (array_key_exists($segment, $items)) {
                    $current = $items[$segment];

                    continue;
                }

                // Pluck remaining path across a collection of models
                $remainingPath = implode('.', array_slice($segments, $index));
                $extracted = [];
                foreach ($items as $item) {
                    if ($item instanceof Model) {
                        $extracted[] = $this->extractSafeModelPath($item, $remainingPath);
                    } elseif (is_array($item)) {
                        $extracted[] = data_get($item, $remainingPath);
                    }
                }

                return $extracted;
            }

            return null;
        }

        return $current;
    }

    private function readAllowedModelAttribute(Model $model, string $attribute): mixed
    {
        // Never allow Eloquent's __get / getAttribute to fall through to
        // getRelationValue() and invoke arbitrary non-relation methods (e.g. forceDelete).
        $isKnownAttribute = array_key_exists($attribute, $model->getAttributes())
            || $model->hasGetMutator($attribute)
            || $model->hasAttributeMutator($attribute)
            || $model->hasCast($attribute);

        if ($isKnownAttribute) {
            if (! ($this->guardMemo['field|' . $model::class . '|' . $attribute] ??= ModelService::isFieldAllowed($model, $attribute))) {
                return null;
            }

            return $model->getAttribute($attribute);
        }

        if ($model->relationLoaded($attribute) || ModelService::isRelationMethod($model::class, $attribute)) {
            return $this->traverseAllowedModelRelation($model, $attribute);
        }

        if (method_exists($model, $attribute)) {
            return null;
        }

        if (! ($this->guardMemo['field|' . $model::class . '|' . $attribute] ??= ModelService::isFieldAllowed($model, $attribute))) {
            return null;
        }

        return $model->getAttribute($attribute);
    }

    private function traverseAllowedModelRelation(Model $model, string $segment): mixed
    {
        $relationName = RelationshipPathSegment::relation($segment);
        $morphTarget = RelationshipPathSegment::morphTarget($segment);

        if ($relationName === '') {
            return null;
        }

        if (! ($this->guardMemo['relation|' . $model::class . '|' . $segment] ??= $this->isRelationSegmentAllowed($model, $segment, $relationName, $morphTarget))) {
            return null;
        }

        $related = $model->relationLoaded($relationName)
            ? $model->getRelation($relationName)
            : $model->getRelationValue($relationName);

        if ($morphTarget !== null && $related instanceof Model && ! ($related instanceof $morphTarget)) {
            return null;
        }

        if ($related instanceof Model && ($this->guardMemo['model|' . $related::class] ??= ModelService::isModelExcluded($related::class))) {
            return null;
        }

        return $related;
    }

    private function isRelationSegmentAllowed(Model $model, string $segment, string $relationName, ?string $morphTarget): bool
    {
        if ($morphTarget !== null || ! ModelService::resolveRelation($model, $relationName) instanceof MorphTo) {
            return ModelService::isRelationshipAllowed($model, $segment);
        }

        $plugin = DataLensPlugin::get();

        if ($plugin->hasRelationshipsAllowlist() && ! in_array($relationName, $plugin->getIncludedRelationships(), true)) {
            return false;
        }

        return ! in_array($relationName, $plugin->getExcludedRelationships(), true);
    }

    private function fieldReachesDataLensModel(Model $record, string $fieldName): bool
    {
        $key = $record::class . '|' . $fieldName;

        $this->reachesDependsOnRecordCache[$key] ??= ModelService::fieldCrossesUntargetedMorph($record::class, $fieldName);

        if ($this->reachesDependsOnRecordCache[$key]) {
            return ModelService::fieldReachesDataLensModel($record, $fieldName)
                || ModelService::recordPathReachesDataLensModel($record, $fieldName);
        }

        return $this->reachesDataLensModelCache[$key] ??= ModelService::fieldReachesDataLensModel($record, $fieldName);
    }

    /**
     * Extract custom field value from record
     */
    private function extractCustomFieldValue(Model $record, string $fieldName): mixed
    {
        if (! Utils::integrationCustomFieldsEnabled()) {
            return null;
        }

        // Normalize field name to handle both '::' and '__' formats for backward compatibility
        $normalizedFieldName = ModelService::normalizeCustomFieldName($fieldName);

        $relationshipPath = null;
        $customFieldCode = $normalizedFieldName;

        if (str_contains($normalizedFieldName, '.custom_fields::')) {
            $parts = explode('.custom_fields::', $normalizedFieldName);
            $relationshipPath = $parts[0];
            $customFieldCode = 'custom_fields::' . $parts[1];
        }

        $targetRecord = $record;
        if ($relationshipPath !== null) {
            foreach (explode('.', $relationshipPath) as $segment) {
                if (! $targetRecord instanceof Model) {
                    return null;
                }
                $targetRecord = $this->traverseAllowedModelRelation($targetRecord, $segment);
            }

            if (! $targetRecord instanceof Model) {
                return null;
            }
        }

        $customField = ModelService::getCustomField($targetRecord, $customFieldCode);
        if ($customField === null) {
            return null;
        }

        $customFieldIds = ModelService::getCustomFieldIds($targetRecord, $customFieldCode);

        return $this->resolveCustomFieldValue($targetRecord, $customField, $customFieldIds);
    }

    /**
     * Resolve the actual value from a custom field
     *
     * @param  array<int, int|string>  $customFieldIds
     */
    private function resolveCustomFieldValue(Model $record, $customField, array $customFieldIds): mixed
    {
        $recordCustomField = $this->matchCustomFieldForRecord($record, $customField, $customFieldIds);

        if (method_exists($recordCustomField, 'isMultiChoiceField') && $recordCustomField->isMultiChoiceField() && class_exists(LookupMultiValueResolver::class)) {
            return app(LookupMultiValueResolver::class)
                ->resolve($record, $recordCustomField);
        }

        if (method_exists($recordCustomField, 'isChoiceField') && $recordCustomField->isChoiceField() && class_exists(LookupSingleValueResolver::class)) {
            return app(LookupSingleValueResolver::class)
                ->resolve($record, $recordCustomField);
        }

        if (method_exists($record, 'getCustomFieldValue')) {
            return $record->getCustomFieldValue($recordCustomField);
        }

        return null;
    }

    /**
     * The sibling row this record actually stores a value against, falling
     * back to $customField when none of the siblings have one (record has no
     * value at all, or the siblings couldn't be resolved). This is the same
     * widening TableColumnConfigurator::resolveCustomFieldValue() applies to
     * report columns — without it, a summary block underneath a correctly
     * rendered sibling-aware column would silently aggregate only the values
     * that happen to live on the single winning row.
     *
     * sortBy(custom_field_id) before first(): a record should only ever have
     * a value on one sibling row, but if it somehow has more than one,
     * lowest custom_field_id wins — matching
     * CustomFieldExpressionCompiler's orderBy and
     * TableColumnConfigurator::matchCustomFieldForRecord()'s rule so a
     * summary total can't disagree with the column it summarizes for the
     * same record.
     *
     * @param  array<int, int|string>  $customFieldIds
     */
    private function matchCustomFieldForRecord(Model $record, $customField, array $customFieldIds): mixed
    {
        if (count($customFieldIds) <= 1) {
            return $customField;
        }

        $siblingCustomFields = $this->resolveSiblingCustomFields($record, $customFieldIds);

        if ($siblingCustomFields->count() <= 1) {
            return $customField;
        }

        $values = $record->getRelationValue('customFieldValues');

        if (! $values instanceof Collection) {
            return $customField;
        }

        $matchedValue = $values
            ->filter(fn ($value): bool => $siblingCustomFields->has($value->custom_field_id))
            ->sortBy('custom_field_id')
            ->first();

        if ($matchedValue === null) {
            return $customField;
        }

        return $siblingCustomFields->get($matchedValue->custom_field_id, $customField);
    }

    /**
     * @param  array<int, int|string>  $customFieldIds
     * @return Collection<int|string, mixed>
     */
    private function resolveSiblingCustomFields(Model $record, array $customFieldIds): Collection
    {
        if ($customFieldIds === [] || ! method_exists($record, 'customFields')) {
            return collect();
        }

        $cacheKey = implode(':', [
            $record::class,
            implode(',', $customFieldIds),
            (string) CustomFieldTenantConstraint::currentTenantKey(),
        ]);

        if (isset($this->siblingCustomFieldsCache[$cacheKey])) {
            return $this->siblingCustomFieldsCache[$cacheKey];
        }

        return $this->siblingCustomFieldsCache[$cacheKey] = $record->customFields()
            ->whereIn('id', $customFieldIds)
            ->get()
            ->keyBy(fn ($field): int | string => $field->getKey());
    }

    /**
     * Apply date grouping transformations
     */
    private function applyDateGrouping($value, ?string $groupBy): string
    {
        if (is_array($value)) {
            return $this->listLabel($value) ?? 'NULL';
        }

        // Handle enum values first
        if ($value instanceof UnitEnum) {
            $value = $value instanceof BackedEnum ? $value->value : $value->name;
        }

        // Convert to string safely
        $stringValue = match (true) {
            is_null($value) => null,
            is_bool($value) => $value ? '1' : '0',
            is_scalar($value) => (string) $value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            default => (string) $value,
        };

        if (in_array($groupBy, [null, '', '0'], true) || $stringValue === null) {
            return $stringValue ?? 'NULL';
        }

        try {
            $date = Carbon::parse($stringValue);

            return match ($groupBy) {
                'day' => $date->format('Y-m-d'),
                'week' => $date->format('Y-W'),
                'month' => $date->format('Y-m'),
                'year' => $date->format('Y'),
                default => $stringValue,
            };
        } catch (Exception $e) {
            report($e);

            return $stringValue;
        }
    }

    /**
     * @param  array<int|string, mixed>  $values
     */
    private function listLabel(array $values): ?string
    {
        if ($values === []) {
            return null;
        }

        $configurator = app(TableColumnConfigurator::class);

        return implode(', ', array_map(
            static fn (mixed $value): string => (string) $configurator->toRenderableState($value),
            $values,
        ));
    }

    /**
     * Calculate aggregation for a group of records
     */
    private function calculateAggregation(Collection | \Illuminate\Database\Eloquent\Collection $records, array $aggregation)
    {
        $function = $aggregation['function'];
        $sourceColumn = $aggregation['source_column'];

        if ($function === AggregateFunction::COUNT->value) {
            return $records->count();
        }

        // Extract all values first
        $allValues = $records->map(fn ($record, $key) => $this->extractFieldValue($record, $sourceColumn));

        return $this->computeAggregationFromValues($allValues, $function);
    }

    /**
     * Compute aggregation result from a collection of values
     */
    private function computeAggregationFromValues(Collection $values, string $function)
    {
        // For COUNT DISTINCT, count unique non-null values
        if ($function === AggregateFunction::COUNT_DISTINCT->value) {
            return $values
                ->filter(fn ($value): bool => $value !== null && $value !== '')
                ->unique()
                ->count();
        }

        // For MIN/MAX, work with all non-null values (supports strings, numbers, dates)
        if (in_array($function, [AggregateFunction::MIN->value, AggregateFunction::MAX->value], true)) {
            $filteredValues = $values->filter(fn ($value): bool => $value !== null && $value !== '' && ! is_array($value));

            return match ($function) {
                AggregateFunction::MIN->value => $filteredValues->min(),
                AggregateFunction::MAX->value => $filteredValues->max(),
                default => null,
            };
        }

        // For SUM/AVG, filter to numeric values only
        $numericValues = $values->filter(fn ($value): bool => is_numeric($value));

        return match ($function) {
            AggregateFunction::SUM->value => $numericValues->sum(),
            AggregateFunction::AVG->value => $numericValues->avg(),
            default => $numericValues->sum(),
        };
    }

    /**
     * Identify relationships needed for eager loading
     */
    private function identifyRequiredRelationships(array $config): array
    {
        $relationships = [];
        $hasCustomFields = false;
        $groupColumns = $config['grouping']['columns'] ?? [];
        $aggregations = $config['aggregations'] ?? [];

        // Check group columns for relationships and custom fields
        foreach ($groupColumns as $column) {
            $fieldName = is_array($column) ? $column['field_name'] : $column;
            // Normalize to canonical format for backward compatibility with configs using either '::' or '__'
            $fieldName = ModelService::normalizeCustomFieldName((string) $fieldName);

            if (ModelService::isCustomField($fieldName)) {
                $hasCustomFields = true;
                if (str_contains($fieldName, '.custom_fields::')) {
                    $parts = explode('.custom_fields::', $fieldName);
                    $relationships[] = $parts[0];
                }
            } elseif (str_contains($fieldName, '.')) {
                $relationships[] = RelationshipPathSegment::relation(explode('.', $fieldName)[0]);
            }
        }

        // Check aggregation columns for relationships
        foreach ($aggregations as $agg) {
            if (str_contains((string) $agg['source_column'], '.')) {
                $relationships[] = RelationshipPathSegment::relation(explode('.', (string) $agg['source_column'])[0]);
            }
        }

        if ($hasCustomFields) {
            $relationships[] = 'customFieldValues';
        }

        return array_unique($relationships);
    }

    /**
     * Estimate result count for processing strategy selection
     */
    private function estimateResultCount(Builder $query): int
    {
        try {
            // Create a copy of the query for counting
            $countQuery = clone $query;

            // Clear eager loads to speed up counting - relationships are not needed for count
            $countQuery->setEagerLoads([]);

            return $countQuery->count();
        } catch (Exception $e) {
            // If counting fails, report and assume large dataset
            report($e);

            return 50000;
        }
    }

    /**
     * Apply sorting to results
     */
    private function applySorting(Collection $data, array $config): Collection
    {
        $sorting = $config['sorting'] ?? [];

        foreach ($sorting as $sort) {
            $field = ModelService::normalizeCustomFieldName($sort['field']);
            $safeKey = $this->toSafeKey($field);
            $direction = $sort['direction'] === 'desc';
            $data = $data->sortBy($safeKey, SORT_REGULAR, $direction);
        }

        return $data->values();
    }

    /**
     * Convert field name to safe key format for array access
     * Handles both relationship dots and custom field double colons
     */
    private function toSafeKey(string $fieldName): string
    {
        // Replace '::' first (before '.') to avoid conflict with Filament's sort delimiter
        $key = str_replace('::', '__', $fieldName);

        return str_replace('.', '_', $key);
    }

    /**
     * The summary's cache key, or null when its report is not available to this reader or its
     * model class no longer exists. A report that no longer validates (an excluded model or
     * relationship, say) or a missing tenant still throws: that reader is refused, not served
     * from the cache.
     */
    private function fingerprintedCacheKey(CustomReportSummary $summary): ?string
    {
        if (! $summary->customReport instanceof CustomReport) {
            return null;
        }

        try {
            return $this->summaryCacheKey($summary);
        } catch (Error) {
            return null;
        }
    }

    /**
     * The key this viewer's last cached result was written under. Used only when the report is
     * hidden from this reader or its model class is gone, so a cached summary keeps being served
     * until it expires (as 3.x did) without ever serving one viewer's figures to another. The
     * pointer carries the summary's tags, so clearing the summary clears it too.
     */
    private function viewerCacheKey(CustomReportSummary $summary): ?string
    {
        $viewerId = auth()->id();

        if ($viewerId === null) {
            return null;
        }

        $cacheKey = CacheManager::getWithReportTags(
            CacheManager::TYPE_SUMMARY_DATA,
            "summary_{$summary->id}_viewer_{$viewerId}",
            $summary->custom_report_id,
            $summary->id,
        );

        return is_string($cacheKey) ? $cacheKey : null;
    }

    /**
     * Null when the query can't tell viewers apart and there is no signed-in viewer to key by:
     * that result is not cached at all.
     */
    private function summaryCacheKey(CustomReportSummary $summary): ?string
    {
        $fingerprint = $this->summaryQueryFingerprint($summary);

        if ($fingerprint === null && auth()->id() === null) {
            return null;
        }
        $baseKey = "summary_{$summary->id}_data:q_" . ($fingerprint ?? 'unshared');

        // One entry per viewer when the query can't tell viewers apart reliably, and for hosts
        // that narrow rows per user in PHP after the query runs, which no query can show.
        if ($fingerprint === null || config('data-lens.cache.summary_per_user', false)) {
            $baseKey .= ':user_' . auth()->id();
        }

        if (Utils::isTenantEnabled() && TenantResolver::getTenantId() === null && ! TenantResolver::refusesQueryWithoutTenant()) {
            return $baseKey . ':cross_tenant';
        }

        return $baseKey;
    }

    /**
     * Identifies the rows this viewer's summary is built from, so viewers share a cached result
     * exactly when they would get the same one. Host global scopes that narrow rows per user
     * change the compiled SQL or its bindings, on the report's model or on a related model the
     * summary loads (including constraints written in the relation method), so those viewers get
     * separate entries; viewers whose queries match share one.
     *
     * Null when a part of the query can't be identified reliably (a polymorphic eager load, or a
     * binding that can't be serialized): the caller then keys the entry per viewer.
     */
    private function summaryQueryFingerprint(CustomReportSummary $summary): ?string
    {
        $report = $summary->customReport;

        if (! $report instanceof CustomReport) {
            return null;
        }

        $query = $this->buildOptimizedQuery($report, $summary->configuration ?? []);
        $parts = [$this->queryIdentity($query)];

        // An eager load runs its own query, so a scope on a related model never reaches the base SQL.
        foreach (array_keys($query->getEagerLoads()) as $path) {
            $relationQuery = $this->eagerLoadQuery($query->getModel(), $path);

            if (! $relationQuery instanceof Builder) {
                return null;
            }

            $parts[$path] = $this->queryIdentity($relationQuery);
        }

        $parts['timezone'] = app(TimezoneResolver::class)->getCurrentTimezone();
        $parts['currency'] = app(CurrencyResolver::class)->getCurrentCurrency();
        $parts['locale'] = app()->getLocale();

        try {
            // serialize() keeps binary strings and objects intact, where JSON would drop them.
            return hash('xxh128', serialize($parts));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The query an eager load of this dotted path runs for its last relation, built from the
     * relation method itself (so its own constraints count) on a model of the related class.
     * Null for a path that can't be followed reliably, such as a MorphTo, whose related class
     * depends on each row.
     */
    private function eagerLoadQuery(Model $model, string $path): ?Builder
    {
        $relation = null;

        foreach (explode('.', $path) as $segment) {
            if (! method_exists($model, $segment) || ! ModelService::isRelationMethod($model::class, $segment)) {
                return null;
            }

            $relation = Relation::noConstraints(fn (): mixed => $model->{$segment}());

            if (! $relation instanceof Relation || $relation instanceof MorphTo) {
                return null;
            }

            $model = $relation->getRelated();
        }

        return $relation?->getQuery();
    }

    /**
     * @return array{0: ?string, 1: string, 2: string, 3: array<int, mixed>}
     */
    private function queryIdentity(Builder $query): array
    {
        // toBase() applies the model's global scopes.
        $base = $query->toBase();
        $connection = $base->getConnection();

        // The database name too: multi-database tenancy can switch it under one connection name.
        return [$connection->getName(), $connection->getDatabaseName(), $base->toSql(), $base->getBindings()];
    }

    /**
     * Cache generated data using hybrid approach (memory + database metadata)
     */
    private function cacheGeneratedData(CustomReportSummary $summary, Collection $data, int $ttlSeconds, ?string $cacheKey = null): void
    {
        $cacheKey ??= $this->summaryCacheKey($summary);

        if ($cacheKey === null) {
            return;
        }

        if (($viewerId = auth()->id()) !== null) {
            CacheManager::putWithReportTagsAndCustomTtl(
                CacheManager::TYPE_SUMMARY_DATA,
                "summary_{$summary->id}_viewer_{$viewerId}",
                $cacheKey,
                $summary->custom_report_id,
                $ttlSeconds,
                $summary->id,
            );
        }

        // Store actual data in memory cache with custom TTL
        CacheManager::putWithReportTagsAndCustomTtl(
            CacheManager::TYPE_SUMMARY_DATA,
            $cacheKey,
            $data->toArray(),
            $summary->custom_report_id,
            $ttlSeconds,
            $summary->id
        );

        // A cache write is not a change to the report: touching it would load the report and fire its saved event.
        $summary->fill([
            'cached_data' => [
                'record_count' => $data->count(),
                'cache_key' => $cacheKey,
                'ttl_seconds' => $ttlSeconds,
                'generated_at' => now()->toISOString(),
            ],
            'cached_at' => now(),
        ])->save(['touch' => false]);
    }

    /**
     * Clear cache for summary and related data
     */
    public function clearSummaryCache(CustomReportSummary $summary): void
    {
        // Clear from memory cache
        CacheManager::clearSummaryCache($summary->id);

        $summary->fill([
            'cached_data' => null,
            'cached_at' => null,
        ])->save(['touch' => false]);
    }

    /**
     * Get cached data from memory cache if available
     */
    public function getCachedData(CustomReportSummary $summary, ?string $cacheKey = null): ?Collection
    {
        if (! $summary->cache_enabled || ! CacheManager::isSummaryDataCacheEnabled() || empty($summary->cached_data['cache_key'])) {
            return null;
        }

        // A summary cached where reporting across tenants was allowed has no tenant in its key,
        // so a reader who could be refused must pass the same checks the fresh query would.
        if (TenantResolver::refusesQueryWithoutTenant()) {
            $report = $summary->customReport;

            if (! $report instanceof CustomReport) {
                return null;
            }

            $this->reportDataService->buildQuery($report);
            $this->ensureRelationshipsAllowedWithoutTenant($report, $this->identifyRequiredRelationships($summary->configuration ?? []));
        }

        $cacheKey ??= $this->fingerprintedCacheKey($summary) ?? $this->viewerCacheKey($summary);

        if ($cacheKey === null) {
            return null;
        }

        $cachedArray = CacheManager::getWithReportTags(
            CacheManager::TYPE_SUMMARY_DATA,
            $cacheKey,
            $summary->custom_report_id,
            $summary->id
        );

        return $cachedArray ? collect($cachedArray) : null;
    }

    /**
     * Apply search filtering to summary data
     */
    private function applySearchFiltering(Collection $data, CustomReportSummary $summary, string $search): Collection
    {
        $config = $summary->configuration;
        $searchableColumns = $this->getSearchableColumns($config);

        if ($searchableColumns === []) {
            return $data; // No searchable columns defined, return all data
        }

        $searchLower = strtolower($search);

        return $data->filter(function (array $record) use ($searchableColumns, $searchLower): bool {
            foreach ($searchableColumns as $column) {
                $value = $record[$column] ?? '';

                // Handle different data types
                $searchableValue = match (true) {
                    is_numeric($value) => (string) $value,
                    is_bool($value) => $value ? '1' : '0',
                    is_array($value) => json_encode($value),
                    default => (string) $value,
                };

                if (str_contains(strtolower($searchableValue), $searchLower)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Get searchable columns from summary configuration
     */
    private function getSearchableColumns(array $config): array
    {
        // Check if searchable columns are configured
        if (isset($config['search']['searchable_columns'])) {
            return $config['search']['searchable_columns'];
        }

        // If not configured, make group columns searchable by default
        $groupColumns = $config['grouping']['columns'] ?? [];
        $searchableColumns = [];

        foreach ($groupColumns as $column) {
            $fieldName = is_array($column) ? $column['field_name'] : $column;
            // Normalize to canonical format for backward compatibility with configs using either '::' or '__'
            $fieldName = ModelService::normalizeCustomFieldName((string) $fieldName);
            $safeKey = $this->toSafeKey($fieldName);
            $searchableColumns[] = $safeKey;
        }

        return $searchableColumns;
    }
}
