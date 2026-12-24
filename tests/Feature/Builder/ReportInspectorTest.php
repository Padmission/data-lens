<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Builder\ReportDefinition;
use Padmission\DataLens\Builder\ReportInspector;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->setBasePath(dirname(__DIR__, 3));
    Filament::setCurrentPanel(Filament::getPanel('test'));

    DataLensPlugin::get()->modelDirectories([dirname(__DIR__, 2) . '/Fixtures/Models']);
});

function inspectorColumn(string $path, string $label): array
{
    $segments = explode('.', $path);
    $field = array_pop($segments);

    return [
        'field' => $field,
        'label' => $label,
        'type' => 'text',
        'classification' => 'simple',
        'relationship' => $segments === [] ? null : implode('.', $segments),
    ];
}

function inspectorTitleFilter(string $prefix): array
{
    return [[
        'type' => 'filter_group',
        'id' => 'group-one',
        'data' => ['logic_operator' => 'and', 'expressions' => [
            ['type' => 'field_expression', 'id' => 'condition-one', 'data' => ['field' => 'title', 'operator' => 'starts_with', 'value' => $prefix]],
        ]],
    ]];
}

function inspectorPostReport(array $columns, array $filters = [], array $attributes = []): CustomReport
{
    $creator = User::factory()->create();

    return CustomReport::factory()->createSimple(array_merge([
        'name' => 'Posts report',
        'data_model' => Post::class,
        'creator_id' => $creator->id,
        'columns' => array_map(fn (string $label, string $path): array => inspectorColumn($path, $label), $columns, array_keys($columns)),
        'filters' => $filters,
    ], $attributes));
}

it('reads columns, filters and summaries back as a definition', function (): void {
    $report = inspectorPostReport(['title' => 'Headline', 'user.name' => 'Author'], inspectorTitleFilter('A'));
    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'name' => 'By author',
        'configuration' => ['grouping' => ['columns' => [['field_name' => 'user.name']]], 'aggregations' => []],
    ]);

    $definition = app(ReportInspector::class)->definitionOf($report->fresh());

    expect($definition)->toBeInstanceOf(ReportDefinition::class)
        ->and($definition->dataModel)->toBe(Post::class)
        ->and(collect($definition->columns)->map(fn ($column): array => [$column->relationship, $column->field, $column->label])->all())
        ->toBe([[null, 'title', 'Headline'], ['user', 'name', 'Author']])
        ->and($definition->filterGroups)->toHaveCount(1)
        ->and($definition->filterGroups[0]->id)->toBe('group-one')
        ->and($definition->filterGroups[0]->data->expressions->toArray()[0]['id'])->toBe('condition-one')
        ->and($definition->summaries)->toHaveCount(1)
        ->and($definition->summaries[0]->id)->toBe($summary->id)
        ->and($definition->summaries[0]->name)->toBe('By author')
        ->and($definition->summaries[0]->configuration['grouping']['columns'][0]['field_name'])->toBe('user.name');
});

it('keeps an aggregate column while aggregation columns are switched off', function (): void {
    $report = inspectorPostReport(['title' => 'Headline'], attributes: [
        'data_model' => User::class,
        'columns' => [
            inspectorColumn('name', 'Name'),
            [
                'field' => 'id',
                'label' => 'Orders',
                'type' => 'number',
                'aggregate_function' => 'count',
                'relationship' => 'orders',
                'classification' => 'aggregate',
            ],
        ],
    ]);

    config(['data-lens.features.aggregation.columns_enabled' => false]);

    $report = $report->fresh();
    $definition = app(ReportInspector::class)->definitionOf($report);

    expect($report->columns->toCollection())->toHaveCount(1)
        ->and(collect($definition->columns)->map(fn ($column): ?string => $column->classification?->value)->all())
        ->toContain('aggregate')
        ->and($definition->columns)->toHaveCount(2);
});

it('keeps an aggregate filter while aggregation filters are switched off', function (): void {
    $report = inspectorPostReport(['title' => 'Headline'], [[
        'type' => 'filter_group',
        'data' => ['logic_operator' => 'and', 'expressions' => [
            ['type' => 'aggregate_expression', 'data' => [
                'relationship' => 'user', 'aggregate_function' => 'count', 'field' => 'id', 'operator' => 'greater_than', 'value' => 1,
            ]],
        ]],
    ]]);

    config(['data-lens.features.aggregation.filters_enabled' => false]);

    $definition = app(ReportInspector::class)->definitionOf($report->fresh());

    expect($report->fresh()->filters->first()->data->expressions->toArray())->toBeEmpty()
        ->and($definition->filterGroups[0]->data->expressions->toArray())->toHaveCount(1);
});

it('describes the report with count, labels and at most five sample rows', function (): void {
    Post::factory()->count(7)->create();

    $description = app(ReportInspector::class)->describe(
        inspectorPostReport(['title' => 'Headline', 'user.name' => 'Author'])->fresh(),
    );

    expect($description->rowCount)->toBe(7)
        ->and($description->columnLabels)->toBe(['title' => 'Headline', 'user.name' => 'Author'])
        ->and($description->sampleRows)->toHaveCount(5)
        ->and(array_keys($description->sampleRows[0]))->toBe(['title', 'user.name']);
});

it('keeps every column when two columns read the same field', function (): void {
    Post::factory()->create(['title' => 'Hello']);

    $description = app(ReportInspector::class)->describe(
        inspectorPostReport([], attributes: ['columns' => [
            inspectorColumn('title', 'Title'),
            inspectorColumn('content', 'Body'),
            inspectorColumn('title', 'Display title'),
            inspectorColumn('title', 'Third title'),
        ]])->fresh(),
    );

    expect($description->columnLabels)->toBe(['title' => 'Title', 'content' => 'Body', 'title__2' => 'Display title', 'title__3' => 'Third title'])
        ->and(array_keys($description->sampleRows[0]))->toBe(['title', 'content', 'title__2', 'title__3'])
        ->and($description->sampleRows[0]['title__2'])->toBe('Hello');
});

it('samples the first rows the report page shows', function (): void {
    foreach (['First', 'Second', 'Third'] as $title) {
        Post::factory()->create(['title' => $title]);
    }

    DB::enableQueryLog();
    $rows = app(ReportDataService::class)->getSampleValues(inspectorPostReport(['title' => 'Title']), 2);
    $queries = array_column(DB::getQueryLog(), 'query');

    expect($rows)->toBe([['First'], ['Second']])
        ->and(end($queries))->toContain('order by `posts`.`id` asc limit 2');
});

it('keeps a column whose own field name looks like a repeated key', function (): void {
    $this->partialMock(ReportDataService::class, function ($mock): void {
        $mock->shouldReceive('getCount')->andReturn(1);
        $mock->shouldReceive('getSampleValues')->andReturn([['First', 'Second', 'Own']]);
    });

    $description = app(ReportInspector::class)->describe(
        inspectorPostReport([], attributes: ['columns' => [
            inspectorColumn('title', 'Title'),
            inspectorColumn('title', 'Title again'),
            inspectorColumn('title__2', 'Own field'),
        ]])->fresh(),
    );

    expect($description->columnLabels)->toHaveCount(3)
        ->and($description->columnLabels['title__2'])->toBe('Own field')
        ->and($description->sampleRows[0]['title__2'])->toBe('Own')
        ->and(array_search('Title again', $description->columnLabels, true))->toBe('title__3');
});

it('caps sample rows at the configured size', function (): void {
    config(['data-lens.builder.sample_rows' => 2]);
    Post::factory()->count(4)->create();

    $description = app(ReportInspector::class)->describe(inspectorPostReport(['title' => 'Headline'])->fresh());

    expect($description->sampleRows)->toHaveCount(2);
});

it('keys sample rows by column even when the column has an alias', function (): void {
    Post::factory()->create(['title' => 'Hello']);
    $column = inspectorColumn('title', 'Headline');
    $column['alias'] = ['alias' => 'headline', 'use_for_exports' => false, 'use_for_schedules' => false];

    $description = app(ReportInspector::class)->describe(
        inspectorPostReport([], attributes: ['columns' => [$column]])->fresh(),
    );

    expect($description->sampleRows[0])->toBe(['title' => 'Hello']);
});

it('writes the definition as one plain sentence', function (): void {
    $report = inspectorPostReport(['title' => 'Headline', 'user.name' => 'Author'], inspectorTitleFilter('A'));
    CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'name' => 'By author',
        'configuration' => ['grouping' => ['columns' => [['field_name' => 'user.name']]], 'aggregations' => []],
    ]);

    $text = app(ReportInspector::class)->describe($report->fresh())->definitionText;

    expect($text)->toStartWith('Posts, filtered to ')
        ->toContain('Title starts with “A”')
        ->toEndWith(', grouped by Author')
        ->not->toContain(Post::class);
});

it('describes an unfiltered report by its records alone', function (): void {
    $text = app(ReportInspector::class)->describe(inspectorPostReport(['title' => 'Headline'])->fresh())->definitionText;

    expect($text)->toBe('Posts');
});

it('joins conditions with the group and report logic words', function (): void {
    $group = fn (string $logic, array $values): array => [
        'type' => 'filter_group',
        'data' => ['logic_operator' => $logic, 'expressions' => array_map(
            fn (string $value): array => ['type' => 'field_expression', 'data' => ['field' => 'title', 'operator' => 'contains', 'value' => $value]],
            $values,
        )],
    ];

    $report = inspectorPostReport(
        ['title' => 'Headline'],
        [$group('and', ['x', 'y']), $group('or', ['z'])],
        ['settings' => ['filters' => ['global_logic_operator' => 'or']]],
    );

    $text = app(ReportInspector::class)->describe($report->fresh())->definitionText;

    expect($text)->toContain('(Title contains “x” and Title contains “y”) or Title contains “z”');
});

it('keys sample rows by column when an alias repeats another column name', function (): void {
    Post::factory()->create(['title' => 'Real title', 'content' => 'Secret body']);
    $aliased = inspectorColumn('content', 'Body');
    $aliased['alias'] = ['alias' => 'title', 'use_for_exports' => false, 'use_for_schedules' => false];

    $description = app(ReportInspector::class)->describe(
        inspectorPostReport([], attributes: ['columns' => [inspectorColumn('title', 'Title'), $aliased]])->fresh(),
    );

    expect($description->sampleRows[0])->toBe(['title' => 'Real title', 'content' => 'Secret body']);
});

it('returns no sample rows and runs no sample query when the configured size is not positive', function (mixed $size): void {
    Post::factory()->count(3)->create();
    config(['data-lens.builder.sample_rows' => $size]);
    $report = inspectorPostReport(['title' => 'Headline'])->fresh();

    DB::enableQueryLog();
    $description = app(ReportInspector::class)->describe($report);
    $postQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "posts"') || str_contains($query['query'], 'from `posts`'));

    expect($description->sampleRows)->toBe([])
        ->and($description->rowCount)->toBe(3)
        ->and($postQueries)->toHaveCount(1);
})->with([0, -3, 'many']);

it('caps sample rows at five with the default and with a larger configured size', function (mixed $size): void {
    Post::factory()->count(16)->create();

    if ($size !== null) {
        config(['data-lens.builder.sample_rows' => $size]);
    }

    $description = app(ReportInspector::class)->describe(inspectorPostReport(['title' => 'Headline'])->fresh());

    expect($description->sampleRows)->toHaveCount(5);
})->with([null, 99]);

it('counts the rows once', function (): void {
    Post::factory()->count(3)->create();
    $report = inspectorPostReport(['title' => 'Headline'])->fresh();

    DB::enableQueryLog();
    app(ReportInspector::class)->describe($report);
    $counts = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains(strtolower($query['query']), 'count('));

    expect($counts)->toHaveCount(1);
});

it('refuses to describe a report when tenant awareness is on and no tenant resolves', function (): void {
    Post::factory()->count(2)->create();
    $report = inspectorPostReport(['title' => 'Headline'])->fresh();
    config(['data-lens.tenant_aware' => true]);

    DB::enableQueryLog();

    expect(fn () => app(ReportInspector::class)->describe($report))
        ->toThrow(InvalidReportDefinition::class, 'This report can\'t be read without a workspace.')
        ->and(DB::getQueryLog())->toBe([]);
});

it('words the description from the filters that are applied', function (): void {
    $report = inspectorPostReport(['title' => 'Headline'], [[
        'type' => 'filter_group',
        'data' => ['logic_operator' => 'and', 'expressions' => [
            ['type' => 'aggregate_expression', 'data' => [
                'relationship' => 'user', 'aggregate_function' => 'count', 'field' => 'id', 'operator' => 'greater_than', 'value' => 1,
            ]],
        ]],
    ]]);

    config(['data-lens.features.aggregation.filters_enabled' => false]);

    expect(app(ReportInspector::class)->describe($report->fresh())->definitionText)->toBe('Posts');
});

it('names grouped fields by their label and never shows codes', function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    $section = CustomFieldSection::withoutGlobalScopes()->create([
        'entity_type' => Contact::class, 'code' => 'main', 'name' => 'Main', 'type' => 'section', 'active' => true,
    ]);
    CustomField::withoutGlobalScopes()->create([
        'entity_type' => Contact::class,
        'custom_field_section_id' => $section->getKey(),
        'code' => 'ssn_last4',
        'name' => 'Last four of SSN',
        'type' => 'text',
        'active' => true,
    ]);

    $report = inspectorPostReport(['name' => 'Name'], attributes: ['data_model' => Contact::class]);

    foreach (['custom_fields::ssn_last4', 'name__2'] as $field) {
        CustomReportSummary::factory()->create([
            'custom_report_id' => $report->id,
            'name' => $field,
            'configuration' => ['grouping' => ['columns' => [['field_name' => $field]]], 'aggregations' => []],
        ]);
    }

    $text = app(ReportInspector::class)->describe($report->fresh())->definitionText;

    expect($text)->toEndWith(', grouped by Last four of SSN and Name')
        ->not->toContain('custom_fields')
        ->not->toContain('__');
});
