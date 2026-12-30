<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Form;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Container\Container;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Data\FallbackSourceData;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\FallbackSourceType;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\CompiledExpression;
use Padmission\DataLens\Support\FallbackExpressionCompiler;
use Padmission\DataLens\Support\FallbackSourceDisplay;
use Padmission\DataLens\Support\ModelLabelResolver;
use Padmission\DataLens\Support\MorphTargetResolver;
use Padmission\DataLens\Support\RelationColumnExpressionCompiler;
use Padmission\DataLens\Support\RelationshipPathSegment;

class FallbackConfigAction
{
    /**
     * @var array<string, array<string, string>>
     */
    private array $offeredOptions = [];

    public static function make(): self
    {
        return Container::getInstance()->make(self::class);
    }

    /**
     * The single entry point, rendered where the Relationship and Field
     * selectors sit for every other column type. That cell is where users look
     * to pick columns, so the trigger lives there and wears the configured
     * chain as its label.
     */
    public function buildInlineTrigger(): Action
    {
        return $this->configureModal(
            Action::make('configureFallbackSources')
                ->icon('heroicon-o-bars-arrow-down')
                ->outlined()
                ->color(fn (Get $get): string => $this->describeStoredChain($get) === null ? 'primary' : 'gray')
                ->label(fn (Get $get): string => $this->describeStoredChain($get)
                    ?? __('data-lens::data-lens.columns.fallback.choose_sources'))
                ->tooltip(__('data-lens::data-lens.columns.fallback.heading'))
                ->extraAttributes(['data-fallback-config-trigger' => 'true']),
        );
    }

    private function configureModal(Action $action): Action
    {
        return $action
            ->modalHeading(__('data-lens::data-lens.columns.fallback.heading'))
            ->modalDescription(__('data-lens::data-lens.columns.fallback.description'))
            ->modalWidth('5xl')
            ->visible(fn (Get $get): bool => $this->getEffectiveClassification($get) === ColumnClassification::FALLBACK->value)
            ->schema(fn (Get $get): array => $this->getFormSchema($get))
            ->fillForm(fn (Get $get): array => $this->getMountData($get))
            ->action(fn (array $data, Get $get, Set $set) => $this->handleFormSubmission($data, $get, $set));
    }

    /**
     * Plain-text description of the persisted chain, or null when no sources
     * are configured yet.
     */
    public function describeStoredChain(Get $get): ?string
    {
        $fallback = $get('fallback');

        if (! is_array($fallback) || empty($fallback['sources'])) {
            return null;
        }

        $modelClass = $this->getModelClass($get);
        $parts = $this->describeSources($fallback['sources'], $modelClass, $this->getRelationshipOptions($modelClass));

        if ($parts === []) {
            return null;
        }

        return Str::limit(implode(' → ', $parts), 70);
    }

    public function storedSourceCount(Get $get): int
    {
        $fallback = $get('fallback');

        if (! is_array($fallback)) {
            return 0;
        }

        return count($fallback['sources'] ?? []);
    }

    private function getFormSchema(Get $get): array
    {
        $modelClass = $this->getModelClass($get);
        $relationshipOptions = $this->getRelationshipOptions($modelClass);
        $savedPaths = $this->savedPaths($get);
        $savedSources = $get('fallback')['sources'] ?? [];
        $relationshipConfigAction = $this->relationshipConfigAction($modelClass);

        return [
            Repeater::make('sources')
                ->label(__('data-lens::data-lens.columns.fallback.sources'))
                ->helperText(__('data-lens::data-lens.columns.fallback.sources_help'))
                ->reorderable()
                // One source is a simple column wearing a costume — the only
                // thing it adds is the blank wrapper, which belongs in the
                // format settings. A chain needs something to fall back to.
                ->minItems(2)
                // Without this, Filament's generic "The sources must have at least
                // 2 items." is what the author actually reads.
                ->validationMessages([
                    'min' => __('data-lens::data-lens.columns.fallback.needs_two_sources'),
                ])
                ->defaultItems(2)
                ->addActionLabel(__('data-lens::data-lens.columns.fallback.add_source'))
                ->schema([
                    Select::make('type')
                        ->label(__('data-lens::data-lens.columns.fallback.source_type'))
                        ->options(FallbackSourceType::class)
                        ->default(FallbackSourceType::COLUMN->value)
                        ->selectablePlaceholder(false)
                        ->columnSpan(['lg' => 2])
                        ->live(),

                    // Only to-one relations are offered. Reading a column off a
                    // to-many relation would mean picking one of many rows at
                    // random; aggregating over it is a different source type.
                    Select::make('relationship')
                        ->label(__('data-lens::data-lens.columns.fallback.source_relationship'))
                        ->placeholder(__('data-lens::data-lens.columns.fallback.source_relationship_placeholder'))
                        ->options($relationshipOptions)
                        ->getOptionLabelUsing(fn (mixed $value): string => RelationshipPathSegment::shortLabel((string) $value))
                        ->helperText(fn (Get $get): ?string => filled($get('relationship'))
                            ? __('data-lens::data-lens.columns.selected_relationship', ['relationship' => RelationshipPathSegment::describe($get('relationship'))])
                            : null)
                        ->suffixAction($relationshipConfigAction->build())
                        ->columnSpan(['lg' => 5])
                        ->searchable()
                        ->live()
                        ->visible(fn (Get $get): bool => ! $this->isLiteralType($get('type')) && $relationshipOptions !== [])
                        ->validationMessages(['in' => __('data-lens::data-lens.validation.invalid_relationship')])
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($modelClass, $savedPaths): void {
                            $error = match (true) {
                                $modelClass === null || blank($value) => null,
                                is_string($value) => $this->pathError($modelClass, $value, $savedPaths),
                                default => __('data-lens::data-lens.validation.invalid_relationship'),
                            };

                            if ($error !== null) {
                                $fail($error);
                            }
                        })
                        ->afterStateUpdated(fn (Set $set): mixed => $set('field', null)),

                    Select::make('field')
                        ->label(__('data-lens::data-lens.columns.fallback.source_field'))
                        ->options(fn (Get $get): array => $this->getSourceFieldOptions($get, $modelClass, $savedSources))
                        ->columnSpan(['lg' => $relationshipOptions === [] ? 10 : 5])
                        ->searchable()
                        ->visible(fn (Get $get): bool => ! $this->isLiteralType($get('type')))
                        ->required(fn (Get $get): bool => ! $this->isLiteralType($get('type')))
                        ->validationMessages(['in' => __('data-lens::data-lens.validation.invalid_field')])
                        // The relationship select is hidden, and so never validated, once no relationship is offered.
                        ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $modelClass, $savedPaths): void {
                            if ($modelClass !== null && is_string($value) && $value !== '') {
                                $this->validateSource($modelClass, $get('relationship'), $value, $savedPaths, $fail);
                            }
                        }),

                    TextInput::make('literal')
                        ->label(__('data-lens::data-lens.columns.fallback.source_literal'))
                        ->placeholder(__('data-lens::data-lens.columns.fallback.source_literal_placeholder'))
                        ->columnSpan(['lg' => 10])
                        ->visible(fn (Get $get): bool => $this->isLiteralType($get('type')))
                        ->required(fn (Get $get): bool => $this->isLiteralType($get('type'))),
                ])
                ->columns(['lg' => 12])
                ->live(),

            Toggle::make('treat_blank_as_missing')
                ->label(__('data-lens::data-lens.columns.fallback.treat_blank'))
                ->helperText(__('data-lens::data-lens.columns.fallback.treat_blank_help'))
                ->default(true),

            TextEntry::make('fallback_preview')
                ->label(__('data-lens::data-lens.columns.preview'))
                ->state(fn (Get $get): HtmlString => $this->renderPreview($get, $modelClass, $relationshipOptions)),
        ];
    }

    /**
     * A Select backed by an enum class hands back the enum instance, not its
     * backing value, so a plain string comparison silently never matches.
     */
    private function isLiteralType(mixed $type): bool
    {
        if ($type instanceof FallbackSourceType) {
            return $type === FallbackSourceType::LITERAL;
        }

        return $type === FallbackSourceType::LITERAL->value;
    }

    private function renderPreview(Get $get, ?string $modelClass, array $relationshipOptions): HtmlString
    {
        $sources = $get('sources');

        if (! is_array($sources) || $sources === []) {
            return new HtmlString(
                '<span class="text-sm text-gray-500 italic">'
                . e(__('data-lens::data-lens.columns.fallback.preview_empty'))
                . '</span>'
            );
        }

        $parts = array_map(e(...), $this->describeSources($sources, $modelClass, $relationshipOptions));

        if ($parts === []) {
            return new HtmlString(
                '<span class="text-sm text-gray-500 italic">'
                . e(__('data-lens::data-lens.columns.fallback.preview_empty'))
                . '</span>'
            );
        }

        return new HtmlString(
            '<div class="text-sm font-medium text-primary-600 dark:text-primary-400">'
            . implode(' <span class="text-gray-400">&rarr;</span> ', $parts)
            . '</div>'
        );
    }

    /**
     * @param  array<int, mixed>  $sources
     * @param  array<string, string>  $relationshipOptions
     * @return array<int, string>
     */
    private function describeSources(array $sources, ?string $modelClass, array $relationshipOptions): array
    {
        $parts = [];

        foreach ($sources as $source) {
            if (! is_array($source)) {
                continue;
            }

            if ($this->isLiteralType($source['type'] ?? FallbackSourceType::COLUMN->value)) {
                $literal = $source['literal'] ?? '';

                if ($literal !== '') {
                    $parts[] = '"' . $literal . '"';
                }

                continue;
            }

            $field = $source['field'] ?? null;

            if (! $field) {
                continue;
            }

            $relationship = $source['relationship'] ?? null;
            $fieldOptions = $this->fieldOptionsFor($modelClass, $relationship);
            $label = $fieldOptions[$field] ?? $field;

            $parts[] = $relationship
                ? $this->describePath($relationship, $relationshipOptions) . '.' . $label
                : $label;
        }

        return $parts;
    }

    /**
     * @param  array<string, string>  $relationshipOptions
     */
    private function describePath(string $relationship, array $relationshipOptions): string
    {
        if (isset($relationshipOptions[$relationship])) {
            return $relationshipOptions[$relationship];
        }

        return collect(RelationshipPathSegment::decodedPath($relationship))
            ->map(fn (array $segment): string => ModelService::createLabelFromRelationship($segment[0])
                . ($segment[1] === null ? '' : ' → ' . ModelLabelResolver::singular($segment[1])))
            ->implode('.');
    }

    private function relationshipConfigAction(?string $modelClass): RelationshipConfigAction
    {
        return new RelationshipConfigAction($modelClass, onlyToOne: true, dependentFields: ['field']);
    }

    /**
     * @return array<int, string>
     */
    private function savedPaths(Get $get): array
    {
        return collect($get('fallback')['sources'] ?? [])
            ->pluck('relationship')
            ->filter(fn (mixed $path): bool => is_string($path) && $path !== '')
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $savedPaths
     */
    private function pathError(string $modelClass, string $path, array $savedPaths): ?string
    {
        if (! ModelService::isRelationshipAllowed($modelClass, $path) || ! ModelService::isToOnePath($modelClass, $path)) {
            return __('data-lens::data-lens.validation.invalid_relationship');
        }

        // A path already in the saved chain is accepted on any row, so a lower limit or a changed
        // relation does not block other edits. One that no longer reads is reported after saving.
        if (in_array($path, $savedPaths, true)) {
            return null;
        }

        if (RelationshipConfigAction::exceedsMaxDepth($path)) {
            return __('data-lens::data-lens.validation.relationship_too_deep', ['depth' => RelationshipConfigAction::maxDepth()]);
        }

        return RelationColumnExpressionCompiler::compileKey(app($modelClass), $path) instanceof CompiledExpression
            ? null
            : __('data-lens::data-lens.validation.unreadable_relationship');
    }

    private function getModelClass(Get $get): ?string
    {
        $modelClass = $get('../../data_model');

        return $modelClass && class_exists($modelClass) ? $modelClass : null;
    }

    /**
     * The `field` select sits inside the repeater, so it reads the relationship
     * of its own row rather than the one captured when the schema was built.
     */
    private function getSourceFieldOptions(Get $get, ?string $modelClass, array $savedSources): array
    {
        $relationship = $get('relationship');
        $options = $this->fieldOptionsFor($modelClass, $relationship);

        // A field saved before it was held to this rule stays until someone picks another one.
        $savedFields = collect($savedSources)
            ->filter(fn (mixed $source): bool => is_array($source) && (string) ($source['relationship'] ?? '') === (string) $relationship)
            ->pluck('field')
            ->filter(fn (mixed $field): bool => is_string($field))
            ->flip()
            ->all();

        return array_intersect_key($options, $this->offeredOptionsFor($modelClass, $relationship) + $savedFields);
    }

    /**
     * @return array<string, string>
     */
    private function offeredOptionsFor(?string $modelClass, mixed $relationship): array
    {
        $path = is_string($relationship) ? $relationship : '';
        $owner = $modelClass === null || $path === ''
            ? $modelClass
            : ModelService::getClassFromRelationship($modelClass, $path);

        if ($owner === null) {
            return [];
        }

        return $this->offeredOptions["{$modelClass}:{$path}"] ??= (function () use ($modelClass, $path, $owner): array {
            $options = $this->fieldOptionsFor($modelClass, $path);

            return array_intersect_key($options, array_flip(FallbackSourceDisplay::offeredFields($owner, array_keys($options))));
        })();
    }

    private function fieldOptionsFor(?string $modelClass, mixed $relationship): array
    {
        if ($modelClass === null) {
            return [];
        }

        if (! is_string($relationship) || $relationship === '') {
            return ModelService::getModelFields($modelClass);
        }

        $relatedModel = ModelService::getClassFromRelationship($modelClass, $relationship);

        if (in_array($relatedModel, [null, '', '0'], true)) {
            return [];
        }

        // A related model's virtual columns cannot be compiled, see FallbackExpressionCompiler.
        return array_filter(
            ModelService::getModelFields($relatedModel),
            fn (string $field): bool => ! ModelService::isVirtualColumn($field),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @param  array<int, string>  $savedPaths
     */
    private function validateSource(string $modelClass, mixed $relationship, string $field, array $savedPaths, Closure $fail): void
    {
        if (! is_string($relationship) || $relationship === '') {
            if (! ModelService::isFieldAllowed($modelClass, $field)) {
                $fail(__('data-lens::data-lens.validation.invalid_field'));
            }

            return;
        }

        $pathError = $this->pathError($modelClass, $relationship, $savedPaths);

        if ($pathError !== null) {
            $fail($pathError);

            return;
        }

        $relatedModel = ModelService::getClassFromRelationship($modelClass, $relationship);

        if ($relatedModel === null || ModelService::isVirtualColumn($field) || ! ModelService::isFieldAllowed($relatedModel, $field)) {
            $fail(__('data-lens::data-lens.validation.invalid_field'));
        }
    }

    private function getRelationshipOptions(?string $modelClass): array
    {
        if ($modelClass === null) {
            return [];
        }

        return MorphTargetResolver::expandMorphRelations(
            $modelClass,
            ModelService::getRelationships($modelClass, 'singular'),
        );
    }

    private function getMountData(Get $get): array
    {
        $fallback = $get('fallback');

        if (! is_array($fallback) || empty($fallback['sources'])) {
            // A brand-new fallback column carries a generated `fb_<hash>` field
            // name, which is an internal id rather than a real column — seeding
            // it as the first source would offer the user nonsense. Only seed
            // when the column was promoted from a real field the picker offers.
            $currentField = (string) $get('field');
            $seedField = array_key_exists($currentField, $this->offeredOptionsFor($this->getModelClass($get), null)) ? $currentField : null;

            return [
                'sources' => [
                    ['type' => FallbackSourceType::COLUMN->value, 'relationship' => null, 'field' => $seedField, 'literal' => null],
                    ['type' => FallbackSourceType::COLUMN->value, 'relationship' => null, 'field' => null, 'literal' => null],
                ],
                'treat_blank_as_missing' => true,
            ];
        }

        return [
            'sources' => $fallback['sources'],
            'treat_blank_as_missing' => $fallback['treat_blank_as_missing'] ?? true,
        ];
    }

    private function handleFormSubmission(array $data, Get $get, Set $set): void
    {
        $sources = collect($data['sources'] ?? [])
            ->filter(function (array $source): bool {
                if ($this->isLiteralType($source['type'] ?? null)) {
                    return trim((string) ($source['literal'] ?? '')) !== '';
                }

                return ! empty($source['field']);
            })
            ->map(fn (array $source): array => [
                'type' => $this->isLiteralType($source['type'] ?? null)
                    ? FallbackSourceType::LITERAL->value
                    : FallbackSourceType::COLUMN->value,
                'field' => $source['field'] ?? null,
                'literal' => isset($source['literal']) ? trim((string) $source['literal']) : null,
                'relationship' => $this->isLiteralType($source['type'] ?? null)
                    ? null
                    : (empty($source['relationship']) ? null : $source['relationship']),
            ])
            ->values()
            ->all();

        // minItems counts rows, not usable sources: two rows where one was left
        // blank still leaves a chain with nothing to fall back to.
        if (count($sources) < 2) {
            Notification::make()
                ->title(__('data-lens::data-lens.columns.fallback.needs_two_sources'))
                ->danger()
                ->send();

            return;
        }

        $definition = [
            'sources' => $sources,
            'treat_blank_as_missing' => (bool) ($data['treat_blank_as_missing'] ?? true),
        ];

        $set('fallback', $definition);

        Notification::make()
            ->title(__('data-lens::data-lens.columns.fallback.saved'))
            ->success()
            ->send();

        $this->warnAboutUnresolvableSources($definition, $this->getModelClass($get));
    }

    /**
     * A source that will not compile is dropped from the chain at query time,
     * quietly changing what the column shows. Say so at the moment it is saved
     * rather than leaving the author to notice a wrong value in the report.
     */
    private function warnAboutUnresolvableSources(array $definition, ?string $modelClass): void
    {
        if ($modelClass === null) {
            return;
        }

        $unresolvable = FallbackExpressionCompiler::unresolvableSources(
            FallbackDefinition::from($definition),
            app($modelClass),
        );

        if ($unresolvable === []) {
            return;
        }

        $described = array_map(
            fn (FallbackSourceData $source): string => $source->relationship
                ? $this->describePath($source->relationship, []) . '.' . $source->field
                : (string) $source->field,
            $unresolvable,
        );

        Notification::make()
            ->title(__('data-lens::data-lens.columns.fallback.unresolvable_sources'))
            ->body(__('data-lens::data-lens.columns.fallback.unresolvable_sources_body', [
                'sources' => implode(', ', $described),
            ]))
            ->warning()
            ->persistent()
            ->send();
    }

    private function getEffectiveClassification(Get $get): string
    {
        $settings = $get('settings');

        if (is_array($settings) && isset($settings['classification'])) {
            return $settings['classification'];
        }

        return $get('classification') ?? ColumnClassification::SIMPLE->value;
    }
}
