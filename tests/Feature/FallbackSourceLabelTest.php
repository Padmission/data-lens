<?php

declare(strict_types=1);

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Casts\AsStringable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Stringable;
use Padmission\DataLens\Contracts\HasDataLensVirtualColumns;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Data\VirtualColumnDefinition;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Support\FallbackExpressionCompiler;
use Padmission\DataLens\Support\FallbackSourceDisplay;
use Padmission\DataLens\Tests\Fixtures\Enums\Priority;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\EnumStatusOrder;
use Padmission\DataLens\Tests\Fixtures\Models\OrderItem;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\Ticket;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldOption;
use Relaticle\CustomFields\Models\CustomFieldSection;
use Relaticle\CustomFields\Models\CustomFieldValue;

class LabelOrderItem extends OrderItem
{
    protected $table = 'order_items';

    public function order(): BelongsTo
    {
        return $this->belongsTo(EnumStatusOrder::class, 'order_id');
    }
}

enum LabelCaseStatus: string implements HasLabel
{
    case Upper = 'OK';
    case Lower = 'ok';
    case Accent = 'ók';

    public function getLabel(): string
    {
        return "{$this->name} label";
    }
}

/**
 * Stores digits and shows them unchanged, as a phone number cast that keeps one stored form does.
 */
class LabelDigitsCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Stringable
    {
        return $value === null ? null : str($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        return $digits === '' ? throw new InvalidArgumentException('Not a number.') : $digits;
    }
}

class LabelUpperCast implements CastsAttributes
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

class LabelCentsCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): float
    {
        return $value / 100;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): int
    {
        return (int) ((float) $value * 100);
    }
}

class LabelClassCastContact extends Contact
{
    protected $table = 'contacts';

    protected function casts(): array
    {
        return [
            'name' => LabelUpperCast::class,
            'phone' => LabelDigitsCast::class,
            'email' => AsEncryptedCollection::class,
            'tenant_id' => LabelCentsCast::class,
        ];
    }
}

class LabelCaseContact extends Contact
{
    protected $table = 'contacts';

    protected function casts(): array
    {
        return ['phone' => LabelCaseStatus::class];
    }
}

class LabelCastContact extends Contact implements HasDataLensVirtualColumns
{
    protected function casts(): array
    {
        return ['phone' => 'encrypted', 'email' => 'array', 'tenant_id' => 'integer', 'created_at' => 'datetime'];
    }

    protected function name(): Attribute
    {
        return Attribute::get(fn (?string $value): string => strtoupper((string) $value));
    }

    public static function dataLensVirtualColumns(): array
    {
        return [
            'initial' => VirtualColumnDefinition::make('initial')->expression(fn (string $table): string => "SUBSTR({$table}.name, 1, 1)"),
            'empty' => VirtualColumnDefinition::make('empty'),
        ];
    }
}

/**
 * Encrypts a column the way spatie/laravel-ciphersweet does, which declares no cast.
 */
class LabelCipherSweetContact extends Contact
{
    protected $table = 'contacts';

    public static function getCipherSweetEncryptedRow(): object
    {
        return new class
        {
            public function listEncryptedFields(): array
            {
                return ['phone'];
            }
        };
    }
}

class LabelCipherSweetCastContact extends LabelCipherSweetContact
{
    protected function casts(): array
    {
        return ['phone' => AsStringable::class, 'email' => AsStringable::class];
    }
}

function labelReport(string $model, array $sources, ColumnType $type = ColumnType::TEXT): CustomReport
{
    return CustomReport::factory()->create([
        'data_model' => $model,
        'columns' => [[
            'field' => 'fb_label',
            'label' => 'Best',
            'type' => $type->value,
            'classification' => ColumnClassification::FALLBACK->value,
            'fallback' => ['sources' => $sources, 'treat_blank_as_missing' => true],
        ]],
    ]);
}

/**
 * @return array<int, mixed>
 */
function labelValues(CustomReport $report): array
{
    return app(ReportDataService::class)->buildQuery($report)->orderBy('id')->get()->pluck('fallback_fb_label')->all();
}

function labelCustomField(string $code, string $type, array $attributes = []): CustomField
{
    $section = CustomFieldSection::firstOrCreate(
        ['entity_type' => Contact::class, 'code' => 'main'],
        ['name' => 'Main', 'type' => 'section', 'active' => true],
    );

    return CustomField::create([
        'entity_type' => Contact::class, 'custom_field_section_id' => $section->getKey(),
        'code' => $code, 'name' => $code, 'type' => $type, 'active' => true, ...$attributes,
    ]);
}

const NOTHING = ['type' => 'literal', 'literal' => 'None'];

it('shows the label of an integer enum source, and leaves other sources alone', function (ColumnType $type): void {
    Ticket::create(['subject' => '', 'priority' => Priority::High]);
    Ticket::create(['subject' => 'high', 'priority' => Priority::Low]);

    expect(labelValues(labelReport(Ticket::class, [['field' => 'subject'], ['field' => 'priority'], NOTHING], $type)))
        ->toBe(['High', 'high']);
})->with([ColumnType::TEXT, ColumnType::BADGE]);

it('shows the label of a related string enum source, and keeps a value the enum does not know', function (): void {
    $user = User::factory()->create();

    foreach (['active', 'archived'] as $status) {
        $order = EnumStatusOrder::query()->withoutGlobalScopes()->getQuery()->insertGetId(['user_id' => $user->id, 'status' => $status, 'total' => 1]);
        LabelOrderItem::create(['order_id' => $order, 'name' => 'x']);
    }

    expect(labelValues(labelReport(LabelOrderItem::class, [['relationship' => 'order', 'field' => 'status'], NOTHING])))
        ->toBe(['Active', 'archived']);
});

it('tells enum values apart that differ only by case or accent', function (): void {
    foreach (LabelCaseStatus::cases() as $status) {
        LabelCaseContact::create(['name' => 'x', 'phone' => $status]);
    }

    expect(labelValues(labelReport(LabelCaseContact::class, [['field' => 'phone'], NOTHING])))
        ->toBe(['Upper label', 'Lower label', 'Accent label']);
});

it('shows yes and no for a custom field toggle or checkbox', function (string $type): void {
    config()->set('data-lens.integrations.custom_fields', true);
    $field = labelCustomField('agreed', $type);

    foreach ([true, false, null] as $value) {
        $contact = Contact::create(['name' => 'x']);

        if ($value !== null) {
            CustomFieldValue::create(['custom_field_id' => $field->getKey(), 'entity_type' => Contact::class, 'entity_id' => $contact->id, $field->getValueColumn() => $value]);
        }
    }

    expect(labelValues(labelReport(Contact::class, [['field' => 'custom_fields::agreed'], NOTHING])))->toBe(['Yes', 'No', 'None']);
})->with(['toggle', 'checkbox']);

it('keeps the stored value of a class cast that was saved as a source', function (): void {
    LabelClassCastContact::create(['name' => 'Mixed', 'tenant_id' => 12.5]);

    expect(labelValues(labelReport(LabelClassCastContact::class, [['field' => 'tenant_id'], NOTHING])))->toBe(['1250'])
        ->and(labelValues(labelReport(LabelClassCastContact::class, [['field' => 'name'], NOTHING])))->toBe(['Mixed']);
});

it('keeps bindings in order around a labelled source', function (): void {
    Ticket::create(['subject' => '', 'priority' => Priority::Normal]);

    $report = labelReport(Ticket::class, [['type' => 'literal', 'literal' => ''], ['field' => 'subject'], ['field' => 'priority'], NOTHING]);
    $rows = app(ReportDataService::class)->buildQuery($report)->where('tickets.priority', 2)->get();

    expect($rows->pluck('fallback_fb_label')->all())->toBe(['Normal']);
});

it('shows yes and no for a boolean source in a text column', function (): void {
    Ticket::create(['subject' => '', 'is_open' => true]);
    Ticket::create(['subject' => '', 'is_open' => false]);

    expect(labelValues(labelReport(Ticket::class, [['field' => 'subject'], ['field' => 'is_open']])))
        ->toBe([__('data-lens::data-lens.yes'), __('data-lens::data-lens.no')]);
});

it('leaves an enum source as stored in a column that is not text', function (): void {
    Ticket::create(['priority' => Priority::High]);

    expect((int) labelValues(labelReport(Ticket::class, [['field' => 'priority'], ['field' => 'id']], ColumnType::NUMBER))[0])->toBe(3);
});

it('shows the option name of a single choice custom field, whichever version of the field holds it', function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    $fields = [labelCustomField('stage', 'select')];
    $section = CustomFieldSection::create(['entity_type' => Contact::class, 'code' => 'v2', 'name' => 'V2', 'type' => 'section', 'active' => true]);
    $fields[] = labelCustomField('stage', 'select', ['custom_field_section_id' => $section->getKey()]);

    foreach ($fields as $index => $field) {
        $option = CustomFieldOption::create(['custom_field_id' => $field->getKey(), 'name' => "Option {$index}", 'sort_order' => 1]);
        $contact = Contact::create(['name' => "C{$index}"]);
        CustomFieldValue::create(['custom_field_id' => $field->getKey(), 'entity_type' => Contact::class, 'entity_id' => $contact->id, $field->getValueColumn() => $option->getKey()]);
    }

    $removed = Contact::create(['name' => 'Removed option']);
    CustomFieldValue::create(['custom_field_id' => $fields[0]->getKey(), 'entity_type' => Contact::class, 'entity_id' => $removed->id, $fields[0]->getValueColumn() => 999999]);
    Contact::create(['name' => 'No value']);

    expect(labelValues(labelReport(Contact::class, [['field' => 'custom_fields::stage'], NOTHING])))
        ->toBe(['Option 0', 'Option 1', 'None', 'None']);
});

it('shows the label in report data and groups summaries by it', function (): void {
    Ticket::create(['subject' => '', 'priority' => Priority::High]);
    Ticket::create(['subject' => '', 'priority' => Priority::High]);

    $report = labelReport(Ticket::class, [['field' => 'subject'], ['field' => 'priority']]);
    $summary = DataLens::newCustomReportSummaryModel()->forceFill([
        'name' => 'By label',
        'cache_enabled' => false,
        'configuration' => [
            'grouping' => ['columns' => [['field_name' => 'fallback_fb_label']]],
            'aggregations' => [['id' => 'total', 'source_column' => 'fallback_fb_label', 'function' => 'count', 'label' => 'Total']],
        ],
    ])->setRelation('customReport', $report);

    expect(collect(app(ReportDataService::class)->getData($report)->items())->flatMap(fn ($row): array => array_values((array) $row))->unique()->all())->toBe(['High'])
        ->and(json_encode(app(SummaryDataService::class)->getSummaryData($summary)))->toContain('High');
});

it('shows labels at the end of a nested path on SQLite', function (): void {
    config()->set('database.connections.labels_sqlite', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $connection = DB::connection('labels_sqlite');
    $connection->statement('create table order_items (id integer primary key, order_id integer)');
    $connection->statement('create table orders (id integer primary key, user_id integer, status text, deleted_at text)');
    $connection->table('orders')->insert([['id' => 1, 'status' => 'active'], ['id' => 2, 'status' => 'odd']]);
    $connection->table('order_items')->insert([['id' => 1, 'order_id' => 1], ['id' => 2, 'order_id' => 2], ['id' => 3, 'order_id' => null]]);
    DataLens::resolveConnectionUsing(fn (): string => 'labels_sqlite');

    try {
        $compiled = FallbackExpressionCompiler::compile(
            FallbackDefinition::from(['sources' => [['relationship' => 'order', 'field' => 'status'], NOTHING]]),
            new LabelOrderItem,
            ColumnType::TEXT,
            'sqlite',
        );

        expect($connection->table('order_items')->selectRaw("{$compiled->sql} as resolved", $compiled->bindings)->orderBy('id')->pluck('resolved')->all())
            ->toBe(['Active', 'odd', 'None']);
    } finally {
        DataLens::clearConnectionResolver();
    }
});

it('compares text with text on Postgres', function (): void {
    $compiled = FallbackExpressionCompiler::compile(
        FallbackDefinition::from(['sources' => [['field' => 'priority']], 'treat_blank_as_missing' => false]),
        new Ticket,
        ColumnType::TEXT,
        'pgsql',
    );

    expect($compiled->sql)->toContain('CASE (')->toContain(')::text WHEN ? THEN ?')
        ->and($compiled->bindings)->toContain('3', 'High')->not->toContain(3);
});

it('gives every source of a text column one type on Postgres', function (bool $treatBlankAsMissing): void {
    $compiled = FallbackExpressionCompiler::compile(
        FallbackDefinition::from([
            'sources' => [['field' => 'id'], ['field' => 'subject'], ['field' => 'is_open'], NOTHING],
            'treat_blank_as_missing' => $treatBlankAsMissing,
        ]),
        new Ticket,
        ColumnType::BADGE,
        'pgsql',
    );
    $number = FallbackExpressionCompiler::compile(FallbackDefinition::from(['sources' => [['field' => 'id']]]), new Ticket, ColumnType::NUMBER, 'pgsql');

    expect($compiled->sql)->toContain('.`id`)::text')->toContain('.`subject`)::text')->toContain('END)::text')
        ->and($number->sql)->not->toContain('::text');
})->with([true, false]);

it('says which fields a fallback can show as a normal column does', function (string $model, string $field, bool $expected): void {
    expect(FallbackExpressionCompiler::canDisplaySource($model, $field))->toBe($expected);
})->with([
    'text' => [Post::class, 'title', true],
    'date' => [LabelCastContact::class, 'created_at', true],
    'cast to a number' => [LabelCastContact::class, 'tenant_id', true],
    'enum' => [Ticket::class, 'priority', true],
    'boolean' => [Ticket::class, 'is_open', true],
    'virtual column' => [LabelCastContact::class, 'virtual::initial', true],
    'virtual column with no expression' => [LabelCastContact::class, 'virtual::empty', false],
    'unknown virtual column' => [LabelCastContact::class, 'virtual::nope', false],
    'encrypted cast' => [LabelCastContact::class, 'phone', false],
    'array cast' => [LabelCastContact::class, 'email', false],
    'class cast that shows the stored text' => [LabelClassCastContact::class, 'phone', true],
    'class cast that shows other text' => [LabelClassCastContact::class, 'name', false],
    'class cast over a number' => [LabelClassCastContact::class, 'tenant_id', false],
    'encrypted class cast' => [LabelClassCastContact::class, 'email', false],
    'column encrypted by CipherSweet' => [LabelCipherSweetContact::class, 'phone', false],
    'plain column beside one encrypted by CipherSweet' => [LabelCipherSweetContact::class, 'name', true],
    'accessor over the stored value' => [LabelCastContact::class, 'name', false],
    'not a column' => [Post::class, 'nope', false],
    'related path' => [Post::class, 'user.name', false],
    'excluded column' => [User::class, 'password', false],
    'not a model' => [stdClass::class, 'name', false],
]);

it('offers a field with a class cast unless CipherSweet encrypts it', function (): void {
    expect(FallbackSourceDisplay::offeredFields(LabelCipherSweetCastContact::class, ['name', 'email', 'phone']))->toContain('name', 'email')
        ->not->toContain('phone');
});

it('says which custom fields a fallback can show', function (string $type, array $attributes, bool $expected): void {
    config()->set('data-lens.integrations.custom_fields', true);
    $field = labelCustomField('probe', $type, array_diff_key($attributes, ['settings' => true]));

    if (isset($attributes['settings'])) {
        DB::table($field->getTable())->where('id', $field->getKey())->update(['settings' => $attributes['settings']]);
    }

    expect(FallbackExpressionCompiler::canDisplaySource(Contact::class, 'custom_fields::probe'))->toBe($expected);
})->with([
    'text' => ['text', [], true],
    'single choice' => ['select', [], true],
    'single choice from other records' => ['select', ['lookup_type' => User::class], false],
    'multiple choice' => ['multi-select', [], false],
    'encrypted' => ['text', ['settings' => '{"encrypted":true}'], false],
]);

it('says an unknown custom field cannot be shown', function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    expect(FallbackExpressionCompiler::canDisplaySource(Contact::class, 'custom_fields::nope'))->toBeFalse()
        ->and(FallbackExpressionCompiler::canDisplaySource(Post::class, 'custom_fields::nope'))->toBeFalse();
});
