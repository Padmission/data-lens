<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Exception;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ReportContext;
use Padmission\DataLens\Exports\MinimalTableProvider;
use Padmission\DataLens\Filters\Table\TableFilterBuilder;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Support\ColumnStateFormatter;
use Padmission\DataLens\Support\KeyTiebreaker;
use Padmission\DataLens\Support\ModelLabelResolver;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Support\SchemaColumnInspector;
use Padmission\DataLens\Support\TenantColumnInspector;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Throwable;

class ReportDataService
{
    public function __construct(
        private readonly AggregateQueryModifier $aggregateQueryModifier = new AggregateQueryModifier,
        private readonly CalculatedFieldQueryModifier $calculatedFieldQueryModifier = new CalculatedFieldQueryModifier,
        private readonly VirtualColumnQueryModifier $virtualColumnQueryModifier = new VirtualColumnQueryModifier,
        private readonly FallbackColumnQueryModifier $fallbackColumnQueryModifier = new FallbackColumnQueryModifier
    ) {}

    public function getData(CustomReport $report, int $page = 1, int $perPage = 50): LengthAwarePaginator
    {
        $query = $this->buildQuery($report);
        $columns = $this->getColumns($report);

        return KeyTiebreaker::apply($query)
            ->paginate($perPage, ['*'], 'page', $page)
            ->through(fn ($record): array => $this->transformRecord($record, $columns));
    }

    /**
     * One list of values per record, in column order, without the display keys
     * that aliases and repeated column names would collapse. The records are the first ones
     * the report page shows.
     *
     * @return array<int, array<int, mixed>>
     */
    public function getSampleValues(CustomReport $report, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $columns = $this->getColumns($report);

        $query = $this->buildQuery($report);
        $sortColumn = SchemaColumnInspector::defaultSortColumn($query->getModel());

        return $query
            ->when($sortColumn, fn (Builder $query, string $column): Builder => $query->orderBy($query->qualifyColumn($column)))
            ->limit($limit)
            ->get()
            ->map(fn ($record): array => array_map(fn ($column) => $this->extractColumnValue($column, $record), array_values($columns)))
            ->all();
    }

    public function getAllData(CustomReport $report): Collection
    {
        $query = $this->buildQuery($report);
        $columns = $this->getColumns($report);

        // Use lazy collections for large datasets
        $threshold = config('data-lens.cache.lazy_collection_threshold', 10000);
        $estimatedCount = $this->estimateQuerySize($query);

        if ($estimatedCount > $threshold) {
            return $this->getAllDataWithLazyCollection($query, $columns);
        }

        return $query
            ->get()
            ->map(fn ($record): array => $this->transformRecord($record, $columns));
    }

    /**
     * Process large datasets using lazy collections
     */
    public function getAllDataWithLazyCollection(Builder $query, array $columns): Collection
    {
        $chunkSize = config('data-lens.cache.chunk_size', 1000);
        $results = collect();

        // Process in chunks to maintain memory efficiency
        KeyTiebreaker::apply($query)->chunk($chunkSize, function ($records) use (&$results, $columns): void {
            $transformedRecords = $records->map(fn ($record): array => $this->transformRecord($record, $columns));
            $transformedRecords->each(fn ($record) => $results->push($record));
        });

        return $results;
    }

    /**
     * Estimate query result size for optimization decisions
     */
    private function estimateQuerySize(Builder $query): int
    {
        try {
            $countQuery = clone $query;

            return $countQuery->count();
        } catch (Exception) {
            // If counting fails, assume it's a large dataset
            return 50000;
        }
    }

    public function getRawData(CustomReport $report, ?int $limit = null): Collection
    {
        return $this->buildQuery($report)
            ->when($limit, fn (Builder $query) => $query->limit($limit))
            ->get();
    }

    public function getCount(CustomReport $report): int
    {
        return $this->buildQuery($report)->count();
    }

    /**
     * @return array<string, string>
     */
    public function summaryFieldOptions(CustomReport | Model $report): array
    {
        $options = [];

        foreach ($this->getColumns($report) as $column) {
            $name = str_replace('custom_fields__', 'custom_fields::', (string) $column->getName());

            $options[$name] = $column->getLabel();
        }

        return $options;
    }

    public function getColumns(CustomReport | Model $report): array
    {
        try {
            // Create a minimal table provider to mount columns properly
            $tableProvider = new MinimalTableProvider;
            $table = $tableProvider->getTable();

            if (config('app.debug')) {
                Log::debug('DataLens - Table Provider Created', [
                    'table_class' => $table::class,
                    'has_columns_method' => method_exists($table, 'columns'),
                ]);
            }

            // Build columns and mount them to the table
            $columns = TableColumnBuilder::all($report);

            if (config('app.debug')) {
                Log::debug('DataLens - Columns Built', [
                    'column_count' => count($columns),
                    'column_names' => array_map(fn ($col) => $col->getName(), $columns),
                ]);
            }

            $table->columns($columns);

            // Return the properly mounted columns
            $mountedColumns = $table->getColumns();

            if (config('app.debug')) {
                Log::debug('DataLens - Columns Mounted', [
                    'mounted_count' => count($mountedColumns),
                    'mounted_names' => array_map(fn (Column $col): string => $col->getName(), $mountedColumns),
                ]);
            }

            return $mountedColumns;
        } catch (Throwable $e) {
            Log::error('DataLens - Column Mounting Failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            // Fallback to unmounted columns
            return TableColumnBuilder::all($report);
        }
    }

    /**
     * @throws InvalidReportDefinition
     */
    public function buildQuery(CustomReport $report): Builder
    {
        $dataModel = (string) $report->getAttribute('data_model');

        if (ModelService::isDataLensModel($dataModel)) {
            throw InvalidReportDefinition::because(__('data-lens::data-lens.builder.errors.model_not_allowed', [
                'model' => ModelLabelResolver::singular($dataModel),
            ]));
        }

        /** @var Model $model */
        $model = new $dataModel;
        $model->setConnection(DataLens::resolveConnectionFor($model));

        return $model->newQuery()
            ->tap(fn (Builder $query) => $this->applyTenantScope($query))
            ->tap(fn (Builder $query) => $this->applyFilters($query, $report))
            ->tap(fn (Builder $query) => $this->applyAggregates($query, $report))
            ->tap(fn (Builder $query) => $this->applyEagerLoading($query, $report))
            ->tap(fn (Builder $query): Builder => $this->calculatedFieldQueryModifier->apply($query, $report))
            // Must run after the calculated modifier: that one resets the
            // select list, which would discard the fallback selects.
            ->tap(fn (Builder $query): Builder => $this->fallbackColumnQueryModifier->apply($query, $report))
            ->tap(fn (Builder $query): Builder => $this->virtualColumnQueryModifier->apply($query, $report));
    }

    /**
     * Some hosts register their tenant scopes in HTTP middleware, which never
     * runs inside a queue worker. An export would then stream every tenant's rows
     * while the on-screen table looked correctly scoped. With tenant awareness
     * on, constrain the base table here as well, the same way the aggregate
     * subqueries already do in QueryJoinManager. Missing tenant context fails
     * closed unless the host allows querying across tenants.
     */
    protected function applyTenantScope(Builder $query): void
    {
        if (! Utils::isTenantEnabled()) {
            return;
        }

        // The report may read from a separate reporting connection: check the tenant
        // column on both schemas (failing closed if the reporting copy dropped it),
        // then let the resolver refuse when no tenant resolves.
        $model = $query->getModel();

        if (! TenantColumnInspector::shouldApplyTenantScope(new ($model::class), $model)) {
            return;
        }

        $tenantId = TenantResolver::tenantIdForQuery();

        if ($tenantId !== null) {
            $query->where($model->qualifyColumn(Utils::getTenantKeyName()), $tenantId);
        }
    }

    protected function applyFilters(Builder $query, CustomReport $report): void
    {
        if (! empty($report->filters)) {
            $globalLogicOperator = $report->settings?->filters?->globalLogicOperator;
            TableFilterBuilder::apply($query, $report->filters, $report->data_model, $globalLogicOperator, $report);
        }
    }

    protected function applyAggregates(Builder $query, CustomReport $report): void
    {
        $this->aggregateQueryModifier->apply($query, $report);
    }

    protected function applyEagerLoading(Builder $query, CustomReport $report): void
    {
        $relationships = $this->extractRelationshipsFromColumns($report);

        if ($relationships !== []) {
            $query->with($this->eagerLoads($relationships));
        }
    }

    /**
     * A path that continues past a morph branch loads the rest only on that
     * branch's records: other targets may not have the next relation at all.
     *
     * @param  array<int, string>  $paths
     * @return array<int|string, mixed>
     */
    protected function eagerLoads(array $paths): array
    {
        $plain = [];
        $branches = [];

        foreach ($paths as $path) {
            $segments = RelationshipPathSegment::segments($path);
            $branchAt = null;

            foreach ($segments as $index => $segment) {
                if (RelationshipPathSegment::morphTarget($segment) !== null && $index < count($segments) - 1) {
                    $branchAt = $index;

                    break;
                }
            }

            if ($branchAt === null) {
                $plain[] = RelationshipPathSegment::relationOnlyPath($path);

                continue;
            }

            $prefix = RelationshipPathSegment::relationOnlyPath(implode('.', array_slice($segments, 0, $branchAt + 1)));
            $target = (string) RelationshipPathSegment::morphTarget($segments[$branchAt]);
            $branches[$prefix][$target][] = implode('.', array_slice($segments, $branchAt + 1));
        }

        $loads = array_values(array_unique(array_diff($plain, array_keys($branches))));

        foreach ($branches as $prefix => $targets) {
            $loads[$prefix] = fn (MorphTo $relation): MorphTo => $relation->morphWith(
                array_map($this->eagerLoads(...), $targets),
            );
        }

        return $loads;
    }

    protected function extractRelationshipsFromColumns(CustomReport $report): array
    {
        $relationships = [];
        $columns = collect($report->columns ?? []);

        foreach ($columns as $column) {
            $columnData = ColumnData::from($column);
            $relationship = $this->getRelationshipFromColumn($columnData);

            if ($relationship && ! in_array($relationship, $relationships, true)) {
                $relationships[] = $relationship;
            }
        }

        return $relationships;
    }

    protected function getRelationshipFromColumn(ColumnData $columnData): ?string
    {
        // Skip aggregate columns - they use withCount/withSum/etc., not eager loading
        if ($columnData->classification === ColumnClassification::AGGREGATE) {
            return null;
        }

        // Skip fallback columns - they use selectRaw, like virtual columns
        if ($columnData->classification === ColumnClassification::FALLBACK) {
            return null;
        }

        // Skip virtual columns - they use selectRaw, not eager loading
        if (ModelService::isVirtualColumn($columnData->field)) {
            return null;
        }

        if ($this->hasExplicitRelationship($columnData)) {
            return $columnData->relationship;
        }

        // Extract relationship from dotted field notation (e.g., "user.name" -> "user")
        return $this->extractRelationshipFromField($columnData->field);
    }

    protected function hasExplicitRelationship(ColumnData $columnData): bool
    {
        return ! in_array($columnData->relationship, [null, '', '0'], true);
    }

    protected function extractRelationshipFromField(string $field): ?string
    {
        if (! str_contains($field, '.')) {
            return null;
        }

        $parts = explode('.', $field);
        array_pop($parts);

        return implode('.', $parts);
    }

    protected function transformRecord($record, array $columns, ReportContext $context = ReportContext::API): array
    {
        return collect($columns)
            ->mapWithKeys(fn ($column): array => $this->transformColumn($column, $record, $context))
            ->toArray();
    }

    protected function transformColumn($column, $record, ReportContext $context): array
    {
        $key = $this->resolveColumnKey($column, $context);
        $value = $this->extractColumnValue($column, $record);

        return [$key => $value];
    }

    protected function extractColumnValue($column, $record)
    {
        try {
            $column->record($record);
            $state = $column->getState();

            if (config('app.debug')) {
                Log::debug('DataLens - Column State Extraction', [
                    'column_name' => $column->getName(),
                    'state_type' => gettype($state),
                    'has_formatState_method' => method_exists($column, 'formatState'),
                ]);
            }

            // IconColumn doesn't have formatState - return translated YES/NO for boolean values
            if ($column instanceof IconColumn) {
                return $state ? __('data-lens::data-lens.yes') : __('data-lens::data-lens.no');
            }

            // Apply all formatting (prefix, suffix, money, numeric, etc.)
            $formattedValue = ColumnStateFormatter::format($column, $state);

            if (config('app.debug')) {
                Log::debug('DataLens - Column State Formatted', [
                    'column_name' => $column->getName(),
                    'formatted_type' => gettype($formattedValue),
                ]);
            }

            return $formattedValue;
        } catch (Throwable $e) {
            Log::error('DataLens - Column Value Extraction Failed', [
                'column_name' => $column->getName() ?? 'unknown',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            // Don't retry with a raw data_get(): it would read the record outside the column's
            // own rules (and run a model method a second time).
            return null;
        }
    }

    protected function resolveColumnKey($column, ReportContext $context): string
    {
        $metadata = $this->extractColumnMetadata($column);

        if (! $metadata['alias']) {
            return $metadata['originalKey'];
        }

        return match ($context) {
            ReportContext::API => $metadata['alias'],
            ReportContext::EXPORT => $metadata['useForExports'] ? $metadata['alias'] : $metadata['originalKey'],
            ReportContext::SCHEDULE => $metadata['useForSchedules'] ? $metadata['alias'] : $metadata['originalKey'],
        };
    }

    protected function extractColumnMetadata($column): array
    {
        if (is_array($column)) {
            return $this->extractArrayColumnMetadata($column);
        }

        return $this->extractObjectColumnMetadata($column);
    }

    protected function extractArrayColumnMetadata(array $column): array
    {
        $aliasData = $column['alias'] ?? [];

        return [
            'originalKey' => $this->buildColumnKey($column['relationship'] ?? null, $column['field']),
            'alias' => $aliasData['alias'] ?? null,
            'useForExports' => $aliasData['use_for_exports'] ?? false,
            'useForSchedules' => $aliasData['use_for_schedules'] ?? false,
        ];
    }

    protected function extractObjectColumnMetadata($column): array
    {
        $extraAttributes = $column->getExtraAttributes();

        return [
            'originalKey' => $column->getName(),
            'alias' => $extraAttributes['data-lens-alias'] ?? null,
            'useForExports' => ($extraAttributes['data-lens-use-alias-for-exports'] ?? 'false') === 'true',
            'useForSchedules' => ($extraAttributes['data-lens-use-alias-for-schedules'] ?? 'false') === 'true',
            'originalFieldName' => $extraAttributes['data-lens-original-name'] ?? null,
        ];
    }

    protected function buildColumnKey(?string $relationship, string $field): string
    {
        return in_array($relationship, [null, '', '0'], true) ? $field : "{$relationship}.{$field}";
    }
}
