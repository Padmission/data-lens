<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Form;

use Closure;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Actions as ActionsComponent;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Size;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Livewire\Component as LivewireComponent;
use Padmission\DataLens\Columns\Form\Builders\FormFieldBuilder;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\RelationshipValidator;
use Padmission\DataLens\Support\MorphTargetResolver;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Support\Utils;

class FormColumnsBuilder
{
    public const string FIELD_COLUMNS = 'columns';

    public const string FIELD_CLASSIFICATION = 'classification';

    public const string FIELD_RELATIONSHIP = 'relationship';

    public const string FIELD_FIELD = 'field';

    public const string FIELD_TYPE = 'type';

    public const string FIELD_LABEL = 'label';

    public const string FIELD_FORMAT = 'format';

    public const string FIELD_AGGREGATE_FUNCTION = 'aggregate_function';

    public const string FIELD_AGGREGATE_FILTERS = 'aggregate_filters';

    public const string FIELD_DATA_MODEL = '../../data_model';

    public function __construct(
        private readonly FormFieldBuilder $formFieldBuilder,
        private readonly ModelService $modelService,
        private readonly RelationshipValidator $relationshipValidator,
        private readonly RelationshipConfigAction $relationshipConfigAction,
        private readonly AliasConfigAction $aliasConfigAction,
        private readonly AggregateConfigAction $aggregateConfigAction,
        private readonly FormatConfigAction $formatConfigAction,
        private readonly CalculatedFieldConfigAction $calculatedFieldConfigAction,
        private readonly FallbackConfigAction $fallbackConfigAction,
    ) {}

    /**
     * Create a new instance of the builder
     */
    public static function make(): self
    {
        return Container::getInstance()->make(self::class);
    }

    /**
     * Static facade method to maintain backward compatibility.
     * This delegates to an instance method.
     *
     * @param  class-string<Model>|null  $modelClass  The fully qualified model class name
     * @return Repeater The configured table repeater component
     *
     * @throws Exception
     */
    public static function build(?string $modelClass = null): Grid
    {
        return self::make()->buildForm($modelClass);
    }

    /**
     * Build a Repeater form component for configuring report columns.
     *
     * @param  class-string<Model>|null  $modelClass  The fully qualified model class name
     * @return Repeater The configured table repeater component
     */
    public function buildForm(?string $modelClass = null): Grid
    {
        return Grid::make()
            ->columnSpanFull()
            ->schema([
                Repeater::make(self::FIELD_COLUMNS)
                    ->columnSpanFull()
                    ->label(__('data-lens::data-lens.columns.report_columns'))
                    ->addActionLabel(__('data-lens::data-lens.columns.add_column'))
                    ->defaultItems(1)
                    ->reorderable()
                    ->addable(false)
                    ->table($this->getTableHeaders())
                    ->schema($this->getFormSchema($modelClass))
                    ->required()
                    ->minItems(1)
                    ->visible(fn (Get $get): bool => (bool) $get('data_model')),
                Grid::make()
                    ->columnSpanFull()
                    ->columns(5)
                    ->schema([
                        $this->buildAddSimpleColumnAction(),
                        $this->buildAddAggregateColumnAction(),
                        $this->buildAddCalculatedColumnAction(),
                        $this->buildAddFallbackColumnAction(),
                    ])->visible(fn (Get $get): bool => (bool) $get('data_model')),
            ]);

    }

    private function getTableHeaders(): array
    {
        return [
            TableColumn::make(__('data-lens::data-lens.columns.relationship'))->width('30%'),
            TableColumn::make(__('data-lens::data-lens.columns.field_required'))->width('25%'),
            TableColumn::make(__('data-lens::data-lens.columns.type_required'))->width('20%'),
            TableColumn::make(__('data-lens::data-lens.columns.label_required'))->width('25%'),
        ];
    }

    private function getFormSchema(?string $modelClass): array
    {
        return [
            Grid::make(1)->schema([
                $this->buildRelationshipSelector($modelClass),
                $this->buildCalculatedRelationshipPlaceholder(),
                $this->buildFallbackRelationshipPlaceholder(),
            ]),
            Grid::make(1)->schema([
                $this->buildFieldSelector($modelClass),
                $this->buildCalculatedFieldPlaceholder(),
                $this->buildFallbackSourcesTrigger(),
            ]),
            $this->buildTypeSelector(),
            $this->buildLabelInput(),
            $this->buildFormatField(),
            ...$this->buildHiddenFields($modelClass),
        ];
    }

    private function buildCalculatedRelationshipPlaceholder(): Placeholder
    {
        return Placeholder::make('_calc_rel_placeholder')
            ->label('')
            ->content(fn (Get $get): HtmlString => new HtmlString(
                '<style>
                    .calc-rel-placeholder {
                        display: flex;
                        align-items: center;
                        justify-content: center;
                        height: 2.5rem;
                        padding: 0.5rem 0.75rem;
                        font-size: 0.875rem;
                        color: rgb(55, 65, 81);
                        background-color: rgb(249, 250, 251);
                        border: 1px solid rgb(209, 213, 219);
                        border-radius: 0.5rem;
                    }
                    .dark .calc-rel-placeholder {
                        color: rgb(209, 213, 219);
                        background-color: rgb(36, 36, 38);
                        border-color: rgb(69, 69, 72);
                    }
                    .calc-rel-placeholder svg {
                        width: 1rem;
                        height: 1rem;
                        margin-right: 0.5rem;
                    }
                    .calc-rel-placeholder span {
                        font-weight: 500;
                    }
                </style>
                <div class="calc-rel-placeholder">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                    </svg>
                    <span>' . __('data-lens::data-lens.columns.calculated_placeholder') . '</span>
                </div>'
            ))
            ->helperText(new HtmlString('&nbsp;'))
            ->visible(function (Get $get): bool {
                $classification = $this->getEffectiveClassification($get);

                return $classification === ColumnClassification::CALCULATED->value;
            });
    }

    private function buildFallbackRelationshipPlaceholder(): TextEntry
    {
        return TextEntry::make('_fallback_rel_placeholder')
            ->hiddenLabel()
            ->state(fn (Get $get): HtmlString => new HtmlString(
                '<style>
                    .fallback-rel-placeholder {
                        display: flex;
                        align-items: center;
                        justify-content: center;
                        height: 2.5rem;
                        padding: 0.5rem 0.75rem;
                        font-size: 0.875rem;
                        color: rgb(55, 65, 81);
                        background-color: rgb(249, 250, 251);
                        border: 1px solid rgb(209, 213, 219);
                        border-radius: 0.5rem;
                    }
                    .dark .fallback-rel-placeholder {
                        color: rgb(209, 213, 219);
                        background-color: rgb(36, 36, 38);
                        border-color: rgb(69, 69, 72);
                    }
                    .fallback-rel-placeholder svg {
                        width: 1rem;
                        height: 1rem;
                        margin-right: 0.5rem;
                    }
                    .fallback-rel-placeholder span {
                        font-weight: 500;
                    }
                </style>
                <div class="fallback-rel-placeholder">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4.5h14.25M3 9h9.75M3 13.5h9.75m4.5-4.5v12m0 0-3.75-3.75M17.25 21 21 17.25" />
                    </svg>
                    <span>' . __('data-lens::data-lens.columns.fallback_placeholder') . '</span>
                </div>'
            ))
            ->helperText(new HtmlString('&nbsp;'))
            ->visible(function (Get $get): bool {
                $classification = $this->getEffectiveClassification($get);

                return $classification === ColumnClassification::FALLBACK->value;
            });
    }

    /**
     * The labeled entry point for fallback sources, occupying the Field cell.
     * Without it that cell renders empty and nothing on the row says where the
     * sources are chosen.
     */
    private function buildFallbackSourcesTrigger(): ActionsComponent
    {
        return ActionsComponent::make([
            $this->fallbackConfigAction->buildInlineTrigger(),
        ])
            ->fullWidth()
            ->belowContent(function (Get $get): HtmlString | string {
                $count = $this->fallbackConfigAction->storedSourceCount($get);

                if ($count === 0) {
                    return new HtmlString('&nbsp;');
                }

                return trans_choice('data-lens::data-lens.columns.fallback.selected_sources', $count, ['count' => $count]);
            });
    }

    private function buildCalculatedFieldPlaceholder(): Placeholder
    {
        return Placeholder::make('_calc_field_placeholder')
            ->label('')
            ->content(fn (Get $get): HtmlString => $this->getCalculatedExpression($get))
            ->helperText(new HtmlString('&nbsp;'))
            ->visible(function (Get $get): bool {
                $classification = $this->getEffectiveClassification($get);

                return $classification === ColumnClassification::CALCULATED->value;
            });
    }

    private function getCalculatedExpression(Get $get): HtmlString
    {
        $calculatedExpression = $get('calculated_expression');

        if (empty($calculatedExpression)) {
            return new HtmlString(
                '<div class="flex items-center justify-center h-10 px-3 py-2 text-sm text-gray-500 bg-gray-50 border border-dashed border-gray-300 rounded-lg dark:bg-gray-800 dark:border-gray-600 dark:text-gray-400">
                    <span class="italic">&nbsp;</span>
                </div>'
            );
        }

        $leftOperand = $calculatedExpression['left_operand'] ?? null;
        $operation = $calculatedExpression['operation'] ?? null;
        $rightOperand = $calculatedExpression['right_operand'] ?? null;

        if ($leftOperand && $operation && $rightOperand) {
            $operationSymbol = match ($operation) {
                'add' => '+',
                'subtract' => '−',
                'multiply' => '×',
                'divide' => '÷',
                default => $operation,
            };

            return new HtmlString(
                '<div class="flex items-center justify-center h-10 px-3 py-2 text-sm font-mono font-medium text-primary-700 bg-primary-50 border border-primary-200 rounded-lg dark:bg-primary-950 dark:border-primary-800 dark:text-primary-300">
                    ' . e($leftOperand) . ' <span class="mx-2">' . e($operationSymbol) . '</span> ' . e($rightOperand) . '
                </div>'
            );
        }

        return new HtmlString(
            '<div class="flex items-center justify-center h-10 px-3 py-2 text-sm text-gray-500 bg-gray-50 border border-dashed border-gray-300 rounded-lg dark:bg-gray-800 dark:border-gray-600 dark:text-gray-400">
                <span class="italic">&nbsp;</span>
            </div>'
        );
    }

    private function buildFieldSelector(?string $modelClass): Select
    {
        return $this->formFieldBuilder->buildFieldSelector($modelClass)
            ->helperText(new HtmlString('&nbsp;'))
            ->visible(function (Get $get): bool {
                $classification = $this->getEffectiveClassification($get);

                return ! in_array($classification, [
                    ColumnClassification::CALCULATED->value,
                    ColumnClassification::FALLBACK->value,
                ], true);
            });
    }

    private function buildTypeSelector(): Select
    {
        return $this->formFieldBuilder->buildTypeSelector()
            ->helperText(new HtmlString('&nbsp;'))
            ->suffixActions([
                $this->formatConfigAction->build(),
            ]);
    }

    private function buildFormatField(): Hidden
    {
        return Hidden::make(self::FIELD_FORMAT)
            ->rules(ColumnValidationRules::formatRules())
            ->default([])
            ->dehydrated(true);
    }

    private function buildHiddenFields(?string $modelClass): array
    {
        return [
            $this->buildHiddenLabelModifiedFlag(),
            $this->buildHiddenClassificationField($modelClass),
            $this->buildHiddenAggregateFunction(),
            Hidden::make('settings.aggregate_filters')->default([]),
            Hidden::make('settings.classification')->default(ColumnClassification::SIMPLE->value),
            Hidden::make('settings.aggregate_filters_logic_operator')->default('and'),
            Hidden::make('calculated_expression')->default([]),
            // Null rather than `[]`: this input sits on every column row, and only a
            // fallback column ever fills it. FallbackDefinition requires `sources`,
            // so an empty array breaks hydration for the whole report.
            // An excluded source is refused by the modal's selects and compiles to NULL at render
            // time. A rule here would lock the report with an error Filament never renders.
            Hidden::make('fallback')->default(null)->dehydrated(true),
            ...$this->buildHiddenAliasFields(),
        ];
    }

    /**
     * Build the action to add a new column.
     */
    private function buildAddSimpleColumnAction(): Action
    {
        return Action::make('addSimpleColumn')
            ->size(Size::Small)
            ->label(__('data-lens::data-lens.columns.add_simple_column'))
            ->tooltip(__('data-lens::data-lens.columns.add_simple_column_tooltip'))
            ->outlined()
            ->color('gray')
            ->icon('heroicon-o-plus-circle')
            ->action(function (Grid $component): void {
                $component = $component->getContainer()->getComponent(self::FIELD_COLUMNS);

                $newUuid = $component->generateUuid();

                $items = $component->getRawState();

                if ($newUuid) {
                    $items[$newUuid] = [];
                } else {
                    $items[] = [];
                }

                $component->rawState($items);

                $component->getChildSchema($newUuid ?? array_key_last($items))->fill();

                $component->collapsed(false, shouldMakeComponentCollapsible: false);

                $component->callAfterStateUpdated();

                $component->partiallyRender();
            });
    }

    private function buildAddAggregateColumnAction(): Action
    {
        return Action::make('addAggregateColumn')
            ->size(Size::Small)
            ->outlined()
            ->color('gray')
            ->icon('heroicon-o-chart-bar')
            ->label(__('data-lens::data-lens.columns.add_aggregate_column'))
            ->tooltip(__('data-lens::data-lens.columns.add_aggregate_column_tooltip'))
            ->visible(Utils::isAggregateColumnsEnabled())
            ->action(function (Grid $component): void {
                $component = $component->getContainer()->getComponent(self::FIELD_COLUMNS);

                $newUuid = $component->generateUuid();
                $items = $component->getState();
                $items[$newUuid] = $this->getDefaultAggregateColumnState();
                $component->state($items);
            });
    }

    private function getDefaultAggregateColumnState(): array
    {
        return [
            self::FIELD_CLASSIFICATION => ColumnClassification::AGGREGATE->value,
            self::FIELD_RELATIONSHIP => null,
            self::FIELD_FIELD => null,
            self::FIELD_TYPE => null,
            self::FIELD_LABEL => null,
            self::FIELD_FORMAT => [],
            self::FIELD_AGGREGATE_FUNCTION => null,
            'settings' => [
                'classification' => ColumnClassification::AGGREGATE->value,
                'aggregate_filters' => [],
            ],
        ];
    }

    private function buildAddCalculatedColumnAction(): Action
    {
        return Action::make('addCalculatedColumn')
            ->size(Size::Small)
            ->outlined()
            ->color('gray')
            ->icon('heroicon-o-calculator')
            ->label(__('data-lens::data-lens.columns.add_calculated_column'))
            ->tooltip(__('data-lens::data-lens.columns.add_calculated_column_tooltip'))
            ->action(function (Grid $component): void {
                $component = $component->getContainer()->getComponent(self::FIELD_COLUMNS);

                $newUuid = $component->generateUuid();
                $items = $component->getState();
                $items[$newUuid] = $this->getDefaultCalculatedColumnState();
                $component->state($items);
            });
    }

    private function buildAddFallbackColumnAction(): Action
    {
        return Action::make('addFallbackColumn')
            ->size(Size::Small)
            ->outlined()
            ->color('gray')
            ->icon('heroicon-o-bars-arrow-down')
            ->label(__('data-lens::data-lens.columns.add_fallback_column'))
            ->tooltip(__('data-lens::data-lens.columns.add_fallback_column_tooltip'))
            ->action(function (Grid $component, LivewireComponent $livewire): void {
                $component = $component->getContainer()->getComponent(self::FIELD_COLUMNS);

                $newUuid = $component->generateUuid();
                $items = $component->getState();
                $items[$newUuid] = $this->getDefaultFallbackColumnState();
                $component->state($items);

                // Choosing sources is the only meaningful next step, so open the
                // configuration straight away instead of leaving the user to
                // discover the trigger. The new row is appended, so its trigger
                // is the last one in the DOM; the retry loop covers the morph.
                $livewire->js(<<<'JS'
                    (() => {
                        let tries = 0;
                        const timer = setInterval(() => {
                            const triggers = document.querySelectorAll('[data-fallback-config-trigger]');
                            const last = triggers[triggers.length - 1];
                            if (last || ++tries > 20) {
                                clearInterval(timer);
                                last?.click();
                            }
                        }, 150);
                    })();
                    JS);
            });
    }

    private function getDefaultFallbackColumnState(): array
    {
        return [
            self::FIELD_CLASSIFICATION => ColumnClassification::FALLBACK->value,
            self::FIELD_RELATIONSHIP => null,
            self::FIELD_FIELD => 'fb_' . uniqid(),
            self::FIELD_TYPE => ColumnType::TEXT->value,
            self::FIELD_LABEL => __('data-lens::data-lens.columns.fallback_default_label'),
            self::FIELD_FORMAT => [],
            'fallback' => null,
            'settings' => [
                'classification' => ColumnClassification::FALLBACK->value,
            ],
        ];
    }

    private function getDefaultCalculatedColumnState(): array
    {
        return [
            self::FIELD_CLASSIFICATION => ColumnClassification::CALCULATED->value,
            self::FIELD_RELATIONSHIP => null,
            self::FIELD_FIELD => 'calculated_' . uniqid(),
            self::FIELD_TYPE => ColumnType::NUMBER->value,
            self::FIELD_LABEL => __('data-lens::data-lens.columns.calculated_field_default_label'),
            self::FIELD_FORMAT => [],
            'calculated_expression' => [],
            'settings' => [
                'classification' => ColumnClassification::CALCULATED->value,
            ],
        ];
    }

    private function buildLabelInput(): TextInput
    {
        return TextInput::make(self::FIELD_LABEL)
            ->required()
            ->helperText(new HtmlString('&nbsp;'))
            ->live(onBlur: true)
            ->rules(ColumnValidationRules::labelRules())
            // Carried by the label rather than the hidden `fallback` field:
            // Filament renders no error message for a Hidden component, so the
            // save was silently refused with nothing on screen. The label is the
            // only visible input on a fallback row, so the message surfaces on
            // the row the user has to fix.
            ->rules([
                fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                    if ($this->getEffectiveClassification($get) !== ColumnClassification::FALLBACK->value) {
                        return;
                    }

                    $fallback = $get('fallback');

                    if (! is_array($fallback) || empty($fallback['sources'])) {
                        $fail(__('data-lens::data-lens.columns.fallback.no_sources'));
                    }
                },
            ])
            ->prefixIcon(function (Get $get): string {
                $classification = $this->getEffectiveClassification($get);

                if ($classification === ColumnClassification::AGGREGATE->value) {
                    return 'heroicon-o-chart-bar';
                }

                if ($classification === ColumnClassification::CALCULATED->value) {
                    return 'heroicon-o-calculator';
                }

                if ($classification === ColumnClassification::FALLBACK->value) {
                    return 'heroicon-o-bars-arrow-down';
                }

                return 'heroicon-o-document';
            })
            ->suffixActions([
                $this->aliasConfigAction->build(),
                $this->calculatedFieldConfigAction->buildWithFormContext(),
            ])
            ->dehydrated(true)
            ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                // Mark that user has manually edited the label
                $set('_has_modified_label', true);
            });
    }

    private function buildHiddenLabelModifiedFlag(): Hidden
    {
        return Hidden::make('_has_modified_label')
            ->default(false)
            ->dehydrated(false)
            ->reactive();
    }

    private function buildHiddenClassificationField(?string $modelClass): Hidden
    {
        return Hidden::make(self::FIELD_CLASSIFICATION)
            ->default(ColumnClassification::SIMPLE->value)
            ->dehydrated(true)
            ->rules(ColumnValidationRules::classificationRules())
            ->afterStateHydrated(function (Get $get, Set $set, ?string $state) use ($modelClass): void {
                // Check if we have a classification stored in settings
                $settings = $get('settings');

                if ($settings && isset($settings['classification'])) {
                    // Use the classification from settings
                    $set(self::FIELD_CLASSIFICATION, $settings['classification']);
                    $state = $settings['classification'];
                }

                // Columns saved before classifications existed have none. Fill
                // in what the rest of Data Lens already treats them as, so the
                // report can be saved again.
                if (blank($state)) {
                    $state = filled($get('aggregate_function'))
                        ? ColumnClassification::AGGREGATE->value
                        : ColumnClassification::SIMPLE->value;
                    $set(self::FIELD_CLASSIFICATION, $state);
                }

                $this->validateRelationshipForClassification($get, $set, $state, $modelClass);

                // Ensure classification is also saved to settings
                $set('settings.classification', $state);
            })
            ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                // Update the settings when the classification changes
                $set('settings.classification', $state);
            });
    }

    private function validateRelationshipForClassification(Get $get, Set $set, ?string $state, ?string $modelClass): void
    {
        $relationship = $get(self::FIELD_RELATIONSHIP);
        if (! $relationship) {
            return;
        }

        $dataModel = $get(self::FIELD_DATA_MODEL) ?? $modelClass;
        if (! $dataModel) {
            return;
        }

        // Columns saved before classifications existed have none; they are
        // simple columns, the same as this field's default.
        $classification = ColumnClassification::tryFrom((string) $state) ?? ColumnClassification::SIMPLE;
        $isValid = $this->relationshipValidator->validateForClassification(
            $relationship,
            $dataModel,
            $classification
        );

        if (! $isValid) {
            $this->resetRelationshipFields($set);
        }
    }

    private function resetRelationshipFields(Set $set): void
    {
        $set(self::FIELD_RELATIONSHIP, null);
        $set(self::FIELD_FIELD, null);
        $set(self::FIELD_TYPE, null);
        $set(self::FIELD_LABEL, null);
        $set(self::FIELD_AGGREGATE_FUNCTION, null);
        $set(self::FIELD_AGGREGATE_FILTERS, []);
    }

    private function buildRelationshipSelector(?string $modelClass): Select
    {
        return
            Select::make(self::FIELD_RELATIONSHIP)
                ->label('')
                ->placeholder(__('data-lens::data-lens.columns.select_relationship'))
                ->searchable()
                ->helperText(function (Get $get) {
                    $relationship = $get(self::FIELD_RELATIONSHIP);
                    $classification = $this->getEffectiveClassification($get);
                    $aggregateFunction = $get(self::FIELD_AGGREGATE_FUNCTION);

                    // Show warning for aggregate columns without aggregate function
                    if ($classification === ColumnClassification::AGGREGATE->value &&
                        $relationship &&
                        ! $aggregateFunction) {
                        return '⚠️ ' . __('data-lens::data-lens.columns.aggregation_warning');
                    }

                    return $relationship
                        ? __('data-lens::data-lens.columns.selected_relationship', [
                            'relationship' => RelationshipPathSegment::describe($relationship),
                        ])
                        : __('data-lens::data-lens.columns.select_relationship_placeholder');
                })
                ->reactive()
                ->suffixActions([
                    $this->relationshipConfigAction->build(),
                    $this->aggregateConfigAction->build(),
                ])
                ->options(fn (Get $get): array => $this->getFilteredRelationships($get, $modelClass))
                ->getOptionLabelUsing(fn (mixed $value): string => RelationshipPathSegment::shortLabel((string) $value))
                ->rules(ColumnValidationRules::relationshipRules())
                ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $modelClass): void {
                    if (! is_string($value) || $value === '') {
                        return;
                    }

                    $actualModel = $get(self::FIELD_DATA_MODEL) ?? $modelClass;

                    if (! is_string($actualModel) || $actualModel === '') {
                        return;
                    }

                    if (! ModelService::isRelationshipAllowed($actualModel, $value)) {
                        $fail(__('data-lens::data-lens.validation.invalid_relationship'));
                    }
                })
                ->visible(function (Get $get): bool {
                    $classification = $this->getEffectiveClassification($get);

                    return ! in_array($classification, [
                        ColumnClassification::CALCULATED->value,
                        ColumnClassification::FALLBACK->value,
                    ], true);
                })
                ->afterStateUpdated(function (Set $set): void {
                    // Reset dependent fields when relationship changes
                    $this->formFieldBuilder->resetDependentFields($set);
                });
    }

    /**
     * Get filtered relationships for display in the relationship selector.
     * This gets first-level relationships only; deeper levels are configured via modal.
     */
    private function getFilteredRelationships(Get $get, ?string $modelClass): array
    {
        $actualModelClass = $get(self::FIELD_DATA_MODEL) ?? $modelClass;
        if (! $actualModelClass) {
            return [];
        }

        $classification = $this->getEffectiveClassification($get);

        $type = $classification === ColumnClassification::AGGREGATE->value ? 'plural' : 'singular';
        $relationships = $this->modelService->getRelationships($actualModelClass, $type);

        return MorphTargetResolver::expandMorphRelations($actualModelClass, $relationships);
    }

    private function getEffectiveClassification(Get $get): string
    {
        $classification = $get(self::FIELD_CLASSIFICATION);
        $settings = $get('settings');

        // If settings has classification, it takes precedence
        if ($settings && isset($settings['classification'])) {
            $classification = $settings['classification'];
        }

        return $classification ?? ColumnClassification::SIMPLE->value;
    }

    private function buildHiddenAggregateFunction(): Hidden
    {
        return Hidden::make(self::FIELD_AGGREGATE_FUNCTION)
            ->dehydrated(true)
            ->rules(ColumnValidationRules::aggregateFunctionRules())
            ->required(function (Get $get): bool {
                $classification = $this->getEffectiveClassification($get);

                return $classification === ColumnClassification::AGGREGATE->value;
            });
    }

    private function buildHiddenAliasFields(): array
    {
        return [
            Hidden::make('alias')
                ->dehydrated(true),
        ];
    }
}
