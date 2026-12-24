<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Validation\ValidationException;
use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\Contracts\FilterAllowlist;
use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Data\FallbackSourceData;
use Padmission\DataLens\Data\Summaries\SummaryConfigurationData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Filters\Allowlist\FilterConditionValidator;
use Padmission\DataLens\Filters\Builder\FilterTree;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Services\VirtualColumnQueryModifier;
use Padmission\DataLens\Support\AggregateColumnNaming;
use Padmission\DataLens\Support\FallbackColumnNaming;
use Padmission\DataLens\Support\FallbackExpressionCompiler;
use Padmission\DataLens\Support\ModelLabelResolver;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Throwable;

class ReportDefinitionValidator
{
    public function __construct(
        private readonly ReportDataService $reportData,
        private readonly SummaryDataService $summaryData,
        private readonly FilterTreeConverter $converter,
    ) {}

    /**
     * @throws InvalidReportDefinition
     */
    public function validate(ReportDefinition $definition, ?FilterAllowlist $allowlist): void
    {
        $this->validateAndCount($definition, $allowlist);
    }

    /**
     * @throws InvalidReportDefinition
     */
    public function validateAndCount(ReportDefinition $definition, ?FilterAllowlist $allowlist, string $globalLogic = FilterTree::OR, ?CustomReport $stored = null): int
    {
        $this->assertModelAndColumns($definition);

        if ($allowlist instanceof FilterAllowlist && $definition->dataModel !== $allowlist->model()) {
            throw $this->error('model_not_allowed', ['model' => $this->modelName($definition->dataModel)]);
        }

        $report = $this->unsavedReport($definition, $globalLogic);

        if ($allowlist instanceof FilterAllowlist) {
            $this->assertColumnsListed($definition, $allowlist, $this->storedFallbackSources($definition, $stored));
            $this->assertFiltersListed($definition, $allowlist);
            $this->assertSummariesListed($definition, $allowlist, $report);
        }

        $this->assertColumnFieldsExist($definition);

        $count = $this->testRun($report);

        $this->testRunSummaries($definition, $report, $stored);

        return $count;
    }

    /**
     * @throws InvalidReportDefinition
     */
    public function assertModelAllowed(string $dataModel): void
    {
        if (! ModelService::isModelAllowed($dataModel)) {
            throw $this->error('model_not_allowed', ['model' => $this->modelName($dataModel)]);
        }
    }

    private function assertModelAndColumns(ReportDefinition $definition): void
    {
        $this->assertModelAllowed($definition->dataModel);

        if ($definition->columns === []) {
            throw $this->error('no_columns');
        }
    }

    /**
     * @param  array<int, string>  $storedSources
     */
    private function assertColumnsListed(ReportDefinition $definition, FilterAllowlist $allowlist, array $storedSources): void
    {
        $fallbacks = [];
        $selectedNames = $this->selectedNames($definition);

        foreach ($definition->columns as $column) {
            $label = $this->labelOf($column);

            if ($column->classification === ColumnClassification::CALCULATED || $this->hasCalculation($column)) {
                throw $this->error('calculated_column_not_allowed', ['label' => $label]);
            }

            if (filled($column->settings?->aggregateFilters)) {
                throw $this->error('filtered_column_not_allowed', ['label' => $label]);
            }

            if ($this->isFallback($column)) {
                $this->assertFallbackListed($column, $label, $allowlist, $storedSources);

                // Two different columns under one name select under one SQL alias, so both would show the last one.
                $name = strtolower(FallbackColumnNaming::alias($column));

                if (in_array($name, $selectedNames, true)
                    || (isset($fallbacks[$name]) && $fallbacks[$name] !== [$column->type, $column->fallback?->toArray()])) {
                    throw $this->error('fallback_name_repeated', ['label' => $label]);
                }

                $fallbacks[$name] = [$column->type, $column->fallback?->toArray()];

                continue;
            }

            if (! $this->isFieldListed((string) $column->relationship, $column->field, $allowlist, $this->countsByKey($column))) {
                throw $this->error('column_not_allowed', ['label' => $label]);
            }
        }
    }

    /**
     * The names the report's total and virtual columns are selected under.
     *
     * @return array<int, string>
     */
    private function selectedNames(ReportDefinition $definition): array
    {
        return collect($definition->columns)
            ->reject($this->isFallback(...))
            ->map(fn (ColumnData $column): ?string => match (true) {
                ModelService::isVirtualColumn($column->field) => VirtualColumnQueryModifier::getAlias(ModelService::getVirtualColumnKey($column->field)),
                $column->aggregateFunction instanceof AggregateFunction => AggregateColumnNaming::alias($column, $definition->columns),
                default => null,
            })
            ->filter()
            ->map(strtolower(...))
            ->values()
            ->all();
    }

    /**
     * The sources the report already reads. They were accepted before, so a change to
     * something else in the report must not be refused because of them.
     *
     * @return array<int, string>
     */
    private function storedFallbackSources(ReportDefinition $definition, ?CustomReport $stored): array
    {
        if (! $stored instanceof CustomReport || $stored->getAttribute('data_model') !== $definition->dataModel) {
            return [];
        }

        return $stored->columns->toCollection()
            ->flatMap(fn (ColumnData $column): array => $column->fallback?->sources->items() ?? [])
            ->reject(fn (FallbackSourceData $source): bool => $source->isLiteral())
            ->map($this->sourceKey(...))
            ->values()
            ->all();
    }

    private function sourceKey(FallbackSourceData $source): string
    {
        return $source->relationship . '|' . ModelService::normalizeCustomFieldName((string) $source->field);
    }

    // The report editor reads the classification from settings, so a column that is a fallback in
    // any one place is held to the fallback rules.
    private function isFallback(ColumnData $column): bool
    {
        return $column->fallback instanceof FallbackDefinition
            || in_array(ColumnClassification::FALLBACK, [$column->classification, $column->settings?->classification], true);
    }

    /**
     * @param  array<int, string>  $storedSources
     */
    private function assertFallbackListed(ColumnData $column, string $label, FilterAllowlist $allowlist, array $storedSources): void
    {
        $settingsClassification = $column->settings?->classification;

        if (! $column->fallback instanceof FallbackDefinition
            || $column->classification !== ColumnClassification::FALLBACK
            || ($settingsClassification instanceof ColumnClassification && $settingsClassification !== ColumnClassification::FALLBACK)
            || $column->aggregateFunction instanceof AggregateFunction
            || filled($column->relationship)
            || blank($column->field)) {
            throw $this->error('fallback_column_invalid', ['label' => $label]);
        }

        // Only the sources are checked against the list, so the column's own name must not read anything itself.
        if (! $this->isPlainName($column->field)
            || (filled($column->alias?->alias) && ! $this->isPlainName($column->alias->alias))
            || FallbackColumnNaming::readsModel($allowlist->model(), FallbackColumnNaming::alias($column))) {
            throw $this->error('fallback_name_invalid', ['label' => $label]);
        }

        $usable = 0;

        foreach ($column->fallback->sources as $source) {
            if (blank($source->isLiteral() ? $source->literal : $source->field)) {
                continue;
            }

            $usable++;

            if (! $source->isLiteral()) {
                $this->assertFallbackSourceListed($source, $label, $allowlist, in_array($this->sourceKey($source), $storedSources, true));
            }
        }

        if ($usable < 2) {
            throw $this->error('fallback_needs_two_sources', ['label' => $label]);
        }

        $unresolvable = FallbackExpressionCompiler::unresolvableSources($column->fallback, app($allowlist->model()));

        if ($unresolvable !== []) {
            throw $this->error('fallback_source_unreadable', ['label' => $label, 'source' => $this->nameOfSource($unresolvable[0])]);
        }
    }

    private function isPlainName(string $name): bool
    {
        return preg_match('/^[a-z_]\w*$/iD', $name) === 1 && ! ModelService::isCustomField($name);
    }

    private function assertFallbackSourceListed(FallbackSourceData $source, string $label, FilterAllowlist $allowlist, bool $isStored): void
    {
        $relationship = (string) $source->relationship;

        if (! $this->isFieldListed($relationship, (string) $source->field, $allowlist, mayCountKey: false)) {
            throw $this->error('fallback_source_not_allowed', ['label' => $label, 'source' => $this->nameOfSource($source)]);
        }

        if ($relationship !== '' && ! ModelService::isToOnePath($allowlist->model(), $relationship)) {
            throw $this->error('fallback_source_to_many', ['label' => $label, 'source' => $this->nameOfSource($source)]);
        }

        if ($isStored) {
            return;
        }

        $model = $relationship === ''
            ? $allowlist->model()
            : ModelService::getClassFromRelationship($allowlist->model(), $relationship);

        if ($model === null || ! FallbackExpressionCompiler::canDisplaySource($model, (string) $source->field)) {
            throw $this->error('fallback_source_unreadable', ['label' => $label, 'source' => $this->nameOfSource($source)]);
        }
    }

    private function nameOfSource(FallbackSourceData $source): string
    {
        $field = blank($source->field)
            ? __('data-lens::data-lens.builder.errors.empty_source')
            : $this->humanize($source->field);

        return blank($source->relationship)
            ? $field
            : $this->humanize(RelationshipPathSegment::relationOnlyPath($source->relationship)) . ' ' . $field;
    }

    private function existsOnlyInReport(ColumnData $column): bool
    {
        return ($column->classification instanceof ColumnClassification && $column->classification !== ColumnClassification::SIMPLE)
            || $column->aggregateFunction instanceof AggregateFunction
            || $this->hasCalculation($column)
            || $column->fallback instanceof FallbackDefinition;
    }

    // The report editor saves a default expression on every plain column. It also reads the classification
    // from settings, so a column calculated there stays calculated even though the query modifier skips it.
    private function hasCalculation(ColumnData $column): bool
    {
        return $column->calculatedExpression instanceof CalculatedFieldExpression
            && in_array(ColumnClassification::CALCULATED, [$column->classification, $column->settings?->classification], true);
    }

    private function countsByKey(ColumnData $column): bool
    {
        return $column->classification === ColumnClassification::AGGREGATE
            && $column->aggregateFunction === AggregateFunction::COUNT
            && filled($column->relationship);
    }

    private function assertColumnFieldsExist(ReportDefinition $definition): void
    {
        foreach ($definition->columns as $column) {
            if ($column->aggregateFunction !== null && filled($column->relationship)) {
                if (! ModelService::isRelationshipAllowed($definition->dataModel, (string) $column->relationship)) {
                    throw $this->error('column_missing', ['label' => $this->labelOf($column)]);
                }

                $relatedModel = ModelService::getClassFromRelationship($definition->dataModel, (string) $column->relationship);
                if ($relatedModel === null) {
                    throw $this->error('column_missing', ['label' => $this->labelOf($column)]);
                }

                if ($column->field !== '*' && ! ModelService::isFieldAllowed($relatedModel, $column->field)) {
                    throw $this->error('column_missing', ['label' => $this->labelOf($column)]);
                }
            }

            if ($column->fallback instanceof FallbackDefinition) {
                $unresolvable = FallbackExpressionCompiler::unresolvableSources($column->fallback, app($definition->dataModel));

                foreach ($column->fallback->sources as $source) {
                    if ($source->isLiteral() || $source->field === null || $source->field === '') {
                        continue;
                    }

                    if (ModelService::isVirtualColumn($source->field) && in_array($source, $unresolvable, true)) {
                        throw $this->error('fallback_source_unreadable', ['label' => $this->labelOf($column), 'source' => $this->nameOfSource($source)]);
                    }

                    if ($source->relationship !== null && $source->relationship !== '') {
                        if (! ModelService::isRelationshipAllowed($definition->dataModel, $source->relationship)) {
                            throw $this->error('column_missing', ['label' => $this->labelOf($column)]);
                        }

                        $relatedModel = ModelService::getClassFromRelationship($definition->dataModel, $source->relationship);
                        if ($relatedModel === null || ! ModelService::isFieldAllowed($relatedModel, $source->field)) {
                            throw $this->error('column_missing', ['label' => $this->labelOf($column)]);
                        }
                    } elseif (! ModelService::isFieldAllowed($definition->dataModel, $source->field)) {
                        throw $this->error('column_missing', ['label' => $this->labelOf($column)]);
                    }
                }
            }

            if ($column->aggregateFunction !== null || $this->hasCalculation($column) || $column->fallback !== null) {
                continue;
            }

            if (in_array($column->classification, [ColumnClassification::AGGREGATE, ColumnClassification::CALCULATED, ColumnClassification::FALLBACK], true)) {
                continue;
            }

            if (filled($column->relationship) && ! ModelService::isRelationshipAllowed($definition->dataModel, (string) $column->relationship)) {
                throw $this->error('column_missing', ['label' => $this->labelOf($column)]);
            }

            $model = blank($column->relationship)
                ? $definition->dataModel
                : ModelService::getClassFromRelationship($definition->dataModel, $column->relationship);

            $fields = $model === null ? [] : ModelService::getModelFields($model);

            if (! array_key_exists(ModelService::normalizeCustomFieldName($column->field), $fields)) {
                throw $this->error('column_missing', ['label' => $this->labelOf($column)]);
            }
        }
    }

    private function assertFiltersListed(ReportDefinition $definition, FilterAllowlist $allowlist): void
    {
        if ($definition->filterGroups === []) {
            return;
        }

        $groups = $definition->toArray()['filter_groups'];

        foreach ($groups as $group) {
            foreach ($group['data']['expressions'] ?? [] as $expression) {
                $this->assertConditionSupported($expression);

                foreach ($expression['data']['fields'] ?? [] as $field) {
                    $this->assertConditionSupported($field);
                }
            }
        }

        $validator = new FilterConditionValidator($allowlist, 'filter_groups', FilterTree::OR);

        try {
            $validator->validate($this->converter->toBuilderTree($definition->filterGroups));
        } catch (ValidationException $e) {
            throw InvalidReportDefinition::because((string) collect($e->errors())->flatten()->first());
        }
    }

    /**
     * @param  array<string, mixed>  $condition
     */
    private function assertConditionSupported(array $condition): void
    {
        if (in_array($condition['type'] ?? null, ['aggregate_expression', 'aggregate_filter'], true)) {
            throw $this->error('aggregate_filter_not_allowed');
        }

        if (filled(data_get($condition, 'data.settings'))) {
            throw $this->error('filter_settings_not_allowed');
        }
    }

    private function assertSummariesListed(ReportDefinition $definition, FilterAllowlist $allowlist, CustomReport $report): void
    {
        if ($definition->summaries === []) {
            return;
        }

        $options = $this->reportData->summaryFieldOptions($report);

        foreach ($definition->summaries as $summary) {
            foreach ($summary->fieldPaths() as $path) {
                if ($path['grouping'] && $path['field'] === '') {
                    throw $this->error('summary_column_unnamed', ['name' => $summary->name]);
                }

                $this->assertSummaryField($path['field'], $path['function'] === AggregateFunction::COUNT->value, $summary, $options, $allowlist);
            }
        }
    }

    /**
     * @param  array<string, string>  $options
     */
    private function assertSummaryField(string $path, bool $mayCountKey, SummaryDefinition $summary, array $options, FilterAllowlist $allowlist): void
    {
        if ($path === '' || array_key_exists($path, $options)) {
            return;
        }

        $position = strrpos($path, '.');
        $relationship = $position === false ? '' : substr($path, 0, $position);
        $field = $position === false ? $path : substr($path, $position + 1);

        if ($this->isFieldListed($relationship, $field, $allowlist, $mayCountKey)) {
            return;
        }

        throw $this->error('summary_field_not_allowed', ['name' => $summary->name, 'field' => $this->humanize($field)]);
    }

    private function isFieldListed(string $relationship, string $field, FilterAllowlist $allowlist, bool $mayCountKey): bool
    {
        $model = $relationship === '' ? $allowlist->model() : $this->listedModel($relationship, $allowlist);
        $field = ModelService::normalizeCustomFieldName($field);

        if (array_key_exists($field, $allowlist->fields($model))) {
            return true;
        }

        return $mayCountKey && $field === (new $model)->getKeyName();
    }

    /**
     * @return class-string<Model>
     */
    private function listedModel(string $path, FilterAllowlist $allowlist): string
    {
        $relationships = $allowlist->relationships();
        $prefix = [];
        $model = $allowlist->model();

        foreach (RelationshipPathSegment::segments($path) as $segment) {
            [$relation, $morphTarget] = RelationshipPathSegment::decodeSegment($segment);
            $prefix[] = $segment;
            $listed = $relationships[implode('.', $prefix)]['model'] ?? null;

            if ($listed === null
                || ($morphTarget !== null && $morphTarget !== $listed)
                || ($morphTarget === null && ModelService::getRelationshipType($model, $relation) === MorphTo::class)) {
                throw $this->error('relationship_not_allowed', ['relationship' => $this->humanize($relation, lower: true)]);
            }

            $model = $listed;
        }

        return $model;
    }

    private function testRun(CustomReport $report): int
    {
        try {
            $count = $this->reportData->getCount($report);
            $this->reportData->getRawData($report, 1);
        } catch (Throwable $e) {
            report($e);

            throw $this->error('query_failed');
        }

        return $count;
    }

    private function testRunSummaries(ReportDefinition $definition, CustomReport $report, ?CustomReport $stored): void
    {
        $unchanged = $this->unchangedSummaryIds($definition, $stored);
        $this->assertSummariesKeepTheirColumns($definition, $report, $stored);

        foreach ($definition->summaries as $summary) {
            try {
                SummaryConfigurationData::from($summary->configuration);
            } catch (Throwable $e) {
                report($e);

                throw $this->error('summary_failed', ['name' => $summary->name]);
            }

            $this->assertSummaryPathsAllowed($definition, $summary);

            if ($summary->id !== null && in_array($summary->id, $unchanged, true)) {
                continue;
            }

            try {
                $this->summaryData->testRun(
                    DataLens::newCustomReportSummaryModel()
                        ->forceFill(['name' => $summary->name, 'configuration' => $summary->configuration, 'cache_enabled' => false])
                        ->setRelation('customReport', $report)
                );
            } catch (Throwable $e) {
                report($e);

                throw $this->error('summary_failed', ['name' => $summary->name]);
            }
        }
    }

    /**
     * A summary on a removed total, calculated or fallback column still runs and shows blanks,
     * since that column exists only in the report. Save changes checks a working copy against
     * its original; a plain draft has no such check, so its change is refused here.
     */
    private function assertSummariesKeepTheirColumns(ReportDefinition $definition, CustomReport $report, ?CustomReport $stored): void
    {
        if ($definition->summaries === [] || ! $stored instanceof CustomReport || $stored->getAttribute('draft_of_id') !== null || $stored->getAttribute('data_model') !== $definition->dataModel) {
            return;
        }

        $storedColumns = TableColumnBuilder::keptColumnData($stored)->all();

        if (array_filter($storedColumns, $this->existsOnlyInReport(...)) === []) {
            return;
        }

        // Summaries read the table's column names; both sides are built whole so a repeated
        // name is numbered the same way, and only report-only columns can be lost.
        $newOptions = $this->reportData->summaryFieldOptions($report);
        $lost = [];

        foreach (TableColumnBuilder::all($stored) as $position => $tableColumn) {
            $key = SummaryDefinition::optionKey((string) $tableColumn->getName());

            if (isset($storedColumns[$position]) && $this->existsOnlyInReport($storedColumns[$position]) && ! array_key_exists($key, $newOptions)) {
                $lost[$key] = (string) $tableColumn->getLabel();
            }
        }

        foreach ($definition->summaries as $summary) {
            foreach ($summary->fieldPaths() as $path) {
                $key = SummaryDefinition::optionKey($path['field']);

                if (array_key_exists($key, $lost)) {
                    throw $this->error('summary_field_not_allowed', ['name' => $summary->name, 'field' => $lost[$key]]);
                }
            }
        }
    }

    /**
     * @return array<int, int>
     */
    private function unchangedSummaryIds(ReportDefinition $definition, ?CustomReport $stored): array
    {
        if (! $stored instanceof CustomReport || $stored->getAttribute('data_model') !== $definition->dataModel) {
            return [];
        }

        $storedByKey = $stored->summaries()->get()->keyBy(fn (Model $summary): mixed => $summary->getKey());

        return collect($definition->summaries)
            ->filter(fn (SummaryDefinition $summary): bool => $summary->id !== null
                && $this->sameConfiguration($storedByKey->get($summary->id)?->getAttribute('configuration'), $summary->configuration))
            ->map(fn (SummaryDefinition $summary): int => $summary->id)
            ->values()
            ->all();
    }

    private function sameConfiguration(mixed $stored, array $proposed): bool
    {
        return is_array($stored) && $this->sortedByKey($stored) === $this->sortedByKey($proposed);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function sortedByKey(array $value): array
    {
        ksort($value);

        return array_map(fn (mixed $item): mixed => is_array($item) ? $this->sortedByKey($item) : $item, $value);
    }

    private function assertSummaryPathsAllowed(ReportDefinition $definition, SummaryDefinition $summary): void
    {
        $dataModel = $definition->dataModel;
        $fallbackNames = FallbackColumnNaming::ownNames($definition->columns, $dataModel);

        foreach ($summary->fieldPaths() as $path) {
            $field = trim($path['field']);
            if ($field === '') {
                continue;
            }

            if (ModelService::fieldReachesDataLensModel($dataModel, $field, $path['relationship'])) {
                throw $this->error('summary_field_not_allowed', ['name' => $summary->name, 'field' => $this->humanize($field)]);
            }

            // A fallback column is not on the model, so the model's own column lists cannot name it.
            if (blank($path['relationship']) && in_array($field, $fallbackNames, true)) {
                continue;
            }

            // Enforce excluded columns/relationships and block arbitrary non-relation model methods
            // even when ReportWriter is invoked without a FilterAllowlist.
            $fullPath = $path['relationship'] !== null && $path['relationship'] !== ''
                ? $path['relationship'] . '.' . $field
                : $field;

            if (str_contains($fullPath, '.')) {
                $prefix = str($fullPath)->beforeLast('.')->toString();
                $leaf = str($fullPath)->afterLast('.')->toString();

                // Let nonexistent relationship paths fall through to testRunSummaries() so they
                // surface as `summary_failed`, while still rejecting explicitly disallowed paths.
                if (ModelService::getClassFromRelationship($dataModel, $prefix) !== null && ! ModelService::isFieldAllowed($dataModel, $fullPath)) {
                    throw $this->error('summary_field_not_allowed', ['name' => $summary->name, 'field' => $this->humanize($leaf)]);
                }
            } elseif (! ModelService::isFieldAllowed($dataModel, $fullPath)) {
                throw $this->error('summary_field_not_allowed', ['name' => $summary->name, 'field' => $this->humanize($field)]);
            }

            if (
                ! str_contains($fullPath, '.')
                && class_exists($dataModel)
                && is_subclass_of($dataModel, Model::class)
                && method_exists($dataModel, $fullPath)
                && ! ModelService::isRelationMethod($dataModel, $fullPath)
            ) {
                $instance = new $dataModel;
                if (! $instance->hasGetMutator($fullPath) && ! $instance->hasAttributeMutator($fullPath) && ! $instance->hasCast($fullPath)) {
                    throw $this->error('summary_field_not_allowed', ['name' => $summary->name, 'field' => $this->humanize($field)]);
                }
            }
        }
    }

    private function unsavedReport(ReportDefinition $definition, string $globalLogic): CustomReport
    {
        $storage = $definition->toArray();

        return DataLens::newCustomReportModel()->fill([
            'data_model' => $definition->dataModel,
            'columns' => $storage['columns'],
            'filters' => $storage['filter_groups'],
            'settings' => ['filters' => ['global_logic_operator' => $globalLogic]],
        ]);
    }

    private function labelOf(ColumnData $column): string
    {
        return filled($column->label) ? $column->label : $this->humanize($column->field);
    }

    private function humanize(string $field, bool $lower = false): string
    {
        $words = str($field)->afterLast('::')->afterLast('.')->headline();

        return ($lower ? $words->lower() : $words)->toString();
    }

    private function modelName(string $modelClass): string
    {
        return is_subclass_of($modelClass, Model::class)
            ? ModelLabelResolver::plural($modelClass)
            : __('data-lens::data-lens.builder.errors.unknown_model');
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function error(string $key, array $replace = []): InvalidReportDefinition
    {
        return InvalidReportDefinition::because(__("data-lens::data-lens.builder.errors.{$key}", $replace));
    }
}
