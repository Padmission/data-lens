<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Form;

use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\MorphTargetResolver;
use Padmission\DataLens\Support\RelationshipPathSegment;

class RelationshipConfigAction
{
    /**
     * @param  string|null  $modelClass  the model the path starts from; null reads the report's data model beside the column rows
     * @param  bool  $onlyToOne  offer only relations that resolve to one record, at every level
     * @param  array<int, string>  $dependentFields  sibling fields cleared when a path is applied
     */
    public function __construct(
        private readonly ?string $modelClass = null,
        private readonly bool $onlyToOne = false,
        private readonly array $dependentFields = ['field', 'type', 'label', 'aggregate_function'],
    ) {}

    public function build(): Action
    {
        return Action::make('configureDeepRelationship')
            ->label(__('data-lens::data-lens.columns.configure_deep_relationship'))
            ->icon('heroicon-o-link')
            ->tooltip(__('data-lens::data-lens.columns.configure_relationship_depth_tooltip', ['depth' => self::maxDepth()]))
            ->color($this->getActionColor(...))
            ->badge($this->getActionBadge(...))
            ->modalHeading(__('data-lens::data-lens.columns.configure_relationship_path'))
            ->modalDescription(__('data-lens::data-lens.columns.select_relationship_levels_description', ['depth' => self::maxDepth()]))
            ->modalSubmitActionLabel(__('data-lens::data-lens.columns.apply_relationship_path'))
            ->modalWidth('xl')
            ->slideOver()
            ->visible($this->shouldShowAction(...))
            ->schema($this->buildForm(...))
            ->action(function (array $data, Set $set, Get $get): void {
                $this->executeAction($data, $set, $get);
            });
    }

    private function rootModel(Get $get): ?string
    {
        return $this->modelClass ?? $get('../../data_model');
    }

    public static function maxDepth(): int
    {
        return max(1, (int) config('data-lens.columns.max_relationship_depth', 3));
    }

    public static function exceedsMaxDepth(string $path): bool
    {
        return count(explode('.', $path)) > self::maxDepth();
    }

    private function getActionColor(Get $get): string
    {
        $relationship = $get('relationship');
        $modelClass = $this->rootModel($get);

        if ($modelClass && $relationship && ! str_contains((string) $relationship, '.') && ModelService::isThroughRelationship($modelClass, $relationship)) {
            return 'warning';
        }

        return str_contains((string) $relationship, '.') ? 'primary' : 'gray';
    }

    private function getActionBadge(Get $get): ?string
    {
        $relationship = $get('relationship');
        $modelClass = $this->rootModel($get);

        if ($modelClass && $relationship && ! str_contains((string) $relationship, '.') && ModelService::isThroughRelationship($modelClass, $relationship)) {
            return 'through';
        }

        if (str_contains((string) $relationship, '.')) {
            $levels = count(explode('.', (string) $relationship));

            return $levels > 1 ? (string) $levels : null;
        }

        return null;
    }

    private function shouldShowAction(Get $get): bool
    {
        $relationship = $get('relationship');
        if (empty($relationship)) {
            return false;
        }

        $classification = $this->getClassification($get);

        return $classification !== ColumnClassification::AGGREGATE->value;
    }

    private function getClassification(Get $get): mixed
    {
        $classification = $get('classification');
        $settings = $get('settings');

        if ($settings && isset($settings['classification'])) {
            return $settings['classification'];
        }

        return $classification;
    }

    private function isEmptyValue(mixed $value): bool
    {
        return in_array($value, [null, '', '0'], true);
    }

    private function buildForm(Get $get): array
    {
        $modelClass = $this->rootModel($get);
        $baseRelationship = $get('relationship');

        if (! $modelClass || ! $baseRelationship) {
            return [];
        }

        $relatedModel = ModelService::getClassFromRelationship($modelClass, $baseRelationship);
        if ($this->isEmptyValue($relatedModel)) {
            return [];
        }

        if (self::exceedsMaxDepth((string) $baseRelationship)) {
            return [$this->buildDepthExceededPlaceholder((string) $baseRelationship)];
        }

        $pathParts = explode('.', (string) $baseRelationship);
        $levels = $this->extractLevels($pathParts);
        $throughData = $this->getThroughRelationshipData($modelClass, $baseRelationship);

        return array_filter([
            $this->buildBaseRelationshipPlaceholder($levels['level1'], $throughData['isThrough']),
            $this->buildThroughDetailsPlaceholder($throughData),
            $this->buildRelationshipGrid($modelClass, $levels),
            $this->buildResultPathPlaceholder($levels),
        ]);
    }

    private function buildDepthExceededPlaceholder(string $path): TextEntry
    {
        return TextEntry::make('pathExceedsDepth')
            ->label(__('data-lens::data-lens.columns.full_relationship_path'))
            ->state(RelationshipPathSegment::describe($path))
            ->helperText(__('data-lens::data-lens.columns.relationship_path_exceeds_depth', ['depth' => self::maxDepth()]))
            ->columnSpanFull();
    }

    private function extractLevels(array $pathParts): array
    {
        $levels = [];

        for ($level = 1; $level <= self::maxDepth(); $level++) {
            $decoded = isset($pathParts[$level - 1])
                ? RelationshipPathSegment::decodeSegment($pathParts[$level - 1])
                : [null, null];

            // Only the to-one picker offers morph targets past the first level, and there the
            // target decides which model the next level reads.
            $levels["level{$level}"] = $this->onlyToOne ? ($pathParts[$level - 1] ?? null) : $decoded[0];
            $levels["level{$level}MorphTarget"] = $decoded[1];
        }

        return $levels;
    }

    private function getThroughRelationshipData(string $modelClass, string $baseRelationship): array
    {
        if (str_contains($baseRelationship, '.')) {
            return [
                'isThrough' => false,
                'metadata' => null,
            ];
        }

        $isThrough = ModelService::isThroughRelationship($modelClass, $baseRelationship);
        $metadata = $isThrough
            ? ModelService::getThroughRelationshipMetadata($modelClass, $baseRelationship)
            : null;

        return [
            'isThrough' => $isThrough && is_array($metadata),
            'metadata' => $metadata,
        ];
    }

    private function buildBaseRelationshipPlaceholder(string $level1, bool $isThrough): TextEntry
    {
        return TextEntry::make('baseRelationship')
            ->label(__('data-lens::data-lens.columns.base_relationship'))
            ->state(function () use ($level1, $isThrough): string {
                $content = RelationshipPathSegment::describe($level1);
                if ($isThrough) {
                    $content .= ' ' . __('data-lens::data-lens.columns.through_relationship_label');
                }

                return $content;
            })
            ->columnSpanFull();
    }

    private function buildThroughDetailsPlaceholder(array $throughData): ?TextEntry
    {
        if (! $throughData['isThrough'] || ! is_array($throughData['metadata'])) {
            return null;
        }

        $metadata = $throughData['metadata'];

        return TextEntry::make('throughDetails')
            ->label(__('data-lens::data-lens.columns.through_relationship_details'))
            ->state(fn (): string => __('data-lens::data-lens.columns.through_relationship_path_description', [
                'through_model' => class_basename($metadata['through_model']),
                'far_model' => class_basename($metadata['far_model']),
            ]))
            ->helperText(__('data-lens::data-lens.columns.through_relationship_helper'))
            ->columnSpanFull();
    }

    private function buildRelationshipGrid(string $modelClass, array $levels): ?Grid
    {
        $selects = [];

        for ($level = 2; $level <= self::maxDepth(); $level++) {
            $selects[] = $this->buildLevelSelect($modelClass, $levels, $level);
        }

        if ($selects === []) {
            return null;
        }

        return Grid::make()
            ->schema($selects)
            ->columns(2);
    }

    private function buildLevelSelect(string $modelClass, array $levels, int $level): Select
    {
        $level1 = $levels['level1'];

        return Select::make("level{$level}")
            ->label(__('data-lens::data-lens.columns.level_n_relationship', ['level' => $level]))
            ->options(fn (Get $get): array => $this->getLevelOptions($modelClass, $level1, $this->getPreviousLevelValues($get, $level)))
            ->searchable()
            ->placeholder(__('data-lens::data-lens.columns.select_level_n', ['level' => $level]))
            ->default($levels["level{$level}"] ?? null)
            ->rules(ColumnValidationRules::relationshipLevelRules())
            ->in(fn (Get $get): array => array_keys($this->getLevelOptions($modelClass, $level1, $this->getPreviousLevelValues($get, $level))))
            ->reactive()
            ->afterStateUpdated(function (Set $set) use ($level): void {
                for ($next = $level + 1; $next <= self::maxDepth(); $next++) {
                    $set("level{$next}", null);
                }
            })
            ->visible(fn (Get $get): bool => $level === 2 || $this->canSelectLevel($modelClass, $level1, $this->getPreviousLevelValues($get, $level)));
    }

    private function getPreviousLevelValues(Get $get, int $level): array
    {
        $previous = [];

        for ($i = 2; $i < $level; $i++) {
            $previous[] = $get("level{$i}");
        }

        return $previous;
    }

    private function getLevelOptions(string $modelClass, string $level1, array $previousLevels): array
    {
        foreach ($previousLevels as $previousLevel) {
            if ($this->isEmptyValue($previousLevel)) {
                return [];
            }
        }

        $currentModel = $this->resolveModelForPath($modelClass, [$level1, ...$previousLevels]);
        if ($currentModel === null) {
            return [];
        }

        if ($this->onlyToOne) {
            return MorphTargetResolver::expandMorphRelations($currentModel, ModelService::getRelationships($currentModel, 'singular'));
        }

        return array_merge(
            ModelService::getRelationships($currentModel, 'singular'),
            ModelService::getRelationships($currentModel, 'plural'),
        );
    }

    private function resolveModelForPath(string $modelClass, array $segments): ?string
    {
        $currentModel = $modelClass;

        foreach ($segments as $segment) {
            $currentModel = ModelService::getClassFromRelationship($currentModel, (string) $segment);

            if ($this->isEmptyValue($currentModel)) {
                return null;
            }
        }

        return $currentModel;
    }

    private function canSelectLevel(string $modelClass, string $level1, array $previousLevels): bool
    {
        if ($this->isEmptyValue($level1)) {
            return false;
        }

        foreach ($previousLevels as $previousLevel) {
            if ($this->isEmptyValue($previousLevel)) {
                return false;
            }
        }

        return $this->resolveModelForPath($modelClass, [$level1, ...$previousLevels]) !== null;
    }

    private function buildResultPathPlaceholder(array $levels): TextEntry
    {
        return TextEntry::make('resultPath')
            ->label(__('data-lens::data-lens.columns.full_relationship_path'))
            ->state(function (Get $get) use ($levels): string {
                $path = $levels['level1'];

                for ($level = 2; $level <= self::maxDepth(); $level++) {
                    $value = $get("level{$level}");
                    if ($this->isEmptyValue($value)) {
                        break;
                    }

                    $path .= '.' . $value;
                }

                return RelationshipPathSegment::describe($path);
            })
            ->columnSpanFull();
    }

    private function executeAction(array $data, Set $set, Get $get): void
    {
        // A saved path deeper than the limit renders no level inputs, so
        // rebuilding from $data would silently truncate it to its base segment.
        if (self::exceedsMaxDepth((string) $get('relationship'))) {
            return;
        }

        $baseRelationship = $this->getBaseRelationship($get('relationship'));
        $path = $this->buildCompletePath($baseRelationship, $data);

        if (self::exceedsMaxDepth($path)) {
            return;
        }

        $set('relationship', $path);
        $this->resetDependentFields($set);
    }

    private function getBaseRelationship(string $relationship): string
    {
        return str_contains($relationship, '.')
            ? explode('.', $relationship)[0]
            : $relationship;
    }

    private function buildCompletePath(string $baseRelationship, array $data): string
    {
        $path = $baseRelationship;

        for ($level = 2; $level <= self::maxDepth(); $level++) {
            if (empty($data["level{$level}"])) {
                break;
            }

            $path .= '.' . $data["level{$level}"];
        }

        return $path;
    }

    private function resetDependentFields(Set $set): void
    {
        foreach ($this->dependentFields as $field) {
            $set($field, null);
        }
    }
}
