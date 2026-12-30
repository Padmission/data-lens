<?php

declare(strict_types=1);

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Livewire\Livewire;
use Padmission\DataLens\Concerns\HasDataLensMorphTargets;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Resources\CustomReportResource\Pages\CreateCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;

function fallbackColumnState(array $fallback): array
{
    return [
        'uuid-fallback' => [
            'field' => 'fb_test',
            'label' => 'First Available Value',
            'type' => ColumnType::TEXT->value,
            'relationship' => null,
            'classification' => ColumnClassification::FALLBACK->value,
            'settings' => ['classification' => ColumnClassification::FALLBACK->value],
            'format' => [],
            'fallback' => $fallback,
        ],
    ];
}

function createReportComponent(array $columns)
{
    $user = User::factory()->create();
    test()->actingAs($user);

    return Livewire::test(CreateCustomReport::class)
        ->set('data.name', 'Fallback Report')
        ->set('data.data_model', Post::class)
        ->set('data.columns', $columns)
        ->call('create');
}

// The rule has to sit on a component Filament actually renders an error for.
// On the hidden `fallback` field the save was refused with nothing on screen.
test('an unconfigured fallback column reports its error on the visible label field', function (): void {
    createReportComponent(fallbackColumnState([]))
        ->assertHasFormErrors(['columns.uuid-fallback.label']);
});

test('a fallback column with an empty source list is rejected', function (): void {
    createReportComponent(fallbackColumnState(['sources' => [], 'treat_blank_as_missing' => true]))
        ->assertHasFormErrors(['columns.uuid-fallback.label']);
});

test('a configured fallback column passes validation', function (): void {
    createReportComponent(fallbackColumnState([
        'sources' => [
            ['type' => 'column', 'field' => 'title'],
            ['type' => 'literal', 'literal' => 'None'],
        ],
        'treat_blank_as_missing' => true,
    ]))->assertHasNoFormErrors(['columns.uuid-fallback.label']);
});

// The modal enforces two sources, but a report saved before that rule existed
// must stay editable rather than becoming impossible to re-save.
test('an already-saved single source column is not blocked by the form rule', function (): void {
    createReportComponent(fallbackColumnState([
        'sources' => [['type' => 'column', 'field' => 'title']],
        'treat_blank_as_missing' => true,
    ]))->assertHasNoFormErrors(['columns.uuid-fallback.label']);
});

test('a simple column is never held to the fallback rule', function (): void {
    createReportComponent([
        'uuid-simple' => [
            'field' => 'title',
            'label' => 'Title',
            'type' => ColumnType::TEXT->value,
            'relationship' => null,
            'classification' => ColumnClassification::SIMPLE->value,
            'settings' => ['classification' => ColumnClassification::SIMPLE->value],
            'format' => [],
            'fallback' => [],
        ],
    ])->assertHasNoFormErrors(['columns.uuid-simple.label']);
});

// Exclusions can change after a report is saved. A stale source must not lock
// the whole report: it renders NULL, and the modal refuses it on the next edit.
test('a fallback source that became excluded does not block saving the report', function (string $configKey, array $excluded, array $source): void {
    config()->set($configKey, $excluded);

    createReportComponent(fallbackColumnState([
        'sources' => [$source, ['type' => 'literal', 'literal' => 'None']],
        'treat_blank_as_missing' => true,
    ]))->assertHasNoFormErrors(['columns.uuid-fallback.fallback', 'columns.uuid-fallback.label']);
})->with([
    'excluded column' => ['data-lens.excluded_columns.global', ['content'], ['type' => 'column', 'field' => 'content']],
    'excluded relationship' => ['data-lens.excluded_relationships', ['user'], ['type' => 'column', 'relationship' => 'user', 'field' => 'name']],
]);

test('the fallback modal refuses an excluded source on the field being picked', function (array $source, ?string $error): void {
    config()->set('data-lens.excluded_columns.global', [...(array) config('data-lens.excluded_columns.global'), 'content']);
    config()->set('data-lens.excluded_relationships', ['user']);

    $saved = ['sources' => [['type' => 'column', 'field' => 'title'], ['type' => 'literal', 'literal' => 'None']], 'treat_blank_as_missing' => true];

    test()->actingAs(User::factory()->create());

    $component = Livewire::test(CreateCustomReport::class)
        ->set('data.name', 'Fallback Report')
        ->set('data.data_model', Post::class)
        ->set('data.columns', fallbackColumnState($saved))
        ->call('mountAction', 'configureFallbackSources', [], ['schemaComponent' => 'form.columns.uuid-fallback'])
        ->set('mountedActions.0.data.sources', [
            'picked' => ['type' => 'column', 'relationship' => null, 'literal' => null, ...$source],
            'last' => ['type' => 'literal', 'relationship' => null, 'field' => null, 'literal' => 'None'],
        ])
        ->call('callMountedAction');

    expect($component->errors()->first('mountedActions.0.data.sources.picked.field'))->toBe($error ?? '')
        ->and($component->get('data.columns.uuid-fallback.fallback.sources.0.field'))->toBe($error === null ? $source['field'] : 'title');
})->with([
    'excluded column' => [['field' => 'content'], "This field isn't available for this report."],
    'excluded relationship' => [['relationship' => 'user', 'field' => 'name'], "This relationship isn't available for this report."],
    'allowed column' => [['field' => 'published_at'], null],
]);

function openFallbackModal(array $sources, string $model = Post::class)
{
    test()->actingAs(User::factory()->create());

    return Livewire::test(CreateCustomReport::class)
        ->set('data.name', 'Fallback Report')
        ->set('data.data_model', $model)
        ->set('data.columns', fallbackColumnState(['sources' => $sources, 'treat_blank_as_missing' => true]))
        ->call('mountAction', 'configureFallbackSources', [], ['schemaComponent' => 'form.columns.uuid-fallback']);
}

function setPickedSource($component, array $source)
{
    return $component->set('mountedActions.0.data.sources', [
        'picked' => ['type' => 'column', 'relationship' => null, 'field' => null, 'literal' => null, ...$source],
        'last' => ['type' => 'literal', 'relationship' => null, 'field' => null, 'literal' => 'None'],
    ]);
}

function openRelationshipPath($component)
{
    return $component->call('mountAction', 'configureDeepRelationship', [], ['schemaComponent' => 'mountedActionSchema0.sources.picked.relationship']);
}

function savedSources($component): array
{
    return $component->get('data.columns.uuid-fallback.fallback.sources');
}

const LAST_SOURCE = ['type' => 'literal', 'literal' => 'None'];

test('the link button builds a nested path and clears only the field', function (): void {
    $component = setPickedSource(openFallbackModal([['type' => 'column', 'field' => 'title'], LAST_SOURCE]), ['relationship' => 'user', 'field' => 'name']);

    openRelationshipPath($component)
        ->set('mountedActions.1.data.level2', 'country')
        ->call('callMountedAction')
        ->assertHasNoErrors();

    expect($component->get('mountedActions.0.data.sources.picked'))
        ->toMatchArray(['type' => 'column', 'relationship' => 'user.country', 'field' => null]);

    $component->assertMountedActionModalSee(['Selected: user → country', 'user (+1)'])
        ->set('mountedActions.0.data.sources.picked.field', 'code')
        ->call('callMountedAction')
        ->assertHasNoErrors();

    expect(savedSources($component)[0])->toMatchArray(['relationship' => 'user.country', 'field' => 'code']);
    $component->assertSee('User.Country.Code');
});

test('the link button refuses a to-many relation', function (): void {
    $component = setPickedSource(openFallbackModal([['type' => 'column', 'field' => 'title'], LAST_SOURCE]), ['relationship' => 'user']);

    openRelationshipPath($component)
        ->set('mountedActions.1.data.level2', 'posts')
        ->call('callMountedAction')
        ->assertHasErrors(['mountedActions.1.data.level2']);

    expect($component->get('mountedActions.0.data.sources.picked.relationship'))->toBe('user');
});

test('a saved nested source survives reopening and saving the modal', function (): void {
    $saved = ['type' => 'column', 'relationship' => 'user.country', 'field' => 'name', 'literal' => null];
    $component = openFallbackModal([$saved, LAST_SOURCE])->call('callMountedAction')->assertHasNoErrors();

    expect(savedSources($component)[0])->toEqual($saved);
});

test('the modal refuses a crafted path', function (string $path, string $field, string $error): void {
    config()->set('data-lens.columns.max_relationship_depth', 2);

    $component = setPickedSource(openFallbackModal([['type' => 'column', 'field' => 'title'], LAST_SOURCE]), ['relationship' => $path, 'field' => $field])
        ->call('callMountedAction');

    expect($component->errors()->first('mountedActions.0.data.sources.picked.relationship'))->toBe($error)
        ->and(savedSources($component)[0]['field'])->toBe('title');
})->with([
    'to-many' => ['user.posts', 'title', "This relationship isn't available for this report."],
    'to-many in the middle' => ['user.posts.user', 'name', "This relationship isn't available for this report."],
    'not a relation' => ['user.nothing', 'name', "This relationship isn't available for this report."],
    'too deep' => ['user.country.primaryPost', 'title', 'Choose a relationship path of 2 levels or fewer.'],
]);

test('a saved source deeper than the limit is kept', function (): void {
    config()->set('data-lens.columns.max_relationship_depth', 2);

    $saved = ['type' => 'column', 'relationship' => 'user.country.primaryPost', 'field' => 'title', 'literal' => null];
    $component = openFallbackModal([$saved, LAST_SOURCE])->call('callMountedAction')->assertHasNoErrors();

    expect(savedSources($component)[0])->toEqual($saved);
});

class FallbackFormShoutCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): string
    {
        return strtoupper((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        return (string) $value;
    }
}

class FallbackFormPost extends Post
{
    use HasDataLensMorphTargets;

    protected $table = 'posts';

    protected $casts = ['content' => 'encrypted', 'title' => FallbackFormShoutCast::class];

    public function secondPost(): HasOne
    {
        return $this->hasOne(Post::class, 'user_id', 'user_id')->having('title', 'x');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'missing_id');
    }

    public function sequel(): HasOne
    {
        return $this->hasOne(Post::class, 'missing_id');
    }

    public function latestSequel(): HasOne
    {
        return $this->hasOne(Post::class, 'missing_id')->latestOfMany();
    }

    public function sibling(): HasOne
    {
        return $this->hasOne(Post::class, 'user_id', 'missing_id');
    }

    public function pinnedPost(): MorphOne
    {
        return $this->morphOne(Post::class, 'pinned', 'missing_type', 'user_id');
    }

    public function subject(): MorphTo
    {
        return $this->morphTo('subject', 'missing_type', 'user_id');
    }

    public static function dataLensMorphTargets(): array
    {
        return ['subject' => [User::class]];
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'missing_id');
    }

    public function throughUser(string $firstKey = 'id', string $secondKey = 'user_id', string $localKey = 'user_id', string $secondLocalKey = 'id'): HasOneThrough
    {
        return $this->hasOneThrough(Contact::class, User::class, $firstKey, $secondKey, $localKey, $secondLocalKey);
    }

    public function throughFirstKey(): HasOneThrough
    {
        return $this->throughUser(firstKey: 'missing_id');
    }

    public function throughSecondKey(): HasOneThrough
    {
        return $this->throughUser(secondKey: 'missing_id');
    }

    public function throughLocalKey(): HasOneThrough
    {
        return $this->throughUser(localKey: 'missing_id');
    }

    public function throughSecondLocalKey(): HasOneThrough
    {
        return $this->throughUser(secondLocalKey: 'missing_id');
    }
}

test('the modal offers only fields a fallback can show', function (): void {
    $component = openFallbackModal([['type' => 'column', 'field' => 'title'], ['type' => 'literal', 'literal' => 'None']], FallbackFormPost::class);

    setPickedSource($component, ['field' => 'content'])->call('callMountedAction');

    expect($component->errors()->first('mountedActions.0.data.sources.picked.field'))->toBe("This field isn't available for this report.")
        ->and(savedSources($component)[0]['field'])->toBe('title');
});

test('the modal offers a field with a class cast', function (): void {
    $component = openFallbackModal([['type' => 'column', 'field' => 'published_at'], ['type' => 'literal', 'literal' => 'None']], FallbackFormPost::class);

    setPickedSource($component, ['field' => 'title'])->call('callMountedAction');

    expect($component->errors()->all())->toBe([])
        ->and(savedSources($component)[0]['field'])->toBe('title');
});

test('the modal keeps a saved field a fallback cannot show', function (): void {
    $component = openFallbackModal([['type' => 'column', 'field' => 'content'], ['type' => 'literal', 'literal' => 'None']], FallbackFormPost::class)
        ->call('callMountedAction');

    expect($component->errors()->all())->toBe([])
        ->and(savedSources($component)[0]['field'])->toBe('content');
});

test('the modal says so when a fallback cannot follow a path', function (string $path, string $field): void {
    $component = openFallbackModal([['type' => 'column', 'field' => 'title'], ['type' => 'literal', 'literal' => 'None']], FallbackFormPost::class);

    setPickedSource($component, ['relationship' => $path, 'field' => $field])->call('callMountedAction');

    expect($component->errors()->all())->toContain("This relationship can't be used in a fallback column. Choose another one.")
        ->and(savedSources($component)[0]['field'])->toBe('title')
        ->and(savedSources($component)[0]['relationship'] ?? null)->toBeNull();
})->with([
    'state that would be lost' => ['secondPost', 'title'],
    'a key its own table does not have' => ['reviewer', 'name'],
    'a key the related table does not have' => ['sequel', 'title'],
    'a one-of-many on a key the related table does not have' => ['latestSequel', 'title'],
    'a local key its own table does not have' => ['sibling', 'title'],
    'an owner key the related table does not have' => ['editor', 'name'],
    'a morph type the related table does not have' => ['pinnedPost', 'title'],
    'a morph type its own table does not have' => ['subject@' . User::class, 'name'],
    'a through relation without its first key' => ['throughFirstKey', 'name'],
    'a through relation without its second key' => ['throughSecondKey', 'name'],
    'a through relation without its local key' => ['throughLocalKey', 'name'],
    'a through relation without its second local key' => ['throughSecondLocalKey', 'name'],
]);
