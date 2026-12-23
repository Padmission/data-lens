# Advanced Features

> Filtering, caching, calculated columns, morph relationships, and more

## Complex Aggregate Filtering

Build sophisticated aggregate conditions using the visual filter builder:

### Filter Groups

Create multiple filter groups with AND/OR logic:

- Group filters logically
- Nest conditions within groups
- Visual organization with operator display

### Relationship Filters in Aggregates

Filter aggregates based on related model conditions:

```sql
COUNT(orders) WHERE orders.status = 'completed'
  AND orders.customer.country = 'US'
```

## Through Relationships

Data Lens provides optimized support for HasOneThrough and HasManyThrough relationships.

### Configuration

```php
// config/data-lens.php
'through_relationships' => [
    'max_depth' => 3,          // Maximum chain depth considered when resolving through relationships
    'optimize_queries' => true, // Enable query optimizations for through relationships
    'cache_ttl' => 43200,       // 12 hours — cache duration for through-relationship metadata
],
```

## Cache Management

### Intelligent Caching

Data Lens caches expensive operations:

- Model introspection results
- Relationship metadata
- Filter type detection
- Through relationship chains

### Multi-Tenant Cache Isolation

> 📖 **For complete multi-tenant setup, see the Multi-Tenancy guide**

Automatic cache isolation per tenant prevents data leakage:

```php
// config/data-lens.php
'cache' => [
    'tenant_resolver' => [\App\Support\TenantResolver::class, 'resolve'],
],
```

Use an array callable rather than a closure — `config:cache` cannot serialise
closures. See [Multi-Tenancy](/essentials/multi-tenancy) for the resolver class.

### Cache Clearing Strategies

```bash
# Clear all cache
php artisan data-lens:clear-cache

# Clear specific type
php artisan data-lens:clear-cache --type=model_fields

# In deployment scripts
php artisan data-lens:clear-cache --force
```

## Column Type Detection

Data Lens automatically detects appropriate column types based on patterns:

### Money Fields

Automatically formatted when field names contain:

- price, cost, amount, total, subtotal
- fee, charge, payment, salary, wage
- revenue, profit, expense, balance, deposit, refund

### Boolean Fields

Automatically rendered as badges when field names:

- Start with: is_, has_, can_, should_
- Contain: active, enabled

### Custom Patterns

```php
// config/data-lens.php
'column_type_detection' => [
    'money_field_patterns' => ['custom_price_field'],
    'boolean_field_patterns' => ['custom_flag'],
],
```

## Model Labels

Data Lens reads display labels directly from your Filament resources. If a `CustomerResource` overrides `getModelLabel()` to return a translated string, that label appears in the model picker in the report builder, the "Data Model" column in the report list, and the "Data Model" entry on the report view page.

No configuration is required — this is automatic for any Filament resource registered in the active panel.

### How resolution works

1. The active Filament panel's registered resources are scanned.
2. The first resource whose `$model` matches the report's data model wins.
3. That resource's `getModelLabel()` (or `getPluralModelLabel()` for plurals) is called.
4. If no resource matches, Data Lens falls back to humanizing the class basename — `App\Models\OrderItem` becomes `Order Item`.

### Caching

Resolved labels are cached using the existing `model_fields` cache. The default TTL is six hours and is configurable:

```php
// config/data-lens.php
'cache' => [
    'ttl' => [
        'model_fields' => 21600, // 6 hours
    ],
],
```

When no panel is resolvable (e.g. inside a queued job that runs before any panel context is established), labels are **not** cached, so a later request inside a panel can still resolve a resource override.

### Example: translated singular and plural

```php
namespace App\Filament\Resources;

use Filament\Resources\Resource;

class CustomerResource extends Resource
{
    protected static ?string $model = \App\Models\Customer::class;

    public static function getModelLabel(): string
    {
        return __('models.customer.singular'); // "Cliente"
    }

    public static function getPluralModelLabel(): string
    {
        return __('models.customer.plural'); // "Clientes"
    }
}
```

The report-builder model picker will list "Cliente"; the report list and view page will mirror it.

### Verifying it works

In Tinker:

```php
\Padmission\DataLens\Support\ModelLabelResolver::singular(\App\Models\Customer::class);
// => "Cliente"
```

To clear the cache during development:

```bash
php artisan data-lens:clear-cache
```

## Polymorphic (MorphTo) Relationships

Data Lens supports polymorphic relationships (`MorphTo`) on host models, letting users pick fields from any concrete target type the relation can point to. The feature is opt-in per model.

### Declaring morph targets

Add the `HasDataLensMorphTargets` trait to your host model and declare the concrete target classes for each polymorphic relation:

```php
use Padmission\DataLens\Concerns\HasDataLensMorphTargets;

class Transaction extends Model
{
    use HasDataLensMorphTargets;

    public function payeeable(): \Illuminate\Database\Eloquent\Relations\MorphTo
    {
        return $this->morphTo('payeeable');
    }

    public static function dataLensMorphTargets(): array
    {
        return [
            'payeeable' => [
                \App\Models\Agency::class,
                \App\Models\Vendor::class,
                \App\Models\PropertyOwner::class,
            ],
        ];
    }
}
```

The trait declaration is the security boundary: a MorphTo without it stays hidden from the report builder.

### How users see it

When a model declares MorphTo targets, the relationship dropdown in the report builder shows **one entry per declared branch** — for example `payeeable → Agency`, `payeeable → Vendor`, `payeeable → PropertyOwner`. Users pick the branch they want; the field list then populates from that branch's columns.

Reports can select fields from multiple branches in the same view. Each row populates exactly one branch column (the one matching that row's stored `*_type` value); the others are NULL.

### Filtering by morph type

Data Lens auto-exposes a synthetic `{relation}_type` field per declared MorphTo (e.g. `payeeable_type` for the example above). Use it as a filter to scope a report to one or more concrete types, or as an output column to display the human label of each row's type.

### Filter semantics

When a filter targets a branch field (e.g. `payeeable → Agency → name IS NULL`), Data Lens routes the query through `whereHasMorph` so the type predicate is implicit. `IS NULL` correctly means "the payeeable is an Agency with a null name" — not "the payeeable is anything other than an Agency".

### Scope notes

- The MorphTo branch picker uses Eloquent's eager-loading + per-row traversal; no extra joins are added to the base query.
- Aggregating *over* a morph branch (e.g. "count agencies-paid") is not supported — the feature is for column selection and filtering only.
- Deeper traversal beyond a morph branch (e.g. `payeeable → Agency → users → country`) is supported by the path walker but not yet surfaced in the deep-relationship configuration modal.

## Calculated Columns

Calculated columns are user-definable through the report builder UI — no code changes required. The form has three kinds:

- **Simple math** between two operands (column or constant): `+`, `-`, `*`, `/`, `%`
- **Aggregate functions** over a relationship: `COUNT`, `SUM`, `AVG`, `MIN`, `MAX`, `COUNT DISTINCT`
- **Date arithmetic** on date or datetime columns: add a duration, subtract a duration, or compute the difference between two dates

Operands can mix database columns, constants, and other calculated columns; expressions are evaluated by the database during the report query.

### Date arithmetic operations

<table>
<thead>
  <tr>
    <th>
      Operation
    </th>
    
    <th>
      Operands
    </th>
    
    <th>
      Result
    </th>
  </tr>
</thead>

<tbody>
  <tr>
    <td>
      <code>
        DATE_ADD
      </code>
    </td>
    
    <td>
      <code>
        date_column + N unit
      </code>
    </td>
    
    <td>
      New date shifted forward
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        DATE_SUBTRACT
      </code>
    </td>
    
    <td>
      <code>
        date_column − N unit
      </code>
    </td>
    
    <td>
      New date shifted backward
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        DATE_DIFF
      </code>
    </td>
    
    <td>
      <code>
        date_column ↔ date_column (unit)
      </code>
    </td>
    
    <td>
      Integer count of <code>
        unit
      </code>
      
       between the two dates
    </td>
  </tr>
</tbody>
</table>

Supported units: `days`, `weeks`, `months`, `quarters`, `years`.

**Example:** an order's expected delivery date is seven days after it shipped. Add a calculated column with:

- Left operand: `shipped_at` (column)
- Operation: `DATE_ADD`
- Right operand: `7` (constant)
- Unit: `days`

The report query selects the computed timestamp alongside your other columns.

### Database support

Date arithmetic is compiled per connection at query time:

- **MySQL / MariaDB** — native `DATE_ADD` / `DATE_SUB` / `TIMESTAMPDIFF`
- **PostgreSQL** — interval arithmetic (`col + (N || ' unit')::interval`) plus `AGE()` / `EXTRACT()` for differences
- **SQLite** — `datetime(col, '+N units')` plus `julianday()` and `strftime()` for differences

The dialect is detected from the active database connection — no configuration is required, and reports created against one engine work unchanged when the connection is switched. Postgres has no `QUARTER` interval, so quarter arithmetic is internally rewritten to `3 months`.

### NULL handling

When any operand is `NULL` (for example, an order without a `shipped_at`), the calculated value is also `NULL` and the column renders empty. This holds across all three database engines.

### Limitations

- **Filtering and sorting** on a calculated date column use the column alias; indexes on the source date columns won't be used for that filter. For large datasets, prefer pre-filtering with a regular date filter on the source column.
- **Quarters on Postgres** behave as `3 months`. For workloads where calendar-quarter semantics matter (e.g. fiscal-year boundaries), prefer expressing the report in months.

## Advanced Formatting

### Badge Columns

Use the visual formatting interface to create badge columns:

- Select badge style in the format configuration modal
- Choose colors based on field values (success, warning, danger, etc.)
- Configure color mappings for different states

### Custom Icons

Add Heroicons to enhance visual communication:

- Position before or after text
- Independent color configuration
- Full Heroicon library support

### HTML Content

Safely render HTML content:

- Automatic sanitization
- Preserves safe formatting
- Prevents XSS attacks

## API Advanced Usage

### IP Whitelisting

Restrict API access to specific IPs (global configuration):

```php
// Enable API per panel
DataLensPlugin::make()
    ->apiEnabled()

// Configure IP whitelist globally in config/data-lens.php
'api' => [
    'ip_whitelist' => [
        '192.168.1.0/24',  // Subnet
        '10.0.0.50',       // Single IP
    ],
],
```

## Scheduling Advanced Features

### Complex Recurrence Rules

Data Lens uses RFC 5545 compliant RRULE for complex schedules:

- Every weekday at 9 AM
- First and third Monday of each month
- Last Friday of each quarter
- Custom RRULE strings

### Timezone Handling

Configure timezone resolution for your application:

```php
// In AppServiceProvider boot method
use Padmission\DataLens\DataLens;

DataLens::setTimezoneResolver(function () {
    return auth()->user()?->timezone ?? config('app.timezone');
});
```

### Email Customization

Create custom mail classes for advanced features:

```php
class TenantAwareReportEmail extends ReportEmail
{
    public function build()
    {
        // Add tenant-specific headers
        $this->withSymfonyMessage(function ($message) {
            $message->getHeaders()->addTextHeader(
                'X-Tenant-ID', 
                $this->schedule->customReport->tenant_id
            );
        });
        
        return parent::build();
    }
}
```

## Export Optimizations

### Streaming Writer

All exports (CSV and XLSX) are written row by row with `Spatie\SimpleExcel\SimpleExcelWriter`. Rows are read in primary key pages with `lazyById()`, which keeps eager loading, rather than loading the full result set into memory. A table without a usable primary key is read in offset pages sorted on every column:

- Minimal memory footprint regardless of export size
- Memory-efficient storage: uses `rename()` for local disks (zero memory copy), streams for S3/remote disks
- Automatic cleanup of temporary files

### Parallel Exports

Every export of a table with a usable primary key is split into id ranges of `chunk_rows` (default 25000), written by parallel queue jobs in primary key order, and merged afterward. A report's own sort does not apply to the exported file. Only a table without a usable key is written by one streaming job. A key is usable when the model's key column exists and a primary or unique index covers that column alone, so a database view or a table whose key column repeats is written by the streaming job. Workers must share the export disk (S3 or a shared filesystem); a node-local disk fails at merge with a missing part.

Set the queue's visibility timeout (SQS) or `retry_after` above the longest export job timeout (3600 seconds), or a second worker starts a job that is still running.

```php
// In config/data-lens.php
'exports' => [
    'chunk_rows' => 25000, // Rows per id-range part
    'queue' => env('DATA_LENS_QUEUE'),
    'queue_connection' => env('DATA_LENS_QUEUE_CONNECTION'),
],
```

`parallel_enabled` / `parallel_threshold` are not read. Hosts that published those keys can delete them.

## Security Features

### Column Security

Automatically exclude sensitive columns:

```bash
php artisan data-lens:suggest-excluded-columns --format=config
```

Output categorized by risk level:

- **HIGH**: Passwords, tokens, keys
- **MEDIUM**: Personal info, financial data
- **LOW**: Tracking, configuration

### Model Exclusions

Prevent entire models from appearing in reports:

```php
'excluded_models' => [
    \App\Models\AdminUser::class,
    \App\Models\SystemConfig::class,
],
```

Data Lens's own models (reports, schedules, summaries and the like, including your subclasses of them) are always excluded.

## Performance Monitoring

### Export Performance

Scheduled export processing time is tracked on the schedule history record (`processing_time`), visible in the Schedules tab of a report.

## Integration Features

Data Lens integrates with popular Filament packages:

```php
'integrations' => [
    'custom_fields' => true,    // Relaticle Custom Fields
    'advanced_tables' => true,  // Advanced Tables
],
```

### [Custom Fields](https://filamentphp.com/plugins/relaticle-custom-fields)

- Rich field types (text, select, date, file upload, etc.)
- Multi-tenancy field configuration
- Built-in validation framework

### [Advanced Tables](https://filamentphp.com/plugins/kenneth-sese-advanced-tables)

- User-customizable saved views
- Advanced filter builder
- Column reordering and persistence

## Debugging Tools

### Debug Mode

Enable detailed logging:

```bash
php artisan data-lens:check-scheduled-reports --debug
```

### Cache Inspection

Check whether caching is active, and clear a specific type, from tinker or debug code (`CacheManager`'s methods are static):

```php
use Padmission\DataLens\Services\CacheManager;

CacheManager::isEnabled(); // false in the `local` environment unless cache.force_in_local is true
CacheManager::clear(CacheManager::TYPE_MODEL_FIELDS);
```

## Filter Builder in Your Own Forms

You can put the report filter builder in any Filament form, for example to let users define rules that pick out records of one model.

```php
use App\Models\Household;
use Padmission\DataLens\Filters\Builder\FilterBuilder;

public static function configure(Schema $schema): Schema
{
    return $schema->components([
        TextInput::make('name')->required(),
        FilterBuilder::make(Household::class),
    ]);
}
```

The builder saves two attributes on the form's record. Store both as JSON columns and cast them:

```php
use Padmission\DataLens\Casts\FilterDataCast;
use Padmission\DataLens\Data\SettingsData;

protected function casts(): array
{
    return [
        'filters' => FilterDataCast::class,  // the conditions
        'settings' => SettingsData::class,   // settings.filters.global_logic_operator: "and" or "or" between top-level conditions
    ];
}
```

Apply the saved filters to a query with the same engine reports use:

```php
use Padmission\DataLens\Filters\Table\TableFilterBuilder;

TableFilterBuilder::apply(
    Household::query(),
    $rule->filters,
    Household::class,
    $rule->settings->filters->globalLogicOperator,
);
```

- **Pass the model.** `FilterBuilder::make()` without a model reads `data_model` from the form, as the report form does. A model passed in code is trusted. A model read from the form is not, because the browser can change form state, so **Count matches** only counts it if Data Lens offers it for reports or it's the model saved on the record.
- **Same fields as reports.** The picker offers the fields and relationships your `included_columns`, `excluded_columns` and relationship settings allow, and **Count matches** refuses conditions on anything else.
- **Replacing the classic builder.** `FilterBuilder::make(...)` is a drop-in replacement for `(new TableRepeaterFilterBuilder)->build()`. Both read and write the same `filters` and `settings`, so existing records keep working without migration.

### Limiting What People Can Filter On

When the builder is exposed to people outside the report designer, for example as an advanced filter on a resource table, list exactly what they may filter on. The query engine applies whatever conditions it's given, so anything not listed must be refused before it's queried.

Extend `ModelFilterAllowlist` and name the fields per model and the relationships by their dot path from the root model:

```php
use App\Models\Property;
use App\Models\Unit;
use Padmission\DataLens\Filters\Allowlist\ModelFilterAllowlist;

class PropertyFilters extends ModelFilterAllowlist
{
    public function model(): string
    {
        return Property::class;
    }

    protected function fieldNames(string $model): array
    {
        return match ($model) {
            Property::class => ['name', 'city', 'created_at'],
            Unit::class => ['bedrooms'],
            default => [],
        };
    }

    public function relationships(): array
    {
        return ['units' => ['model' => Unit::class, 'label' => 'Units']];
    }

    protected function includesCustomFields(string $model): bool
    {
        return $model === Property::class;
    }
}
```

Operators, value sources, comparison fields, dynamic values and select options are derived from the listed fields. Override any of them (`operators()`, `sources()`, `choices()`, ...) to narrow them further, or `limits()` to change the size caps (10 groups, 30 conditions, 2,000 characters per value and 100 selected options by default). Relationships can depend on the current user: `relationships()` is called whenever it's needed. Lookup, encrypted and multi-choice custom fields are never offered.

Give the allowlist to the builder, and validate what's submitted before you query or store it:

```php
use Padmission\DataLens\Data\Filters\FilterGroupData;
use Padmission\DataLens\Enums\LogicOperator;
use Padmission\DataLens\Filters\Allowlist\FilterConditionValidator;
use Padmission\DataLens\Filters\Builder\FilterBuilder;
use Padmission\DataLens\Filters\Table\TableFilterBuilder;
use Spatie\LaravelData\DataCollection;

FilterBuilder::make(allowlist: new PropertyFilters);

$state = (new FilterConditionValidator(new PropertyFilters))->validate([
    'filters' => $data['filters'],
    'global_logic_operator' => $data['settings']['filters']['global_logic_operator'] ?? 'or',
]);

TableFilterBuilder::apply(
    $query,
    new DataCollection(FilterGroupData::class, $state['filters']),
    Property::class,
    LogicOperator::from($state['global_logic_operator']),
);
```

- **Fails closed.** `validate()` throws a `ValidationException` on anything incomplete, unlisted, over a limit or malformed, and returns the conditions rebuilt from only the keys the query engine reads. Use `passes()` for a yes or no. Conditions saved earlier (in a session or a URL) should go through it too: catch the exception and match no records. A missing `global_logic_operator` means "or", as it does in the builder; pass `defaultLogic: 'and'` to the constructor if your form defaults to "and". A `filters` or `global_logic_operator` key that is present but `null` is refused.
- **The builder follows the allowlist.** The picker, search, editor options and **Count matches** offer only what it lists, aggregate conditions are off, and every builder action refuses anything else. An action that would take the conditions past a limit is refused with a notification. A condition that breaks the allowlist (for example one loaded from an older saved filter) stays on the outline with its problem shown, blocks saving, and can be fixed or removed.
- **Use FilterOutlineField::allowlist()** when you build the field yourself instead of using `FilterBuilder::make()`.
