<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Builder\ReportDefinition;
use Padmission\DataLens\Builder\ReportDefinitionValidator;
use Padmission\DataLens\Contracts\FilterAllowlist;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Filters\Allowlist\ModelFilterAllowlist;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Tests\Fixtures\Filters\PostFilterAllowlist;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\CustomReport as HostCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\CustomReportSchedule as HostCustomReportSchedule;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetB;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\PostWithGuardedAttributes;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithReports;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataContainer;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->setBasePath(dirname(__DIR__, 3));
    Filament::setCurrentPanel(Filament::getPanel('test'));

    DataLensPlugin::get()->modelDirectories([dirname(__DIR__, 2) . '/Fixtures/Models']);
});

afterEach(function (): void {
    DataContainer::get()->reset();
});

function definitionValidator(): ReportDefinitionValidator
{
    return app(ReportDefinitionValidator::class);
}

function postColumn(string $path): array
{
    $segments = explode('.', $path);
    $field = array_pop($segments);

    return [
        'field' => $field,
        'label' => str($field)->headline()->toString(),
        'type' => 'text',
        'classification' => 'simple',
        'relationship' => $segments === [] ? null : implode('.', $segments),
    ];
}

function postTitleStartsWith(string $prefix): array
{
    return [[
        'type' => 'filter_group',
        'data' => ['logic_operator' => 'and', 'expressions' => [
            ['type' => 'field_expression', 'data' => ['field' => 'title', 'operator' => 'starts_with', 'value' => $prefix]],
        ]],
    ]];
}

function postDefinition(array $columns, array $filterGroups = [], array $summaries = [], array $overrides = []): ReportDefinition
{
    return ReportDefinition::from(array_merge([
        'data_model' => Post::class,
        'columns' => array_map(
            fn (array | string $column): array => is_array($column) ? $column : postColumn($column),
            $columns,
        ),
        'filter_groups' => $filterGroups,
        'summaries' => $summaries,
    ], $overrides));
}

function userPostsAllowlist(): ModelFilterAllowlist
{
    return new class extends ModelFilterAllowlist
    {
        public function model(): string
        {
            return User::class;
        }

        protected function fieldNames(string $model): array
        {
            return match ($model) {
                User::class => ['name'],
                Post::class => ['title'],
                default => [],
            };
        }

        public function relationships(): array
        {
            return ['posts' => ['model' => Post::class, 'label' => 'Posts']];
        }
    };
}

function summaryOf(string $groupField, ?string $aggregateField = null): array
{
    return [[
        'id' => null,
        'name' => 'By author',
        'configuration' => [
            'grouping' => ['columns' => [['field_name' => $groupField]]],
            'aggregations' => $aggregateField === null ? [] : [
                ['id' => 'total', 'source_column' => $aggregateField, 'function' => 'count', 'label' => 'Total', 'type' => 'number'],
            ],
        ],
    ]];
}

it('accepts listed columns, relationships and filters', function (): void {
    expect(fn () => definitionValidator()->validate(
        postDefinition(['title', 'user.name'], postTitleStartsWith('A')),
        new PostFilterAllowlist,
    ))->not->toThrow(InvalidReportDefinition::class);
});

it('refuses a column the allowlist does not list', function (): void {
    expect(fn () => definitionValidator()->validate(postDefinition(['content']), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'The column Content isn\'t available for this report.');
});

it('refuses a related column the allowlist does not list', function (): void {
    expect(fn () => definitionValidator()->validate(postDefinition(['user.email']), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'The column Email isn\'t available for this report.');
});

it('refuses a relationship the allowlist does not list', function (): void {
    expect(fn () => definitionValidator()->validate(postDefinition(['user.country.name']), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'Related country records aren\'t available for this report.');
});

it('refuses a morph target that differs from the listed model', function (): void {
    $column = postColumn('name');
    $column['relationship'] = 'user@' . Post::class;

    expect(fn () => definitionValidator()->validate(postDefinition([$column]), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'Related user records aren\'t available for this report.');
});

it('refuses a filter the allowlist does not list with the allowlist message', function (): void {
    $groups = [[
        'type' => 'filter_group',
        'data' => ['logic_operator' => 'and', 'expressions' => [
            ['type' => 'field_expression', 'data' => ['field' => 'content', 'operator' => 'contains', 'value' => 'x']],
        ]],
    ]];

    expect(fn () => definitionValidator()->validate(postDefinition(['title'], $groups), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, __('data-lens::data-lens.filter_builder.allowlist.field_unavailable'));
});

it('refuses an aggregate filter condition under an allowlist', function (): void {
    $groups = [[
        'type' => 'filter_group',
        'data' => ['logic_operator' => 'and', 'expressions' => [
            ['type' => 'aggregate_expression', 'data' => [
                'relationship' => 'user', 'aggregate_function' => 'count', 'field' => 'id', 'operator' => 'greater_than', 'value' => 1,
            ]],
        ]],
    ]];

    expect(fn () => definitionValidator()->validate(postDefinition(['title'], $groups), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'Those filters can\'t be built here yet.');
});

it('refuses a filter condition with extra settings under an allowlist', function (): void {
    $groups = [[
        'type' => 'filter_group',
        'data' => ['logic_operator' => 'and', 'expressions' => [
            ['type' => 'field_expression', 'data' => ['field' => 'title', 'operator' => 'equals', 'value' => 'A', 'settings' => ['timezone' => 'UTC']]],
        ]],
    ]];

    expect(fn () => definitionValidator()->validate(postDefinition(['title'], $groups), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'One filter uses extra settings that can\'t be built here yet.');
});

it('refuses extra settings on a related filter condition under an allowlist', function (): void {
    $groups = [[
        'type' => 'filter_group',
        'data' => ['logic_operator' => 'and', 'expressions' => [
            ['type' => 'relationship_expression', 'data' => [
                'relationship' => 'user', 'parent_relationship' => 'user', 'condition_type' => 'has',
                'fields' => [['type' => 'field_expression', 'data' => ['field' => 'name', 'operator' => 'equals', 'value' => 'Ada', 'settings' => ['x' => 1]]]],
            ]],
        ]],
    ]];

    expect(fn () => definitionValidator()->validate(postDefinition(['title'], $groups), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'One filter uses extra settings that can\'t be built here yet.');
});

it('refuses a calculated column under an allowlist', function (): void {
    $column = [
        'field' => 'calc_total', 'label' => 'Total', 'type' => 'number', 'classification' => 'calculated',
        'calculated_expression' => ['leftOperand' => 'id', 'operation' => '+', 'rightOperand' => '1', 'leftOperandType' => 'column', 'rightOperandType' => 'constant'],
    ];

    expect(fn () => definitionValidator()->validate(postDefinition([$column]), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'Calculated columns can\'t be built here yet.');
});

it('accepts a plain column the report editor saved with an empty calculated expression', function (): void {
    $column = [
        'field' => 'title', 'label' => 'Title', 'type' => 'text', 'classification' => 'simple',
        'calculated_expression' => [], 'fallback' => null, 'aggregate_function' => null,
    ];

    expect(definitionValidator()->validateAndCount(postDefinition([$column]), new PostFilterAllowlist))->toBeInt();
});

it('accepts a plain column the report editor saved with its default calculated expression', function (): void {
    $column = [
        'field' => 'title', 'label' => 'Title', 'type' => 'text', 'classification' => 'simple', 'alias' => null,
        'format' => [], 'relationship' => null, 'aggregate_function' => null,
        'calculated_expression' => [
            'operation' => '+', 'leftOperand' => '0', 'rightOperand' => '0',
            'leftOperandType' => null, 'leftOperandLabel' => null, 'rightOperandType' => null, 'rightOperandLabel' => null,
        ],
    ];

    expect(definitionValidator()->validateAndCount(postDefinition([$column]), new PostFilterAllowlist))->toBeInt();
});

it('refuses a column the report editor classified as calculated in its settings', function (): void {
    $column = [
        'field' => 'title', 'label' => 'Title', 'type' => 'text', 'classification' => 'simple',
        'settings' => ['classification' => ColumnClassification::CALCULATED],
        'calculated_expression' => ['leftOperand' => 'id', 'operation' => '+', 'rightOperand' => '1', 'leftOperandType' => 'column', 'rightOperandType' => 'constant'],
    ];

    expect(fn () => definitionValidator()->validate(postDefinition([$column]), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'Calculated columns can\'t be built here yet.');
});

function fallbackColumn(array $sources, array $overrides = []): array
{
    return [
        'field' => 'fb_title', 'label' => 'Best title', 'type' => 'text', 'classification' => 'fallback',
        'aggregate_function' => null, 'relationship' => null,
        'fallback' => ['sources' => $sources, 'treat_blank_as_missing' => true],
        ...$overrides,
    ];
}

function nestedPostAllowlist(): ModelFilterAllowlist
{
    return new class extends ModelFilterAllowlist
    {
        public function model(): string
        {
            return Post::class;
        }

        protected function fieldNames(string $model): array
        {
            return match ($model) {
                Post::class => ['title'],
                User::class => ['name'],
                Country::class => ['name'],
                default => [],
            };
        }

        public function relationships(): array
        {
            return [
                'user' => ['model' => User::class, 'label' => 'Author'],
                'user.country' => ['model' => Country::class, 'label' => 'Country'],
                'user.posts' => ['model' => Post::class, 'label' => 'Posts'],
            ];
        }
    };
}

it('accepts a fallback column whose sources are listed', function (array $source): void {
    expect(definitionValidator()->validateAndCount(
        postDefinition([fallbackColumn([$source, ['type' => 'literal', 'literal' => 'None']])]),
        nestedPostAllowlist(),
    ))->toBeInt();
})->with([
    'own field' => [['type' => 'column', 'field' => 'title']],
    'related field' => [['type' => 'column', 'relationship' => 'user', 'field' => 'name']],
    'nested field' => [['type' => 'column', 'relationship' => 'user.country', 'field' => 'name']],
]);

it('accepts a fallback column the report editor saved', function (): void {
    // The package default, which TestCase empties: settings are stored as strings.
    config()->set('data.casts', [BackedEnum::class => EnumCast::class]);
    app()->forgetInstance(DataConfig::class);
    DataContainer::get()->reset();

    $column = fallbackColumn([['type' => 'column', 'field' => 'title'], ['type' => 'literal', 'literal' => 'None']], [
        'settings' => ['classification' => 'fallback', 'aggregate_filters' => []],
        'calculated_expression' => ['operation' => '+', 'leftOperand' => '0', 'rightOperand' => '0'],
    ]);

    expect(definitionValidator()->validateAndCount(postDefinition([$column]), nestedPostAllowlist()))->toBeInt();
});

it('refuses a fallback source the allowlist does not list', function (array $source, string $message): void {
    expect(fn () => definitionValidator()->validate(
        postDefinition([fallbackColumn([['type' => 'column', 'field' => 'title'], $source])]),
        nestedPostAllowlist(),
    ))->toThrow(InvalidReportDefinition::class, $message);
})->with([
    'own field' => [['type' => 'column', 'field' => 'content'], 'The column Best title uses Content, which isn\'t available for this report.'],
    'related field' => [['type' => 'column', 'relationship' => 'user', 'field' => 'email'], 'The column Best title uses User Email, which isn\'t available for this report.'],
    'nested field' => [['type' => 'column', 'relationship' => 'user.country', 'field' => 'code'], 'The column Best title uses Country Code, which isn\'t available for this report.'],
    'field with a path in it' => [['type' => 'column', 'field' => 'user.email'], 'The column Best title uses Email, which isn\'t available for this report.'],
    'relationship' => [['type' => 'column', 'relationship' => 'user.contacts', 'field' => 'name'], 'Related contacts records aren\'t available for this report.'],
    'custom field' => [['type' => 'column', 'field' => 'custom_fields::secret'], 'The column Best title uses Secret, which isn\'t available for this report.'],
    'virtual column' => [['type' => 'column', 'field' => 'virtual::secret'], 'The column Best title uses Secret, which isn\'t available for this report.'],
    'to-many path' => [['type' => 'column', 'relationship' => 'user.posts', 'field' => 'title'], 'The column Best title uses Posts Title, which can have more than one record.'],
]);

it('checks the listed morph target of a fallback source', function (string $target, bool $allowed): void {
    $allowlist = new class extends ModelFilterAllowlist
    {
        public function model(): string
        {
            return Payable::class;
        }

        protected function fieldNames(string $model): array
        {
            return $model === Payable::class ? ['amount'] : ['name'];
        }

        public function relationships(): array
        {
            return ['payeeable@' . PayableTargetA::class => ['model' => PayableTargetA::class, 'label' => 'Target A']];
        }
    };

    $definition = postDefinition([fallbackColumn([
        ['type' => 'column', 'relationship' => 'payeeable@' . $target, 'field' => 'name'],
        ['type' => 'literal', 'literal' => 'None'],
    ])], overrides: ['data_model' => Payable::class]);

    $validate = fn () => definitionValidator()->validate($definition, $allowlist);

    $allowed
        ? expect($validate)->not->toThrow(InvalidReportDefinition::class)
        : expect($validate)->toThrow(InvalidReportDefinition::class, 'Related payeeable records aren\'t available for this report.');
})->with([
    'listed target' => [PayableTargetA::class, true],
    'other target' => [PayableTargetB::class, false],
]);

it('refuses a fallback column without two usable sources under an allowlist', function (array $sources): void {
    $definition = postDefinition([fallbackColumn($sources)]);

    expect(fn () => definitionValidator()->validate($definition, nestedPostAllowlist()))
        ->toThrow(InvalidReportDefinition::class, 'The column Best title needs at least two sources to fall back between.')
        ->and(fn () => definitionValidator()->validate($definition, null))->not->toThrow(InvalidReportDefinition::class);
})->with([
    'one source' => [[['field' => 'title']]],
    'blank constant' => [[['field' => 'title'], ['type' => 'literal', 'literal' => '  ']]],
    'column without a field' => [[['field' => 'title'], ['type' => 'column', 'field' => null]]],
]);

it('refuses an empty source next to two usable ones under an allowlist', function (): void {
    $column = fallbackColumn([['field' => 'title'], ['type' => 'column', 'field' => null], ['type' => 'literal', 'literal' => 'None']]);

    expect(fn () => definitionValidator()->validate(postDefinition([$column]), nestedPostAllowlist()))
        ->toThrow(InvalidReportDefinition::class, 'The column Best title uses an empty source, which can\'t be read in a fallback column.');
});

it('refuses a fallback column that is not a fallback everywhere under an allowlist', function (array $overrides): void {
    $column = fallbackColumn([['field' => 'title'], ['type' => 'literal', 'literal' => 'None']], $overrides);

    expect(fn () => definitionValidator()->validate(postDefinition([$column]), nestedPostAllowlist()))
        ->toThrow(InvalidReportDefinition::class, 'The column Best title isn\'t a complete fallback column.');
})->with([
    'no sources at all' => [['fallback' => null]],
    'simple column carrying sources' => [['classification' => 'simple', 'field' => 'title']],
    'fallback only in its settings' => [['classification' => 'simple', 'field' => 'title', 'settings' => ['classification' => ColumnClassification::FALLBACK]]],
    'settings alone say fallback' => [['classification' => 'simple', 'field' => 'title', 'fallback' => null, 'settings' => ['classification' => ColumnClassification::FALLBACK]]],
    'settings say simple' => [['settings' => ['classification' => ColumnClassification::SIMPLE]]],
    'no classification' => [['classification' => null]],
    'a total too' => [['aggregate_function' => 'count']],
    'its own relationship' => [['relationship' => 'user']],
    'no field name' => [['field' => '']],
]);

it('refuses two different fallback columns under one field name', function (): void {
    $none = ['type' => 'literal', 'literal' => 'None'];

    expect(fn () => definitionValidator()->validate(postDefinition([
        fallbackColumn([['field' => 'title'], $none]),
        fallbackColumn([['relationship' => 'user', 'field' => 'name'], $none], ['label' => 'Best name']),
    ]), nestedPostAllowlist()))
        ->toThrow(InvalidReportDefinition::class, 'The column Best name has the same name as another column.');
});

it('refuses the same fallback column twice', function (): void {
    $column = fallbackColumn([['field' => 'title'], ['type' => 'literal', 'literal' => 'None']], ['alias' => ['alias' => 'custom_fields']]);

    expect(fn () => definitionValidator()->validate(postDefinition([$column, $column]), nestedPostAllowlist()))
        ->toThrow(InvalidReportDefinition::class, 'The column Best title has the same name as another column.');
});

it('refuses a virtual column source it cannot read, with or without an allowlist', function (array $source, bool $listed): void {
    $definition = postDefinition([fallbackColumn([$source, ['type' => 'literal', 'literal' => 'None']])], overrides: ['data_model' => PostWithGuardedAttributes::class]);
    $allowlist = $listed ? fallbackGuardAllowlist(['title', 'virtual::empty']) : null;

    expect(fn () => definitionValidator()->validate($definition, $allowlist))
        ->toThrow(InvalidReportDefinition::class, 'which can\'t be read in a fallback column.');
})->with([
    'related' => [['relationship' => 'user', 'field' => 'virtual::score'], false],
    'unknown' => [['field' => 'virtual::score'], false],
    'no expression' => [['field' => 'virtual::empty'], false],
    'no expression, listed' => [['field' => 'virtual::empty'], true],
]);

function fallbackGuardAllowlist(array $fields = ['title']): ModelFilterAllowlist
{
    return new class($fields) extends ModelFilterAllowlist
    {
        public function __construct(private readonly array $listed) {}

        public function model(): string
        {
            return PostWithGuardedAttributes::class;
        }

        protected function fieldNames(string $model): array
        {
            return $this->listed;
        }

        public function relationships(): array
        {
            return ['user' => ['model' => User::class, 'label' => 'Author']];
        }
    };
}

it('refuses a fallback column whose own name reaches past its sources', function (array $overrides): void {
    $column = fallbackColumn([['field' => 'title'], ['type' => 'literal', 'literal' => 'None']], $overrides);

    expect(fn () => definitionValidator()->validate(postDefinition([$column], overrides: ['data_model' => PostWithGuardedAttributes::class]), fallbackGuardAllowlist()))
        ->toThrow(InvalidReportDefinition::class, 'The column Best title needs a field name of its own');
})->with([
    'virtual column with its alias' => [['field' => 'virtual::secret', 'alias' => ['alias' => 'virtual_secret']]],
    'virtual column' => [['field' => 'virtual::secret']],
    'custom field' => [['field' => 'custom_fields::secret']],
    'custom field in its display form' => [['field' => 'custom_fields__secret']],
    'path' => [['field' => 'user.email']],
    'JSON path' => [['field' => 'content->secret']],
    'line break' => [['field' => "fb_a\n"]],
    'alias that reads an accessor' => [['alias' => ['alias' => 'masked']]],
    'alias that overwrites the key' => [['alias' => ['alias' => 'id']]],
    'alias of a virtual column' => [['alias' => ['alias' => 'virtual_secret']]],
    'alias that becomes the key' => [['alias' => ['alias' => 'Id']]],
    'alias of a relationship' => [['alias' => ['alias' => 'user']]],
    'alias with a space' => [['alias' => ['alias' => 'best title']]],
    'alias with a line break' => [['alias' => ['alias' => "best\n"]]],
    'path as alias' => [['alias' => ['alias' => 'user.email']]],
    'custom field as alias' => [['alias' => ['alias' => 'custom_fields__secret']]],
    'alias that becomes a custom field' => [['alias' => ['alias' => 'customFields_Secret']]],
    'name whose column is an accessor' => [['field' => 'secret']],
]);

it('accepts an alias of its own on a fallback column', function (): void {
    PostWithGuardedAttributes::create(['title' => 'Shown', 'content' => 'hidden']);
    $column = fallbackColumn([['field' => 'title'], ['type' => 'literal', 'literal' => 'None']], ['alias' => ['alias' => 'best_title']]);
    $definition = postDefinition([$column], overrides: ['data_model' => PostWithGuardedAttributes::class]);

    expect(definitionValidator()->validateAndCount($definition, fallbackGuardAllowlist()))->toBe(1);

    $report = CustomReport::factory()->create(['data_model' => PostWithGuardedAttributes::class, 'columns' => $definition->toArray()['columns']]);

    expect(app(ReportDataService::class)->getSampleValues($report, 1))->toBe([['Shown']]);
});

it('refuses a fallback column named like another column', function (string $model, array $other, string $alias, FilterAllowlist $allowlist): void {
    $column = fallbackColumn([['field' => $model === User::class ? 'name' : 'title'], ['type' => 'literal', 'literal' => 'None']], ['alias' => ['alias' => $alias]]);

    foreach ([[$column, $other], [$other, $column]] as $columns) {
        expect(fn () => definitionValidator()->validate(postDefinition($columns, overrides: ['data_model' => $model]), $allowlist))
            ->toThrow(InvalidReportDefinition::class, 'The column Best title has the same name as another column.');
    }
})->with([
    'total' => fn (): array => [
        User::class,
        ['field' => 'id', 'label' => 'Posts', 'type' => 'number', 'classification' => 'aggregate', 'relationship' => 'posts', 'aggregate_function' => 'count'],
        'posts_count',
        userPostsAllowlist(),
    ],
    'fallback' => fn (): array => [
        PostWithGuardedAttributes::class,
        fallbackColumn([['type' => 'literal', 'literal' => 'A'], ['type' => 'literal', 'literal' => 'B']], ['label' => 'Best title', 'field' => 'fb_other', 'alias' => ['alias' => 'same']]),
        'same',
        fallbackGuardAllowlist(),
    ],
]);

it('shows only its sources when a fallback column keeps the name of a real field', function (string $field): void {
    $post = PostWithGuardedAttributes::create(['title' => 'Shown', 'content' => 'hidden']);
    $column = fallbackColumn([['field' => 'title'], ['type' => 'literal', 'literal' => 'None']], ['field' => $field, 'alias' => ['alias' => null]]);
    $definition = postDefinition([$column], overrides: ['data_model' => PostWithGuardedAttributes::class]);

    expect(definitionValidator()->validateAndCount($definition, fallbackGuardAllowlist()))->toBe(1);

    $report = CustomReport::factory()->create(['data_model' => PostWithGuardedAttributes::class, 'columns' => $definition->toArray()['columns']]);
    $rows = app(ReportDataService::class)->getData($report)->items();

    expect(array_map(array_values(...), $rows))->toBe([['Shown']])
        ->and(app(ReportDataService::class)->buildQuery($report)->first()->getKey())->toBe($post->getKey());
})->with(['content', 'id', 'masked', 'user']);

it('refuses a source the fallback cannot show as a normal column does', function (): void {
    $column = fallbackColumn([['field' => 'title'], ['field' => 'content']]);

    expect(fn () => definitionValidator()->validate(postDefinition([$column], overrides: ['data_model' => PostWithGuardedAttributes::class]), fallbackGuardAllowlist(['title', 'content'])))
        ->toThrow(InvalidReportDefinition::class, 'The column Best title uses Content, which can\'t be read in a fallback column.');
});

it('accepts a source the report already reads, and refuses it as a new one', function (): void {
    $kept = fallbackColumn([['field' => 'title'], ['field' => 'content']]);
    $new = fallbackColumn([['field' => 'title'], ['field' => 'content']], ['field' => 'fb_other', 'label' => 'Other']);
    $stored = CustomReport::factory()->create(['data_model' => PostWithGuardedAttributes::class, 'columns' => [$kept]]);
    $allowlist = fallbackGuardAllowlist(['title', 'content']);
    $changed = postDefinition([[...$kept, 'label' => 'Renamed'], 'title'], overrides: ['data_model' => PostWithGuardedAttributes::class]);

    expect(definitionValidator()->validateAndCount($changed, $allowlist, stored: $stored))->toBe(0)
        ->and(fn () => definitionValidator()->validateAndCount($changed, fallbackGuardAllowlist(['title']), stored: $stored))
        ->toThrow(InvalidReportDefinition::class, 'uses Content, which isn\'t available')
        ->and(fn () => definitionValidator()->validateAndCount(postDefinition([$new], overrides: ['data_model' => PostWithGuardedAttributes::class]), $allowlist))
        ->toThrow(InvalidReportDefinition::class, 'uses Content, which can\'t be read in a fallback column.');
});

it('shows the values of a fallback column in a summary when only some columns are included', function (): void {
    config()->set('data-lens.included_columns', ['global' => [], 'models' => [Post::class => ['id', 'title']]]);
    Post::create(['title' => 'First', 'content' => 'Body']);
    Post::create(['title' => '', 'content' => 'Secret']);

    $values = function (array $overrides, string $group): array {
        $report = CustomReport::factory()->create(['data_model' => Post::class, 'columns' => [
            fallbackColumn([['field' => 'title'], ['type' => 'literal', 'literal' => 'None']], $overrides),
        ]]);
        $summary = DataLens::newCustomReportSummaryModel()
            ->forceFill(['name' => 'By title', 'configuration' => summaryOf($group, $group)[0]['configuration'], 'cache_enabled' => false])
            ->setRelation('customReport', $report);

        return app(SummaryDataService::class)->getSummaryData($summary)->pluck($group)->all();
    };

    expect($values([], 'fallback_fb_title'))->toBe(['First', 'None'])
        ->and($values(['alias' => ['alias' => 'content']], 'content'))->toBe(['NULL']);
});

it('accepts a summary grouped by a fallback column when only some columns are included', function (?string $allowlisted): void {
    config()->set('data-lens.included_columns', ['global' => [], 'models' => [Post::class => ['id', 'title']]]);
    Post::create(['title' => 'First', 'content' => 'Body']);

    $definition = postDefinition(
        [fallbackColumn([['field' => 'title'], ['type' => 'literal', 'literal' => 'None']])],
        summaries: summaryOf('fallback_fb_title', 'fallback_fb_title'),
    );

    expect(definitionValidator()->validateAndCount($definition, $allowlisted === null ? null : nestedPostAllowlist()))->toBe(1);
})->with(['without an allowlist' => null, 'with an allowlist' => 'yes']);

it('still refuses a summary of an excluded column named like a fallback alias', function (): void {
    config()->set('data-lens.included_columns', ['global' => [], 'models' => [Post::class => ['id', 'title']]]);

    $definition = postDefinition(
        [fallbackColumn([['field' => 'title'], ['type' => 'literal', 'literal' => 'None']], ['alias' => ['alias' => 'content']])],
        summaries: summaryOf('content', 'content'),
    );

    expect(fn () => definitionValidator()->validate($definition, null))
        ->toThrow(InvalidReportDefinition::class, 'The summary By author uses Content');
});

it('accepts a summary grouped by a fallback column under an allowlist', function (): void {
    Post::create(['title' => 'First', 'content' => 'Body']);

    $definition = postDefinition(
        [fallbackColumn([['field' => 'title'], ['type' => 'literal', 'literal' => 'None']])],
        summaries: [['id' => null, 'name' => 'By title', 'configuration' => [
            'grouping' => ['columns' => [['field_name' => 'fallback_fb_title']]],
            'aggregations' => [['id' => 'total', 'source_column' => 'fallback_fb_title', 'function' => 'count', 'label' => 'Total']],
        ]]],
    );

    expect(definitionValidator()->validateAndCount($definition, nestedPostAllowlist()))->toBe(1);
});

it('refuses a column with filtered totals under an allowlist', function (): void {
    $column = [
        'field' => 'id', 'label' => 'Posts', 'type' => 'number', 'classification' => 'aggregate',
        'relationship' => 'posts', 'aggregate_function' => 'count',
        'settings' => ['aggregate_filters' => [[
            'type' => 'filter_group',
            'data' => ['logic_operator' => 'and', 'expressions' => [
                ['type' => 'field_expression', 'data' => ['field' => 'title', 'operator' => 'equals', 'value' => 'A']],
            ]],
        ]]],
    ];

    expect(fn () => definitionValidator()->validate(postDefinition([$column], overrides: ['data_model' => User::class]), userPostsAllowlist()))
        ->toThrow(InvalidReportDefinition::class, 'Filtered totals can\'t be built here yet.');
});

it('refuses a summary grouped by a field the allowlist does not list', function (): void {
    expect(fn () => definitionValidator()->validate(
        postDefinition(['title', 'user.name'], summaries: summaryOf('content')),
        new PostFilterAllowlist,
    ))->toThrow(InvalidReportDefinition::class, 'The summary By author uses Content, which isn\'t available for this report.');
});

it('accepts a summary grouped by a listed related field', function (): void {
    expect(fn () => definitionValidator()->validate(
        postDefinition(['title', 'user.name'], summaries: summaryOf('user.name')),
        new PostFilterAllowlist,
    ))->not->toThrow(InvalidReportDefinition::class);
});

it('refuses a data model other than the allowlist model', function (): void {
    expect(fn () => definitionValidator()->validate(
        postDefinition([['field' => 'name', 'label' => 'Name', 'type' => 'text', 'classification' => 'simple']], overrides: ['data_model' => User::class]),
        new PostFilterAllowlist,
    ))->toThrow(InvalidReportDefinition::class, 'This report can\'t use');
});

it('counts related posts by key under an allowlist rooted on users', function (): void {
    $column = [
        'field' => 'id', 'label' => 'Posts', 'type' => 'number', 'classification' => 'aggregate',
        'relationship' => 'posts', 'aggregate_function' => 'count',
    ];
    $definition = postDefinition([['field' => 'name', 'label' => 'Name', 'type' => 'text', 'classification' => 'simple'], $column], overrides: ['data_model' => User::class]);

    expect(fn () => definitionValidator()->validate($definition, userPostsAllowlist()))->not->toThrow(InvalidReportDefinition::class);
});

it('refuses summing an unlisted key of a related model', function (): void {
    $column = [
        'field' => 'id', 'label' => 'Posts', 'type' => 'number', 'classification' => 'aggregate',
        'relationship' => 'posts', 'aggregate_function' => 'sum',
    ];

    expect(fn () => definitionValidator()->validate(postDefinition([$column], overrides: ['data_model' => User::class]), userPostsAllowlist()))
        ->toThrow(InvalidReportDefinition::class, 'The column Posts isn\'t available for this report.');
});

it('accepts any real column without an allowlist', function (): void {
    expect(fn () => definitionValidator()->validate(postDefinition(['content', 'user.email']), null))
        ->not->toThrow(InvalidReportDefinition::class);
});

it('refuses a definition without columns', function (): void {
    expect(fn () => definitionValidator()->validate(postDefinition([]), null))
        ->toThrow(InvalidReportDefinition::class, 'Add at least one column.');
});

it('refuses an excluded model without an allowlist', function (): void {
    config()->set('data-lens.excluded_models', [Post::class]);

    expect(fn () => definitionValidator()->validate(postDefinition(['title']), null))
        ->toThrow(InvalidReportDefinition::class, 'This report can\'t use');
});

it('refuses a class that is not a model without naming it', function (): void {
    try {
        definitionValidator()->validate(postDefinition(['title'], overrides: ['data_model' => stdClass::class]), null);
    } catch (InvalidReportDefinition $e) {
        expect($e->getMessage())->toBe('This report can\'t use this kind of data.');

        return;
    }

    $this->fail('Expected InvalidReportDefinition.');
});

it('refuses a model the manual form does not offer', function (): void {
    $definition = ReportDefinition::from([
        'data_model' => CustomReport::class,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => 'text', 'classification' => 'simple']],
    ]);

    expect(fn () => definitionValidator()->validate($definition, null))
        ->toThrow(InvalidReportDefinition::class, 'This report can\'t use');
});

it('refuses a filter on a field that does not exist', function (): void {
    expect(fn () => definitionValidator()->validate(postDefinition(['title'], [[
        'type' => 'filter_group',
        'data' => ['logic_operator' => 'and', 'expressions' => [
            ['type' => 'field_expression', 'data' => ['field' => 'not_a_column', 'operator' => 'equals', 'value' => 'x']],
        ]],
    ]]), null))->toThrow(InvalidReportDefinition::class, 'This report can\'t run with these settings.');
});

it('refuses a column that names a field the model does not have', function (): void {
    expect(fn () => definitionValidator()->validate(postDefinition(['not_a_column']), null))
        ->toThrow(InvalidReportDefinition::class, 'The column Not A Column isn\'t available for this report.');
});

it('refuses a related column that names a field the related model does not have', function (): void {
    expect(fn () => definitionValidator()->validate(postDefinition(['user.not_a_column']), null))
        ->toThrow(InvalidReportDefinition::class, 'The column Not A Column isn\'t available for this report.');
});

it('fetches a row so a broken select fails even though counting would not', function (): void {
    Post::create(['title' => 'First', 'content' => 'Body']);
    $column = [
        'field' => 'calc_broken', 'label' => 'Broken', 'type' => 'number', 'classification' => 'calculated',
        'calculated_expression' => ['leftOperand' => 'not_a_column', 'operation' => '+', 'rightOperand' => '1', 'leftOperandType' => 'column', 'rightOperandType' => 'constant'],
    ];

    expect(fn () => definitionValidator()->validate(postDefinition(['title', $column]), null))
        ->toThrow(InvalidReportDefinition::class, 'This report can\'t run with these settings.');
});

it('returns the row count of the validated report', function (): void {
    Post::create(['title' => 'First', 'content' => 'Body']);
    Post::create(['title' => 'Second', 'content' => 'Body']);

    expect(definitionValidator()->validateAndCount(postDefinition(['title']), null))->toBe(2);
});

it('names a blank-labelled column in plain words', function (): void {
    $column = ['field' => 'custom_fields::secret_code', 'label' => '', 'type' => 'text', 'classification' => 'simple'];

    expect(fn () => definitionValidator()->validate(postDefinition([$column]), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'The column Secret Code isn\'t available for this report.');
});

it('reads a bare string in summary grouping as a field name', function (): void {
    $summaries = [[
        'id' => null,
        'name' => 'By content',
        'configuration' => ['grouping' => ['columns' => ['content']], 'aggregations' => []],
    ]];

    expect(fn () => definitionValidator()->validate(postDefinition(['title'], summaries: $summaries), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'The summary By content uses Content, which isn\'t available for this report.');
});

it('refuses a summary total whose source column is not a field name', function (): void {
    $summaries = [[
        'id' => null,
        'name' => 'By number',
        'configuration' => ['grouping' => ['columns' => [['field_name' => 'title']]], 'aggregations' => [['source_column' => 5, 'function' => 'sum', 'label' => 'Total']]],
    ]];

    expect(fn () => definitionValidator()->validate(postDefinition(['title'], summaries: $summaries), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'The summary By number uses 5');
});

it('refuses an unreadable summary grouping entry', function (mixed $entry): void {
    $summaries = [[
        'id' => null,
        'name' => 'By nothing',
        'configuration' => ['grouping' => ['columns' => [$entry]], 'aggregations' => []],
    ]];

    expect(fn () => definitionValidator()->validate(postDefinition(['title'], summaries: $summaries), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'The summary By nothing has a grouping column without a name.');
})->with([
    'empty string' => [''],
    'empty array' => [[]],
    'blank field name' => [['field_name' => '']],
    'number' => [5],
]);

function payablePayeeAllowlist(string $listedPath = 'payeeable@' . PayableTargetA::class): ModelFilterAllowlist
{
    return new class($listedPath) extends ModelFilterAllowlist
    {
        public function __construct(private readonly string $listedPath) {}

        public function model(): string
        {
            return Payable::class;
        }

        protected function fieldNames(string $model): array
        {
            return match ($model) {
                Payable::class => ['amount'],
                PayableTargetA::class => ['name'],
                default => [],
            };
        }

        public function relationships(): array
        {
            return [$this->listedPath => ['model' => PayableTargetA::class, 'label' => 'Payee']];
        }
    };
}

function payeeColumn(string $relationship, string $field = 'name'): array
{
    return ['field' => $field, 'label' => str($field)->headline()->toString(), 'type' => 'text', 'classification' => 'simple', 'relationship' => $relationship];
}

function payeeSummary(string $path): array
{
    return [[
        'id' => null,
        'name' => 'By payee',
        'configuration' => ['grouping' => ['columns' => [['field_name' => $path]]], 'aggregations' => []],
    ]];
}

it('accepts a column through a polymorphic relationship listed by its encoded path', function (): void {
    $definition = postDefinition([payeeColumn('payeeable@' . PayableTargetA::class)], overrides: ['data_model' => Payable::class]);

    expect(fn () => definitionValidator()->validate($definition, payablePayeeAllowlist()))
        ->not->toThrow(InvalidReportDefinition::class);
});

it('accepts a summary grouping through a polymorphic relationship listed by its encoded path', function (): void {
    $definition = postDefinition(
        [['field' => 'amount', 'label' => 'Amount', 'type' => 'number', 'classification' => 'simple']],
        summaries: payeeSummary('payeeable@' . PayableTargetA::class . '.name'),
        overrides: ['data_model' => Payable::class],
    );

    expect(fn () => definitionValidator()->validate($definition, payablePayeeAllowlist()))
        ->not->toThrow(InvalidReportDefinition::class);
});

it('refuses a polymorphic relationship through a different target', function (): void {
    $definition = postDefinition([payeeColumn('payeeable@' . PayableTargetB::class)], overrides: ['data_model' => Payable::class]);

    expect(fn () => definitionValidator()->validate($definition, payablePayeeAllowlist()))
        ->toThrow(InvalidReportDefinition::class, 'Related payeeable records aren\'t available for this report.');
});

it('refuses a bare polymorphic relationship even when its bare name is listed', function (): void {
    $definition = postDefinition([payeeColumn('payeeable')], overrides: ['data_model' => Payable::class]);

    expect(fn () => definitionValidator()->validate($definition, payablePayeeAllowlist('payeeable')))
        ->toThrow(InvalidReportDefinition::class, 'Related payeeable records aren\'t available for this report.')
        ->and(fn () => definitionValidator()->validate($definition, payablePayeeAllowlist()))
        ->toThrow(InvalidReportDefinition::class, 'Related payeeable records aren\'t available for this report.');
});

it('refuses an unlisted field through a listed polymorphic relationship', function (): void {
    $path = 'payeeable@' . PayableTargetA::class;

    expect(fn () => definitionValidator()->validate(postDefinition([payeeColumn($path, 'secret')], overrides: ['data_model' => Payable::class]), payablePayeeAllowlist()))
        ->toThrow(InvalidReportDefinition::class, 'The column Secret isn\'t available for this report.');

    $summary = postDefinition(
        [['field' => 'amount', 'label' => 'Amount', 'type' => 'number', 'classification' => 'simple']],
        summaries: payeeSummary("{$path}.secret"),
        overrides: ['data_model' => Payable::class],
    );

    expect(fn () => definitionValidator()->validate($summary, payablePayeeAllowlist()))
        ->toThrow(InvalidReportDefinition::class, 'The summary By payee uses Secret, which isn\'t available for this report.');
});

it('only counts by key on a related aggregate column', function (array $overrides): void {
    $column = array_merge([
        'field' => 'id', 'label' => 'Posts', 'type' => 'number', 'classification' => 'aggregate',
        'relationship' => 'posts', 'aggregate_function' => 'count',
    ], $overrides);

    expect(fn () => definitionValidator()->validate(
        postDefinition([['field' => 'name', 'label' => 'Name', 'type' => 'text', 'classification' => 'simple'], $column], overrides: ['data_model' => User::class]),
        userPostsAllowlist(),
    ))->toThrow(InvalidReportDefinition::class, 'The column Posts isn\'t available for this report.');
})->with([
    'simple classification' => [['classification' => 'simple']],
    'no relationship' => [['relationship' => null]],
]);

it('refuses a Data Lens report model as the data model', function (string $model): void {
    DataLensPlugin::get()->modelDirectories([dirname(__DIR__, 2) . '/Fixtures/Models', dirname(__DIR__, 3) . '/src/Models']);

    expect(fn () => definitionValidator()->validate(
        postDefinition(['name'], [], [], ['data_model' => $model]),
        null,
    ))->toThrow(InvalidReportDefinition::class, "This report can't use");
})->with([
    'custom report' => CustomReport::class,
    'host custom report' => HostCustomReport::class,
    'host schedule' => HostCustomReportSchedule::class,
]);

it('still accepts an ordinary model as the data model', function (): void {
    expect(fn () => definitionValidator()->validate(postDefinition(['title']), null))
        ->not->toThrow(InvalidReportDefinition::class);
});

it('refuses a column reached through a relationship to a Data Lens model', function (): void {
    $column = postColumn('reports.name');

    expect(fn () => definitionValidator()->validate(
        postDefinition([$column], [], [], ['data_model' => UserWithReports::class]),
        null,
    ))->toThrow(InvalidReportDefinition::class, 'The column Name isn\'t available for this report.');
});

function aggregateColumn(string $function, string $relationship, string $field): array
{
    return [
        'field' => $field,
        'label' => str($field)->headline()->toString(),
        'type' => 'text',
        'classification' => 'aggregate',
        'aggregate_function' => $function,
        'relationship' => $relationship,
    ];
}

it('refuses an aggregate column through a relationship to a Data Lens model', function (string $function): void {
    expect(fn () => definitionValidator()->validate(
        postDefinition([aggregateColumn($function, 'reports', 'name')], [], [], ['data_model' => UserWithReports::class]),
        null,
    ))->toThrow(InvalidReportDefinition::class, 'The column Name isn\'t available for this report.');
})->with(['concatenate', 'count_distinct', 'count']);

it('still accepts an aggregate column through an ordinary relationship', function (): void {
    expect(fn () => definitionValidator()->validate(
        postDefinition([aggregateColumn('concatenate', 'posts', 'title')], [], [], ['data_model' => User::class]),
        null,
    ))->not->toThrow(InvalidReportDefinition::class);
});

function brokenSummaryConfigurations(): array
{
    return [
        'aggregation that cannot be read' => [['grouping' => ['columns' => []], 'aggregations' => [['source_column' => 'title', 'function' => ['sum'], 'label' => 'Total']]]],
        'aggregation without an id' => [['grouping' => ['columns' => []], 'aggregations' => [['source_column' => 'title', 'function' => 'count', 'label' => 'Total']]]],
        'grouping through a relationship the model lacks' => [['grouping' => ['columns' => [['field_name' => 'ghost.name']]], 'aggregations' => []]],
    ];
}

it('refuses a summary that cannot run', function (array $configuration): void {
    Post::create(['title' => 'First', 'content' => 'Body']);
    $summaries = [['id' => null, 'name' => 'Broken', 'configuration' => $configuration]];

    expect(fn () => definitionValidator()->validate(postDefinition(['title'], summaries: $summaries), null))
        ->toThrow(InvalidReportDefinition::class, 'The summary Broken can\'t run with these settings.');
})->with(brokenSummaryConfigurations());

it('refuses a summary that cannot run under an allowlist too', function (): void {
    Post::create(['title' => 'First', 'content' => 'Body']);
    $summaries = [['id' => null, 'name' => 'Broken', 'configuration' => ['grouping' => ['columns' => []], 'aggregations' => [['source_column' => 'title', 'function' => ['sum'], 'label' => 'Total']]]]];

    expect(fn () => definitionValidator()->validate(postDefinition(['title'], summaries: $summaries), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'The summary Broken can\'t run with these settings.');
});

it('accepts a summary that runs', function (): void {
    Post::create(['title' => 'First', 'content' => 'Body']);

    $summaries = [['id' => null, 'name' => 'Fine', 'configuration' => [
        'grouping' => ['columns' => [['field_name' => 'title']]],
        'aggregations' => [['id' => 'total', 'source_column' => 'id', 'function' => 'sum', 'label' => 'Total']],
    ]]];

    expect(definitionValidator()->validateAndCount(postDefinition(['title'], summaries: $summaries), null))->toBe(1);
});

it('test-runs a summary on a capped sample instead of scanning every row', function (): void {
    foreach (range(1, 120) as $i) {
        Post::create(['title' => "Post {$i}", 'content' => 'Body']);
    }

    $summaries = [['id' => null, 'name' => 'Fine', 'configuration' => [
        'grouping' => ['columns' => [['field_name' => 'title']]],
        'aggregations' => [['id' => 'total', 'source_column' => 'id', 'function' => 'sum', 'label' => 'Total']],
    ]]];
    $definition = postDefinition(['title'], summaries: $summaries);

    $selects = [];
    DB::listen(function ($query) use (&$selects): void {
        if (str_starts_with($query->sql, 'select *') && str_contains($query->sql, 'from `posts`')) {
            $selects[] = $query->sql;
        }
    });

    definitionValidator()->validate($definition, null);

    $unlimited = array_filter($selects, fn (string $sql): bool => ! str_contains($sql, 'limit'));

    expect($selects)->not->toBeEmpty()
        ->and(array_filter($selects, fn (string $sql): bool => str_contains($sql, 'limit 100')))->not->toBeEmpty()
        ->and($unlimited)->toBeEmpty();
});

it('refuses a summary whose path reaches a Data Lens model', function (string $path, string $role): void {
    $grouping = $role === 'grouping' ? [['field_name' => $path]] : [];
    $aggregations = $role === 'aggregation' ? [['id' => 'leak', 'source_column' => $path, 'function' => 'max', 'label' => 'Leak']] : [];
    $summaries = [['id' => null, 'name' => 'Leaky', 'configuration' => ['grouping' => ['columns' => $grouping], 'aggregations' => $aggregations]]];

    expect(fn () => definitionValidator()->validate(
        postDefinition(['name'], summaries: $summaries, overrides: ['data_model' => UserWithReports::class]),
        null,
    ))->toThrow(InvalidReportDefinition::class, 'The summary Leaky uses Name, which isn\'t available for this report.');
})->with([
    'grouping by relationship' => ['reports.name', 'grouping'],
    'grouping by index' => ['reports.0.name', 'grouping'],
    'grouping by wildcard' => ['reports.*.name', 'grouping'],
    'aggregating by index' => ['reports.0.name', 'aggregation'],
]);

it('refuses a summary grouping column whose stored relationship reaches a Data Lens model', function (): void {
    $summaries = [['id' => null, 'name' => 'Leaky', 'configuration' => ['grouping' => ['columns' => [['field_name' => 'name', 'relationship' => 'reports']]], 'aggregations' => []]]];

    expect(fn () => definitionValidator()->validate(
        postDefinition(['name'], summaries: $summaries, overrides: ['data_model' => UserWithReports::class]),
        null,
    ))->toThrow(InvalidReportDefinition::class, 'The summary Leaky uses Name');
});

function postSummaryConfiguration(string $groupField): array
{
    return [
        'grouping' => ['columns' => [['field_name' => $groupField]]],
        'aggregations' => [['id' => 'total', 'source_column' => 'id', 'function' => 'count', 'label' => 'Total']],
    ];
}

it('test-runs only the summaries that are new or changed', function (): void {
    $stored = CustomReport::factory()->createSimple(['name' => 'Stored', 'creator_id' => User::factory()->create()->id, 'data_model' => Post::class]);
    $unchanged = $stored->summaries()->create(['name' => 'Unchanged', 'configuration' => postSummaryConfiguration('title')]);
    $changed = $stored->summaries()->create(['name' => 'Changed', 'configuration' => postSummaryConfiguration('title')]);

    $ran = [];
    $this->mock(SummaryDataService::class)
        ->shouldReceive('testRun')
        ->andReturnUsing(function ($summary) use (&$ran): void {
            $ran[] = $summary->name;
        });

    $summaries = [
        ['id' => $unchanged->getKey(), 'name' => 'Unchanged', 'configuration' => postSummaryConfiguration('title')],
        ['id' => $changed->getKey(), 'name' => 'Changed', 'configuration' => postSummaryConfiguration('content')],
        ['id' => null, 'name' => 'Brand new', 'configuration' => postSummaryConfiguration('title')],
    ];

    definitionValidator()->validateAndCount(postDefinition(['title'], summaries: $summaries), null, stored: $stored);

    expect($ran)->toBe(['Changed', 'Brand new']);
});

it('still hydrates and path-checks a summary that is unchanged', function (): void {
    $stored = CustomReport::factory()->createSimple(['name' => 'Stored', 'creator_id' => User::factory()->create()->id, 'data_model' => UserWithReports::class]);
    $configuration = postSummaryConfiguration('reports.name');
    $leaky = $stored->summaries()->create(['name' => 'Leaky', 'configuration' => $configuration]);
    $this->mock(SummaryDataService::class)->shouldNotReceive('testRun');

    $summaries = [['id' => $leaky->getKey(), 'name' => 'Leaky', 'configuration' => $configuration]];

    expect(fn () => definitionValidator()->validateAndCount(postDefinition(['name'], summaries: $summaries, overrides: ['data_model' => UserWithReports::class]), null, stored: $stored))
        ->toThrow(InvalidReportDefinition::class, 'The summary Leaky uses Name');
});

it('refuses an aggregate column through an excluded relationship without an allowlist', function (): void {
    config()->set('data-lens.excluded_relationships', ['posts']);

    expect(fn () => definitionValidator()->validate(
        postDefinition([aggregateColumn('concatenate', 'posts', 'title')], [], [], ['data_model' => User::class]),
        null,
    ))->toThrow(InvalidReportDefinition::class, 'The column Title isn\'t available for this report.');
});

it('refuses an aggregate column over an excluded related field without an allowlist', function (): void {
    config()->set('data-lens.excluded_columns.models', [Post::class => ['title']]);

    expect(fn () => definitionValidator()->validate(
        postDefinition([aggregateColumn('concatenate', 'posts', 'title')], [], [], ['data_model' => User::class]),
        null,
    ))->toThrow(InvalidReportDefinition::class, 'The column Title isn\'t available for this report.');
});

it('refuses a fallback source that reads an excluded field without an allowlist', function (array $source): void {
    config()->set('data-lens.excluded_columns.models', [User::class => ['email'], Post::class => ['content']]);

    $column = [
        'field' => 'fb_title', 'label' => 'Best title', 'type' => 'text', 'classification' => 'fallback',
        'fallback' => ['sources' => [['field' => 'title'], $source], 'treat_blank_as_missing' => true],
    ];

    expect(fn () => definitionValidator()->validate(postDefinition([$column]), null))
        ->toThrow(InvalidReportDefinition::class, 'The column Best title isn\'t available for this report.');
})->with([
    'own field' => [['field' => 'content']],
    'related field' => [['field' => 'email', 'relationship' => 'user']],
]);

it('refuses a related column through an excluded relationship without an allowlist', function (): void {
    config()->set('data-lens.excluded_relationships', ['user']);

    expect(fn () => definitionValidator()->validate(postDefinition(['title', 'user.name']), null))
        ->toThrow(InvalidReportDefinition::class, 'The column Name isn\'t available for this report.');
});
