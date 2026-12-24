<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Padmission\DataLens\Contracts\HasDataLensVirtualColumns;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Data\VirtualColumnDefinition;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Support\FallbackExpressionCompiler;
use Padmission\DataLens\Support\RelationColumnExpressionCompiler;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\ScopedOrder;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;
use Relaticle\CustomFields\Models\CustomFieldValue;

class NestedFallbackUser extends User implements HasDataLensVirtualColumns
{
    protected $table = 'users';

    public function latestPost(): HasOne
    {
        return $this->hasOne(Post::class, 'user_id')->latestOfMany();
    }

    public function featuredPost(): HasOne
    {
        return $this->hasOne(Post::class, 'user_id')->ofMany(
            ['published_at' => 'max', 'id' => 'max'],
            fn (Builder $query): Builder => $query->where('content', 'featured'),
        );
    }

    public function latestContact(): HasOne
    {
        return $this->hasOne(NestedFallbackContact::class, 'user_id')->latestOfMany();
    }

    public function latestScopedOrder(): HasOne
    {
        return $this->hasOne(ScopedOrder::class, 'user_id')->latestOfMany();
    }

    public function people(): HasMany
    {
        return $this->hasMany(NestedFallbackContact::class, 'user_id');
    }

    public static function dataLensVirtualColumns(): array
    {
        return [
            'shouted_name' => VirtualColumnDefinition::make('shouted_name')->expression(fn (string $table): string => "UPPER({$table}.name)"),
        ];
    }
}

class NestedFallbackContact extends Contact
{
    public function owner(): BelongsTo
    {
        return $this->belongsTo(NestedFallbackUser::class, 'user_id');
    }

    public function above(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function latestChild(): HasOne
    {
        return $this->hasOne(self::class, 'parent_id')->latestOfMany();
    }
}

function nestedFallbackReport(array $sources, string $model = NestedFallbackContact::class): CustomReport
{
    return CustomReport::factory()->create([
        'data_model' => $model,
        'columns' => [[
            'field' => 'fb_nested',
            'label' => 'Best Available',
            'type' => ColumnType::TEXT->value,
            'classification' => ColumnClassification::FALLBACK->value,
            'fallback' => ['sources' => $sources, 'treat_blank_as_missing' => true],
        ]],
    ]);
}

function nestedFallbackValue(CustomReport $report, int $id): mixed
{
    return app(ReportDataService::class)->buildQuery($report)->whereKey($id)->first()->fallback_fb_nested;
}

function nestedSource(string $relationship, string $field): array
{
    return ['type' => 'column', 'relationship' => $relationship, 'field' => $field];
}

const NO_VALUE = ['type' => 'literal', 'literal' => 'None'];

/**
 * Two of everything, with decoys that a wrong correlation, a missing scope or a bare
 * limit 1 would return instead.
 */
function seedNestedRecords(): void
{
    foreach (['A', 'B'] as $name) {
        $country = Country::create(['name' => "Country {$name}", 'code' => $name]);
        $user = NestedFallbackUser::create(['name' => "User {$name}", 'email' => "{$name}@example.test", 'password' => 'x', 'country_id' => $country->id]);

        Post::create(['title' => "Featured {$name}", 'content' => 'featured', 'user_id' => $user->id, 'published_at' => '2026-03-01']);
        Post::create(['title' => "Old featured {$name}", 'content' => 'featured', 'user_id' => $user->id, 'published_at' => '2026-01-01']);
        Post::create(['title' => "Newest {$name}", 'content' => 'plain', 'user_id' => $user->id, 'published_at' => '2026-05-01']);
        Post::create(['title' => "Deleted {$name}", 'content' => 'featured', 'user_id' => $user->id, 'published_at' => '2026-06-01'])->delete();

        Order::factory()->create(['user_id' => $user->id, 'status' => 'active', 'total' => 10 + $user->id]);
        Order::factory()->create(['user_id' => $user->id, 'status' => 'pending', 'total' => 999]);

        $root = NestedFallbackContact::create(['name' => "Root {$name}", 'user_id' => $user->id]);
        $first = NestedFallbackContact::create(['name' => "First {$name}", 'user_id' => $user->id, 'parent_id' => $root->id]);
        NestedFallbackContact::create(['name' => "Grandchild {$name}", 'user_id' => null, 'parent_id' => $first->id]);
        $second = NestedFallbackContact::create(['name' => "Second {$name}", 'user_id' => $user->id, 'parent_id' => $root->id]);
        NestedFallbackContact::create(['name' => "Under second {$name}", 'user_id' => null, 'parent_id' => $second->id]);
    }
}

it('reads the row Eloquent resolves for every record', function (string $model, string $path, string $field): void {
    seedNestedRecords();

    $compiled = RelationColumnExpressionCompiler::compile(new $model, $path, $field);

    expect($compiled)->not->toBeNull();

    $rows = $model::query()->select('*')->selectRaw("{$compiled->sql} as resolved", $compiled->bindings)->get();
    $expected = $rows->mapWithKeys(fn ($row): array => [$row->id => data_get($row, "{$path}.{$field}")])->all();

    expect($rows->pluck('resolved', 'id')->all())->toBe($expected)
        ->and(array_filter($expected))->not->toBeEmpty();
})->with([
    'one-of-many last' => [NestedFallbackContact::class, 'owner.latestPost', 'title'],
    'constrained one-of-many last' => [NestedFallbackContact::class, 'owner.featuredPost', 'title'],
    'one-of-many first' => [NestedFallbackUser::class, 'latestContact.above', 'name'],
    'one-of-many in the middle' => [NestedFallbackContact::class, 'above.owner.latestContact', 'name'],
    'one-of-many on the report table, then on' => [NestedFallbackContact::class, 'owner.latestContact.above', 'name'],
    'one-of-many over its own table' => [NestedFallbackContact::class, 'latestChild', 'name'],
    'one-of-many over its own table, then on' => [NestedFallbackContact::class, 'latestChild.owner', 'name'],
    'two one-of-many hops' => [NestedFallbackContact::class, 'owner.latestContact.latestChild', 'name'],
    'one-of-many through a global scope' => [NestedFallbackContact::class, 'owner.latestScopedOrder', 'total'],
    'through relation last' => [NestedFallbackContact::class, 'owner.country.latestPost', 'title'],
]);

it('reads a plain through relation deeper in a path', function (): void {
    $country = Country::create(['name' => 'Only', 'code' => 'O']);
    $user = NestedFallbackUser::create(['name' => 'U', 'email' => 'u@example.test', 'password' => 'x', 'country_id' => $country->id]);
    Post::create(['title' => 'Elsewhere', 'content' => 'x', 'user_id' => NestedFallbackUser::create(['name' => 'V', 'email' => 'v@example.test', 'password' => 'x'])->id]);
    Post::create(['title' => 'Through', 'content' => 'x', 'user_id' => $user->id]);
    $contact = NestedFallbackContact::create(['name' => 'C', 'user_id' => $user->id]);

    $report = nestedFallbackReport([nestedSource('owner.country.primaryPost', 'title'), NO_VALUE]);

    expect(nestedFallbackValue($report, $contact->id))->toBe('Through');
});

it('falls to the second source when the nested value is missing or blank', function (?string $phone): void {
    $parent = NestedFallbackContact::create(['name' => 'Parent']);
    $user = NestedFallbackUser::create(['name' => 'Owner', 'email' => 'o@example.test', 'password' => 'x']);
    NestedFallbackContact::create(['name' => 'Older', 'phone' => '555-OLD', 'user_id' => $user->id]);
    NestedFallbackContact::create(['name' => 'Latest', 'phone' => $phone, 'user_id' => $user->id, 'parent_id' => $parent->id]);
    $contact = NestedFallbackContact::create(['name' => 'Reader', 'phone' => '555-READER', 'user_id' => null, 'parent_id' => NestedFallbackContact::query()->where('name', 'Older')->value('id')]);

    $report = nestedFallbackReport([
        nestedSource('above.owner.latestContact', 'phone'),
        ['type' => 'column', 'field' => 'phone'],
        NO_VALUE,
    ]);

    expect(nestedFallbackValue($report, $contact->id))->toBe('555-READER')
        ->and(nestedFallbackValue($report, $parent->id))->toBe('None');
})->with(['null' => [null], 'blank' => ['   ']]);

it('keeps bindings in order around a nested one-of-many source', function (): void {
    seedNestedRecords();
    $contact = NestedFallbackContact::query()->where('name', 'First B')->first();

    $report = nestedFallbackReport([
        nestedSource('owner.latestScopedOrder', 'status'),
        nestedSource('owner.featuredPost', 'title'),
        ['type' => 'literal', 'literal' => 'last resort'],
    ]);

    Order::query()->update(['status' => 'pending']);

    expect(nestedFallbackValue($report, $contact->id))->toBe('Featured B');
});

it('still refuses a to-many relation anywhere in a path', function (string $path, string $field): void {
    expect(RelationColumnExpressionCompiler::compile(new NestedFallbackContact, $path, $field))->toBeNull();
})->with([
    'last' => ['owner.people', 'name'],
    'middle' => ['owner.people.owner', 'name'],
]);

it('reads a custom field from the row a one-of-many relation picks', function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    $section = CustomFieldSection::create(['entity_type' => NestedFallbackContact::class, 'code' => 'main', 'name' => 'Main', 'type' => 'section', 'active' => true]);
    $field = CustomField::create(['entity_type' => NestedFallbackContact::class, 'custom_field_section_id' => $section->getKey(), 'code' => 'note', 'name' => 'Note', 'type' => 'text', 'active' => true]);

    seedNestedRecords();

    foreach (NestedFallbackContact::query()->get() as $contact) {
        CustomFieldValue::create([
            'custom_field_id' => $field->getKey(),
            'entity_type' => NestedFallbackContact::class,
            'entity_id' => $contact->id,
            $field->getValueColumn() => "Note on {$contact->name}",
        ]);
    }

    $contact = NestedFallbackContact::query()->where('name', 'First A')->first();
    $report = nestedFallbackReport([nestedSource('owner.latestContact', 'custom_fields::note'), NO_VALUE]);

    expect(nestedFallbackValue($report, $contact->id))->toBe('Note on Second A');
});

it('reads the report\'s own virtual column', function (): void {
    $user = NestedFallbackUser::create(['name' => 'quiet', 'email' => 'q@example.test', 'password' => 'x']);

    $report = nestedFallbackReport([['type' => 'column', 'field' => 'virtual::shouted_name'], NO_VALUE], NestedFallbackUser::class);

    expect(nestedFallbackValue($report, $user->id))->toBe('QUIET');
});

it('reports a virtual column it cannot read', function (array $source): void {
    $definition = FallbackDefinition::from(['sources' => [$source, NO_VALUE]]);

    expect(FallbackExpressionCompiler::unresolvableSources($definition, new NestedFallbackContact))->toHaveCount(1);
})->with([
    'related' => [['type' => 'column', 'relationship' => 'owner', 'field' => 'virtual::shouted_name']],
    'unknown' => [['type' => 'column', 'field' => 'virtual::nope']],
]);
