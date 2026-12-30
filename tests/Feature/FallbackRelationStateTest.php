<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Support\FallbackExpressionCompiler;
use Padmission\DataLens\Support\RelationColumnExpressionCompiler;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Relaticle\CustomFields\Models\Concerns\UsesCustomFields;
use Relaticle\CustomFields\Models\Contracts\HasCustomFields;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;
use Relaticle\CustomFields\Models\CustomFieldValue;

/**
 * Reaches its related table through posts and then users, as packages for deeper through relations do.
 */
class RelationStateTwoTablesThrough extends HasOneThrough
{
    protected function performJoin(?Builder $query = null): void
    {
        ($query ?? $this->query)
            ->join('posts', 'posts.id', '=', 'contacts.parent_id')
            ->join('users', fn (JoinClause $join) => $join->on('users.id', '=', 'posts.user_id')->where('users.email', '<>', 'nobody@example.test'));
    }
}

class RelationStateUser extends User
{
    protected $table = 'users';

    public function home(): BelongsTo
    {
        return $this->belongsTo(RelationStateCountry::class, 'country_id');
    }

    public function throughOwnTableContact(): HasOneThrough
    {
        return $this->hasOneThrough(RelationStateContact::class, self::class, 'id', 'user_id')
            ->join('contacts as parents', fn (JoinClause $join) => $join->on('parents.id', '=', 'contacts.parent_id')->where('parents.name', 'Root B'))
            ->orderByDesc('contacts.id')
            ->select('contacts.*');
    }

    public function latestThroughOwnTableContact(): HasOneThrough
    {
        return $this->hasOneThrough(RelationStateContact::class, self::class, 'id', 'user_id')->latestOfMany();
    }

    public function newestContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->latest('id');
    }

    public function namedContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->where('name', 'First');
    }

    public function eitherContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')
            ->where(fn (Builder $query): Builder => $query->where('name', 'First')->orWhereNull('name'));
    }

    public function rawContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->whereRaw("contacts.name = 'First'")->orderByRaw('id desc');
    }

    public function rawFilteredContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->whereRaw("contacts.name <> 'zz'")->orderByRaw('contacts.id desc');
    }

    public function rawInsideExistsContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')
            ->whereHas('owner', fn (Builder $query): Builder => $query->whereRaw("users.name <> 'zz' and contacts.name = 'Second'"));
    }

    public function expressionContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->where(DB::raw('lower(contacts.name)'), 'second');
    }

    public function rawScopedContact(): HasOne
    {
        return $this->hasOne(RelationStateRawContact::class, 'user_id');
    }

    public function selfJoinedLatestContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->latestOfMany()->join('users', 'users.id', '=', 'contacts.user_id')->select('contacts.*');
    }

    public function havingContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->having('name', 'First');
    }

    public function joinedLatestContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->latestOfMany()
            ->join('users as owners', 'owners.id', '=', 'contacts.user_id')
            ->where('owners.name', 'like', 'User%')
            ->select('contacts.*');
    }

    public function secondLatestContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->latestOfMany()->skip(1);
    }

    public function secondContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->orderBy('id')->skip(1);
    }

    public function latestSelectingContact(): HasOne
    {
        return $this->hasOne(RelationStateSelectingContact::class, 'user_id')->latestOfMany();
    }

    public function lastByNameContact(): HasOne
    {
        return $this->hasOne(RelationStateSortedContact::class, 'user_id')->orderBy('phone');
    }

    public function newestKeylessContact(): HasOne
    {
        return $this->hasOne(RelationStateKeylessContact::class, 'user_id')->latest('id');
    }

    public function busiestContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')
            ->leftJoin('contacts as children', 'children.parent_id', '=', 'contacts.id')
            ->groupBy('contacts.id')
            ->orderByRaw('count(children.id) desc')
            ->select('contacts.*');
    }

    public function newestGroupedContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')
            ->join('users as owners', 'owners.id', '=', 'contacts.user_id')
            ->select('contacts.*', 'contacts.id as contact_key')
            ->groupBy('contact_key')
            ->orderByDesc('contacts.id');
    }

    public function chosenRowsContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')
            ->fromSub(DB::table('contacts')->where('name', 'First'), 'contacts')
            ->join('users as owners', 'owners.id', '=', 'contacts.user_id')
            ->select('contacts.*');
    }

    public function noRowsContact(): HasOne
    {
        return $this->hasOne(RelationStateHiddenContact::class, 'user_id')
            ->join('users as owners', 'owners.id', '=', 'contacts.user_id')
            ->select('contacts.*');
    }

    public function secondDistinctContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')
            ->join('contacts as others', 'others.user_id', '=', 'contacts.user_id')
            ->distinct()
            ->orderBy('contacts.id')
            ->offset(1)
            ->select('contacts.*');
    }

    public function rawAliasOrderedContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')
            ->join('users as owners', 'owners.id', '=', 'contacts.user_id')
            ->select('contacts.*')
            ->selectRaw('length(contacts.name) as name_length')
            ->orderByRaw('name_length desc');
    }

    public function secondGroupedContact(): HasOne
    {
        return $this->newestGroupedContact()->offset(1);
    }
}

class RelationStateContact extends Contact
{
    public function owner(): BelongsTo
    {
        return $this->belongsTo(RelationStateUser::class, 'user_id');
    }

    public function above(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function rawOwner(): BelongsTo
    {
        return $this->belongsTo(RelationStateUser::class, 'user_id')->whereRaw("users.name <> 'User A'");
    }

    public function rawAbove(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id')->whereRaw("contacts.name <> 'Root A'");
    }

    public function rawChild(): HasOne
    {
        return $this->hasOne(self::class, 'parent_id')->whereRaw("contacts.name = 'First'");
    }

    public function anyPost(): BelongsTo
    {
        return $this->belongsTo(RelationStatePost::class, 'parent_id')->withTrashed();
    }

    public function livePost(): BelongsTo
    {
        return $this->belongsTo(RelationStatePost::class, 'parent_id');
    }

    public function payable(): BelongsTo
    {
        return $this->belongsTo(RelationStatePayable::class, 'parent_id');
    }
}

class RelationStateRawContact extends RelationStateContact
{
    protected $table = 'contacts';

    protected static function booted(): void
    {
        static::addGlobalScope('raw', fn (Builder $query): Builder => $query->whereRaw("contacts.name = 'Second'"));
    }
}

class RelationStateHiddenContact extends RelationStateContact
{
    protected $table = 'contacts';

    protected static function booted(): void
    {
        static::addGlobalScope('hidden', fn (Builder $query): Builder => $query->limit(0));
    }
}

class RelationStateKeylessContact extends RelationStateContact
{
    protected $table = 'contacts';

    protected $primaryKey = 'missing_id';
}

class RelationStateSelectingContact extends RelationStateContact
{
    protected static function booted(): void
    {
        static::addGlobalScope('selecting', fn (Builder $query): Builder => $query->addSelect(['extra' => User::query()->selectRaw('count(*)')]));
    }
}

class RelationStateSortedContact extends RelationStateContact
{
    protected static function booted(): void
    {
        static::addGlobalScope('sorted', fn (Builder $query): Builder => $query->orderByDesc('contacts.name'));
    }
}

class RelationStatePost extends Post implements HasCustomFields
{
    use UsesCustomFields;

    protected $table = 'posts';
}

class RelationStatePayable extends Payable
{
    public function payeeable(): MorphTo
    {
        return $this->morphTo('payeeable', ownerKey: 'name');
    }

    public function trashedPost(): MorphTo
    {
        return $this->morphTo('trashedPost', 'payeeable_type', 'payeeable_id')->withTrashed();
    }

    public function unscopedTarget(): MorphTo
    {
        return $this->morphTo('unscopedTarget', 'payeeable_type', 'payeeable_id')->withoutGlobalScope('raw');
    }

    public function filteredTarget(): MorphTo
    {
        return $this->morphTo('filteredTarget', 'payeeable_type', 'payeeable_id')->where('name', '<>', 'hidden');
    }

    public static function dataLensMorphTargets(): array
    {
        return [
            'payeeable' => [PayableTargetA::class, RelationStateRawTarget::class],
            'unscopedTarget' => [RelationStateRawTarget::class],
            'filteredTarget' => [RelationStateRawTarget::class],
            'trashedPost' => [RelationStatePost::class],
        ];
    }
}

class RelationStateRawTarget extends PayableTargetA
{
    public function getTable(): string
    {
        return (new PayableTargetA)->getTable();
    }

    protected static function booted(): void
    {
        static::addGlobalScope('raw', fn (Builder $query): Builder => $query
            ->whereRaw("{$query->getModel()->getTable()}.name <> '' and {$query->getModel()->getTable()}.email <> 'hidden@example.test'")
            ->whereExists(fn ($exists) => $exists->selectRaw('1')->from('users')->whereRaw("{$query->getModel()->getTable()}.name <> users.name")));
    }
}

class RelationStateCountry extends Country
{
    protected $table = 'countries';

    public function deepContact(): HasOneThrough
    {
        $contact = new RelationStateContact;

        return (new RelationStateTwoTablesThrough($contact->newQuery(), $this, new RelationStateUser, 'country_id', 'parent_id', 'id', 'id'))
            ->orderByDesc('contacts.id');
    }

    public function keyOnMiddleTableContact(): HasOneThrough
    {
        return (new RelationStateTwoTablesThrough((new RelationStateContact)->newQuery(), $this, new RelationStateUser, 'country_id', 'title', 'id', 'id'))
            ->orderByDesc('contacts.id');
    }

    public function latestJoinedContact(): HasOneThrough
    {
        return $this->hasOneThrough(RelationStateContact::class, RelationStateUser::class, 'country_id', 'user_id')
            ->ofMany(['id' => 'max'], fn (Builder $query) => $query->where('contacts.phone', '2'))
            ->join('users as authors', fn (JoinClause $join) => $join->on('authors.id', '=', 'contacts.user_id')->where('authors.name', 'User B'));
    }

    public function latestDeepContact(): HasOneThrough
    {
        $contact = new RelationStateContact;

        return (new RelationStateTwoTablesThrough($contact->newQuery(), $this, new RelationStateUser, 'country_id', 'parent_id', 'id', 'id'))
            ->ofMany(['id' => 'max'], fn (Builder $query) => $query->where('contacts.phone', '2'), 'latestDeep');
    }

    public function joinedDeepContact(): HasOneThrough
    {
        return $this->deepContact()
            ->join('users as authors', fn (JoinClause $join) => $join->on('authors.id', '=', 'posts.user_id')->where('authors.name', 'User B'))
            ->joinSub(DB::table('contacts')->select('id')->where('phone', '2'), 'chosen', 'chosen.id', '=', 'contacts.id')
            ->where('contacts.name', '<>', 'nobody')
            ->select('contacts.*');
    }

    public function qualifiedKeysContact(): HasOneThrough
    {
        return $this->hasOneThrough(RelationStateContact::class, RelationStateUser::class, 'users.country_id', 'contacts.user_id', 'id', 'id')
            ->orderByDesc('contacts.id');
    }

    public function joinedTableKeyContact(): HasOneThrough
    {
        return $this->hasOneThrough(RelationStateContact::class, RelationStateUser::class, 'homes.id', 'user_id')
            ->join('countries as homes', 'homes.id', '=', 'users.country_id')
            ->select('contacts.*');
    }

    public function joinedContact(): HasOneThrough
    {
        return $this->hasOneThrough(RelationStateContact::class, RelationStateUser::class, 'country_id', 'user_id')
            ->join('countries as homes', fn (JoinClause $join) => $join->on('homes.id', '=', 'users.country_id')->where('homes.code', 'B'))
            ->where('contacts.name', 'Second')
            ->select('contacts.*');
    }
}

/**
 * User A's newest contact has no parent and an older one does, so dropping the
 * newest before the limit answers with the older one's parent.
 */
function seedRelationState(): void
{
    foreach (['A', 'B'] as $name) {
        $country = Country::create(['name' => "Country {$name}", 'code' => $name]);
        $user = RelationStateUser::create(['name' => "User {$name}", 'email' => "{$name}@example.test", 'password' => 'x', 'country_id' => $country->id]);
        $root = RelationStateContact::create(['name' => "Root {$name}"]);
        RelationStateContact::create(['name' => 'First', 'phone' => '1', 'user_id' => $user->id, 'parent_id' => $root->id]);
        RelationStateContact::create(['name' => 'Second', 'phone' => '1', 'user_id' => $user->id, 'parent_id' => $name === 'A' ? null : $root->id]);
        RelationStateContact::create(['name' => 'Reader', 'phone' => '0', 'user_id' => null, 'parent_id' => null]);
    }
}

function expectSameRowsAsEloquent(string $model, string $path, string $field, ?string $accessPath = null): void
{
    $compiled = RelationColumnExpressionCompiler::compile(new $model, $path, $field);

    expect($compiled)->not->toBeNull();

    $rows = $model::query()->select('*')->selectRaw("{$compiled->sql} as resolved", $compiled->bindings)->get();
    $expected = $rows->mapWithKeys(fn ($row): array => [$row->id => data_get($row, ($accessPath ?? $path) . ".{$field}")])->all();

    expect($rows->pluck('resolved', 'id')->all())->toBe($expected)
        ->and(array_filter($expected))->not->toBeEmpty();
}

it('reads the row Eloquent resolves through a relation with its own conditions or order', function (string $path): void {
    seedRelationState();

    expectSameRowsAsEloquent(RelationStateContact::class, $path, 'name');
})->with([
    'unqualified order, then on' => 'owner.newestContact.owner',
    'ordered relation whose next hop is missing' => 'owner.newestContact.above',
    'unqualified condition, then on' => 'owner.namedContact.above',
    'unqualified condition last' => 'owner.namedContact',
    'unqualified nested condition, then on' => 'owner.eitherContact.above',
    'raw condition and order, then on' => 'owner.rawContact.above',
    'raw condition and order last' => 'owner.rawContact',
    'global scope that selects' => 'owner.latestSelectingContact',
    'global scope that selects, then on' => 'owner.latestSelectingContact.owner',
    'global scope that orders too' => 'owner.lastByNameContact',
    'global scope that orders too, then on' => 'owner.lastByNameContact.above',
    'raw SQL inside whereHas' => 'owner.rawInsideExistsContact',
    'raw SQL inside whereHas, then on' => 'owner.rawInsideExistsContact.above',
    'expression' => 'owner.expressionContact',
    'raw global scope' => 'owner.rawScopedContact',
    'raw belongs to' => 'rawOwner',
    'raw belongs to, then on' => 'rawOwner.newestContact',
    'raw belongs to its own table' => 'rawAbove',
    'raw has one on its own table' => 'rawChild',
    'raw has one on its own table, then on' => 'above.rawChild.owner',
    'extra join on a one-of-many' => 'owner.joinedLatestContact',
    'offset on a one-of-many' => 'owner.newestContact.owner.secondContact',
    'offset in the middle' => 'owner.secondContact.above',
]);

it('reads the row Eloquent resolves when the relation comes first', function (string $path): void {
    seedRelationState();

    expectSameRowsAsEloquent(RelationStateUser::class, $path, 'name');
})->with([
    'newestContact.above', 'lastByNameContact', 'latestSelectingContact', 'rawContact', 'rawFilteredContact',
    'rawFilteredContact.owner', 'rawInsideExistsContact', 'expressionContact', 'rawScopedContact', 'joinedLatestContact',
    'selfJoinedLatestContact', 'selfJoinedLatestContact.owner', 'secondContact', 'newestGroupedContact',
]);

it('refuses a relation whose extra state would be lost', function (string $model, string $path): void {
    expect(RelationColumnExpressionCompiler::compile(new $model, $path, 'name'))->toBeNull()
        ->and(RelationColumnExpressionCompiler::compileKey(new $model, $path))->toBeNull();
})->with([
    'having' => [RelationStateContact::class, 'owner.havingContact'],
    'having on the first relation' => [RelationStateUser::class, 'havingContact'],
    'a middle record without its key column' => [RelationStateUser::class, 'newestKeylessContact.owner'],
    'a report record without its key column' => [RelationStateKeylessContact::class, 'rawAbove'],
    'a group ordered by a total' => [RelationStateUser::class, 'busiestContact'],
    'an offset over groups' => [RelationStateUser::class, 'secondGroupedContact'],
    'rows read from a subquery' => [RelationStateUser::class, 'chosenRowsContact'],
    'a scope that leaves no rows' => [RelationStateUser::class, 'noRowsContact'],
    'an offset over distinct rows' => [RelationStateUser::class, 'secondDistinctContact'],
    'raw ordering on a selected name' => [RelationStateUser::class, 'rawAliasOrderedContact'],
]);

it('reads the row Eloquent resolves through a has-one-through', function (string $path): void {
    seedRelationState();

    expectSameRowsAsEloquent(RelationStateCountry::class, $path, 'id');
})->with([
    'with an extra join' => 'joinedContact',
    'with keys that name their table' => 'qualifiedKeysContact',
    'with a key on a table it joins itself' => 'joinedTableKeyContact',
]);

it('reads the row Eloquent resolves through more than one table', function (string $model, string $path): void {
    seedRelationState();

    foreach (RelationStateUser::all() as $user) {
        $post = Post::create(['title' => 'Post', 'content' => 'Body', 'user_id' => $user->id]);

        foreach (['1', '2', '3'] as $phone) {
            RelationStateContact::create(['name' => "{$user->name} {$phone}", 'phone' => $phone, 'user_id' => $user->id, 'parent_id' => $post->id]);
        }
    }

    expectSameRowsAsEloquent($model, $path, 'name');
})->with([
    'alone' => [RelationStateCountry::class, 'deepContact'],
    'last' => [RelationStateContact::class, 'owner.home.deepContact'],
    'with a key on the table in the middle' => [RelationStateCountry::class, 'keyOnMiddleTableContact'],
    'first, then on' => [RelationStateCountry::class, 'deepContact.owner'],
    'with extra joins' => [RelationStateCountry::class, 'joinedDeepContact'],
    'with extra joins, last' => [RelationStateUser::class, 'home.joinedDeepContact'],
    'through the table the relation starts from' => [RelationStateUser::class, 'throughOwnTableContact'],
    'latest of many' => [RelationStateCountry::class, 'latestDeepContact'],
    'latest of many, last' => [RelationStateContact::class, 'owner.home.latestDeepContact'],
    'latest of many with an extra join' => [RelationStateCountry::class, 'latestJoinedContact'],
    'latest of many with an extra join, then on' => [RelationStateUser::class, 'home.latestJoinedContact.owner'],
    'latest of many through the table the relation starts from' => [RelationStateUser::class, 'latestThroughOwnTableContact'],
]);

it('finds nothing past the one row of a one-of-many', function (): void {
    seedRelationState();
    $compiled = RelationColumnExpressionCompiler::compile(new RelationStateUser, 'secondLatestContact', 'name');

    expect(RelationStateUser::query()->selectRaw("{$compiled->sql} as resolved", $compiled->bindings)->pluck('resolved')->filter()->all())->toBe([])
        ->and(RelationStateUser::query()->get()->pluck('secondLatestContact')->filter()->all())->toBe([]);
});

it('applies raw SQL, conditions and removed scopes of a morph target', function (string $relation, array $expected): void {
    foreach (['shown', 'hidden'] as $name) {
        $target = RelationStateRawTarget::create(['name' => $name, 'email' => "{$name}@example.test"]);
        $payable = RelationStatePayable::create(['amount' => 1, 'payeeable_type' => RelationStateRawTarget::class, 'payeeable_id' => $target->id]);
        RelationStateContact::create(['name' => $name, 'parent_id' => $payable->id]);
    }

    User::factory()->create();

    foreach ([RelationStatePayable::class => $relation, RelationStateContact::class => "payable.{$relation}"] as $model => $path) {
        $compiled = RelationColumnExpressionCompiler::compile(new $model, $path . '@' . RelationStateRawTarget::class, 'name');
        $rows = $model::query()->select('*')->selectRaw("{$compiled->sql} as resolved", $compiled->bindings)->get();

        expect($rows->pluck('resolved')->all())->toBe($expected)
            ->and($rows->map(fn ($row): ?string => data_get($row, "{$path}.name"))->all())->toBe($expected);
    }
})->with([
    'raw global scope' => ['filteredTarget', ['shown', null]],
    'removed scope' => ['unscopedTarget', ['shown', 'hidden']],
]);

it('follows a custom owner key on a morph relation', function (string $model, string $path, string $accessPath): void {
    PayableTargetA::create(['name' => 'decoy', 'email' => 'decoy@example.test']);
    PayableTargetA::create(['name' => '900', 'email' => 'right@example.test']);
    $payable = RelationStatePayable::create(['amount' => 1, 'payeeable_type' => PayableTargetA::class, 'payeeable_id' => 900]);
    RelationStateContact::create(['name' => 'C', 'parent_id' => $payable->id]);

    expectSameRowsAsEloquent($model, $path, 'email', $accessPath);
})->with([
    'first' => [RelationStatePayable::class, 'payeeable@' . PayableTargetA::class, 'payeeable'],
    'later' => [RelationStateContact::class, 'payable.payeeable@' . PayableTargetA::class, 'payable.payeeable'],
]);

it('reads a custom field of a deleted record only through a relation that includes deleted records', function (string $model, string $path, ?string $expected): void {
    config()->set('data-lens.integrations.custom_fields', true);

    $section = CustomFieldSection::create(['entity_type' => RelationStatePost::class, 'code' => 'main', 'name' => 'Main', 'type' => 'section', 'active' => true]);
    $field = CustomField::create(['entity_type' => RelationStatePost::class, 'custom_field_section_id' => $section->getKey(), 'code' => 'note', 'name' => 'Note', 'type' => 'text', 'active' => true]);
    $post = RelationStatePost::create(['title' => 'P', 'content' => 'c']);
    CustomFieldValue::create(['custom_field_id' => $field->getKey(), 'entity_type' => RelationStatePost::class, 'entity_id' => $post->id, $field->getValueColumn() => 'kept']);
    $post->delete();

    RelationStateContact::create(['name' => 'C', 'parent_id' => $post->id]);
    RelationStatePayable::create(['amount' => 1, 'payeeable_type' => RelationStatePost::class, 'payeeable_id' => $post->id]);

    $compiled = FallbackExpressionCompiler::compile(
        FallbackDefinition::from(['sources' => [['relationship' => $path, 'field' => 'custom_fields::note']]]),
        new $model,
        ColumnType::TEXT,
    );

    expect($model::query()->selectRaw("{$compiled->sql} as resolved", $compiled->bindings)->value('resolved'))->toBe($expected);
})->with([
    'with deleted records' => [RelationStateContact::class, 'anyPost', 'kept'],
    'without them' => [RelationStateContact::class, 'livePost', null],
    'morph with deleted records' => [RelationStatePayable::class, 'trashedPost@' . RelationStatePost::class, 'kept'],
]);
