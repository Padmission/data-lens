# Configuration

> Per-panel plugin settings and the global config file

## Overview

Data Lens uses a two-tier configuration system:

### 1. Per-Panel Settings (Plugin Methods)

Configure these independently for each Filament panel:

```php
DataLensPlugin::make()
    ->slug('reports')                    // Navigation
    ->navigationLabel('Reports')
    ->apiEnabled()                        // Features
    ->exportFormats(['csv', 'xlsx'])
    ->schedulingEnabled()
    ->modelDirectories(['app/Models'])   // Model discovery
```

### 2. Global Settings (Config File)

Publish and configure system-wide settings:

```bash
php artisan vendor:publish --tag="data-lens-config"
```

This creates `config/data-lens.php` for:

- Security (model/relationship/column access control, IP whitelisting)
- Performance (cache, queue settings)
- Infrastructure (email, storage)
- Multi-tenancy
- The reporting database connection (`db_connection`)

Report queries can be sent to a read replica. See [Database connections](/essentials/database-connections).

## Multi-Tenancy Configuration

> **For comprehensive multi-tenant setup guidance, see the Multi-Tenancy guide**

### Basic Tenant Settings

```php
'tenant_aware' => false, // Enable for multi-tenant applications
'tenant_context' => [
    'key' => 'tenant_id', // Key used in execution context
    'allow_without_tenant' => null, // Callable returning true where reporting across tenants is allowed
],
```

With `tenant_aware` on, a report on a tenant-owned table throws when no tenant resolves. See [When No Tenant Resolves](/essentials/multi-tenancy#when-no-tenant-resolves).

**Important**: Enable `tenant_aware` **before** running migrations to ensure proper foreign key setup.

### Tenant Foreign Key

```php
'column_names' => [
    'tenant_foreign_key' => 'tenant_id', // Customize if needed
],
```

See the [Multi-Tenancy](/essentials/multi-tenancy) guide for step-by-step configuration, tenant resolution strategies, and troubleshooting.

## Data Access Control

Control which models, relationships, and columns are accessible in reports — both globally (config file) and per panel (plugin methods).

### Global (Config File)

```php
// In config/data-lens.php

// If 'included_*' is non-empty, ONLY those items are available.
// 'excluded_*' is then applied on top to remove items.
// Empty 'included_*' arrays mean all items are available (default).
'included_models' => [
    // App\Models\User::class,
],

'excluded_models' => [
    // App\Models\AdminUser::class,
],

// Data Lens's own models (reports, schedules, summaries and the like, and your
// subclasses of them) are always excluded, whatever these lists say.

'included_relationships' => [
    // 'user',
],

'excluded_relationships' => [
    // 'adminNotes',
],

'included_columns' => [
    'global' => [
        // 'id',
        // 'name',
    ],
    'models' => [
        // App\Models\User::class => ['id', 'name', 'email'],
    ],
],

'excluded_columns' => [
    'global' => [
        'password',
        'remember_token',
        'two_factor_secret',
        'api_token',
    ],
    'models' => [
        // App\Models\User::class => ['social_security_number'],
    ],
],
```

### Per-Panel

The same controls are available as fluent plugin methods, scoped to a single panel:

```php
DataLensPlugin::make()
    ->includeModel(\App\Models\Customer::class)
    ->includeModels([\App\Models\Order::class, \App\Models\Product::class])
    ->excludeModel(\App\Models\AdminUser::class)
    ->excludeModels([\App\Models\SystemConfig::class])
    ->includeRelationship('orders')
    ->excludeRelationship('adminNotes')
    ->includeColumn('email', \App\Models\User::class)
    ->excludeColumn('social_security_number', \App\Models\User::class)
```

## Report Abilities

Data Lens checks `manageSchedules`, `manageApi`, `createSummary`, `share` and `export` on a report the same way. The first answer decides, whether it allows or denies:

1. The ability itself, asked in Laravel's order: a `Gate::before()` hook, then a method with that name on your report policy or a `Gate::define()` ability, then a plugin callback (`DataLensPlugin::make()->authorizeUsing('manageApi', fn ($user, $report): bool => ...)`). A callback that returns `null` does not answer.
2. The broader abilities in the table below, each asked the same way, in order, except that a `Gate::define()` ability is skipped: a global `update` or `view` gate is usually about your own models. To grant one of these abilities with a gate, define it by its own name, such as `manageSchedules`. With the default policy these are its own `schedule`, `update` and `view` methods.
3. Your `Gate::after()` hooks, for the ability itself. As in Laravel, they only answer what nothing else did. With the default policy, which defines `schedule`, `update` and `view`, a hook such as `fn ($user) => $user->isSuperAdmin()` therefore can't take these abilities away from a report's creator. Under a policy that defines none of the fallbacks, a hook that returns `false` still answers before step 4, so return `null` from it for users it doesn't decide.
4. When nothing answers, only the report's creator may manage it. `export` is allowed, since the user has already passed `view`.

Every other report ability (`view`, `replicate`, `useAggregation` and the rest), and the schedule model's own abilities, never let a `Gate::after()` hook deny them: a `Gate::before()` hook, a policy method, a gate or a plugin callback decides, and when none answers they behave as in 3.x (`view` falls back to the report's own access check, the rest are allowed). An after hook that returns `true` can still grant `view`. A boolean after hook such as `fn ($user) => $user->isSuperAdmin()` therefore never locks a non-admin out of their own reports.

<table>
<thead>
  <tr>
    <th>
      Ability
    </th>
    
    <th>
      Then asked as
    </th>
    
    <th>
      Default answer
    </th>
  </tr>
</thead>

<tbody>
  <tr>
    <td>
      <code>
        manageSchedules
      </code>
    </td>
    
    <td>
      <code>
        schedule
      </code>
      
      , then <code>
        update
      </code>
    </td>
    
    <td>
      The report's creator
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        manageApi
      </code>
    </td>
    
    <td>
      <code>
        update
      </code>
    </td>
    
    <td>
      The report's creator
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        createSummary
      </code>
    </td>
    
    <td>
      <code>
        update
      </code>
    </td>
    
    <td>
      The report's creator
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        share
      </code>
    </td>
    
    <td>
      <code>
        update
      </code>
    </td>
    
    <td>
      The report's creator
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        export
      </code>
    </td>
    
    <td>
      <code>
        view
      </code>
    </td>
    
    <td>
      Anyone who can view the report
    </td>
  </tr>
</tbody>
</table>

None of these can be granted to a user who cannot `view` the report.

## API Configuration

### Per-Panel API Settings

```php
// Enable/disable API per panel
DataLensPlugin::make()
    ->apiEnabled()  // Enable API for this panel
```

### Global API Settings

```php
// In config/data-lens.php
'api' => [
    'enabled' => env('DATA_LENS_API_ENABLED', true),
    'path' => env('DATA_LENS_API_PATH', 'api/data-lens/reports'),
    'middleware' => [DataLensApiAuth::class],  // Default middleware
    'hide_auth_ui' => env('DATA_LENS_HIDE_AUTH_UI', false),  // Hide auth UI in admin panel
    'allow_query_string_api_key' => env('DATA_LENS_API_ALLOW_QUERY_STRING_KEY', true),  // Accept deprecated ?api_key=
    'ip_whitelist' => [],  // Array of IPs or CIDR ranges, null/[] = allow all
    'rate_limit_per_minute' => env('DATA_LENS_API_RATE_LIMIT', 120),  // 0 = no limit
],
```

**IP Whitelist Behavior:**

- `null` or `[]` - Allow all IPs (no restrictions)
- Array with IPs - Only listed IPs can access

**Rate Limit Behavior:**

- Each client IP may make `rate_limit_per_minute` requests a minute to each report. Successful and refused requests both count.
- Past the limit the API answers `429` with a `Retry-After` header.
- `DATA_LENS_API_RATE_LIMIT` only applies when the `api` block of your published `config/data-lens.php` contains `rate_limit_per_minute`. A published `api` block without that key replaces the package's whole `api` block, so the limit stays at 120 and the variable is ignored. To use the variable, add this line to the `api` block, then set it to the limit you want, or to `0` to turn the limit off:```php
'rate_limit_per_minute' => env('DATA_LENS_API_RATE_LIMIT', 120),
```
- Behind a load balancer, trust its proxy so the limit sees each client's IP rather than the balancer's.

### Authentication

Send API keys in the `X-API-Key` header:

```bash
curl -H "X-API-Key: YOUR_KEY" "https://example.com/api/data-lens/reports/{uuid}/data"
```

The `?api_key=` query parameter is still accepted for backward compatibility but is deprecated. URLs are routinely written to web server, proxy, and log-aggregation logs, so a key in the query string can be read by anyone with access to those logs. Move existing integrations to the header.

Once your integrations send the header, stop accepting query-string keys:

```bash
DATA_LENS_API_ALLOW_QUERY_STRING_KEY=false
```

With this set, a request that sends its key only as `?api_key=` is treated as having no key and returns 401.

### Per-Panel API Routing

Customize API paths and authentication per panel for enterprise deployments:

```php
// Custom API path
DataLensPlugin::make()
    ->apiPath('system/api/reports')

// Custom middleware stack
DataLensPlugin::make()
    ->apiMiddleware([
        'enterprise.auth',
        'throttle:api',
    ])

// Hide authentication UI (when managed externally)
DataLensPlugin::make()
    ->hideAuthenticationUI()

// Disable API routes entirely
DataLensPlugin::make()
    ->disableApiRoutes()
```

**Enterprise Example:**

```php
// Admin panel with custom enterprise auth
Panel::make()
    ->id('admin')
    ->plugin(
        DataLensPlugin::make()
            ->apiPath('api/internal/reports')
            ->apiMiddleware(['enterprise.oauth', 'enterprise.audit'])
            ->hideAuthenticationUI()
    );

// Public panel with standard auth
Panel::make()
    ->id('public')
    ->plugin(
        DataLensPlugin::make()
            ->apiPath('api/public/reports')
            ->apiMiddleware(['throttle:10,1'])
    );
```

## Resource Slug Configuration

Each panel can have its own slug:

```php
DataLensPlugin::make()
    ->slug('admin-reports')  // Admin panel uses /admin-reports

// Another panel
DataLensPlugin::make()
    ->slug('my-reports')     // User panel uses /my-reports
```

## User Model Configuration

```php
'user_model' => App\Models\User::class,
```

## Feature Toggles

```php
// In config/data-lens.php
'features' => [
    'aggregation' => [
        'columns_enabled' => true,  // Enable/disable aggregate columns
        'filters_enabled' => true,  // Enable/disable aggregate filters
    ],

    'report_info_section_visible' => false, // Show the report info section on view pages

    'filter_builder' => [
        'style' => 'outline',     // 'outline' (sentences + editor) or 'classic' (filter-group repeater)
        'count_matches' => true,  // Show the "Count matches" button in the outline builder
    ],
],
```

Both filter builders edit the same stored filters, so you can switch between them at any time. "Count matches" runs a `COUNT` query with the unsaved filters only when the button is clicked.

The aggregation toggles are also available per panel:

```php
DataLensPlugin::make()
    ->aggregateColumnsEnabled(true)
    ->aggregateFiltersEnabled(true)
```

## Report Sharing Configuration

Share reports with other users in your application. When a report is shared, users receive both in-app and email notifications.

### Basic Sharing

```php
// In config/data-lens.php
'features' => [
    'sharing' => [
        'user_sharing_enabled' => true,

        'user_selection' => [
            'filter_query' => null,
            'display_formatter' => null,
            'searchable_columns' => ['name', 'email'],
            'skip_auto_tenant_scope' => false,
        ],

        'notifications' => [
            'database' => true,
            'email' => true,
        ],
    ],
],
```

### Custom User Filtering

Filter which users appear in the sharing dropdown. Use a class for `config:cache` compatibility:

```php
// app/DataLens/ActiveUserFilter.php
namespace App\DataLens;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Contracts\UserFilterContract;
use Padmission\DataLens\Models\CustomReport;

class ActiveUserFilter implements UserFilterContract
{
    public function __invoke(Builder $query, ?CustomReport $report): Builder
    {
        return $query->where('is_active', true);
    }
}

// In config/data-lens.php
'filter_query' => \App\DataLens\ActiveUserFilter::class,
```

The same filter also narrows who is notified when a report is shared with the whole tenant. Notifications still go only to users whose own tenant column (`column_names.tenant_foreign_key`) matches the report's tenant, so this applies when the user table has that column; the pivot-table recipe below scopes the picker only.

### Custom User Display

Customize how users appear in the dropdown:

```php
// app/DataLens/UserDisplayFormatter.php
namespace App\DataLens;

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Contracts\UserDisplayFormatterContract;

class UserDisplayFormatter implements UserDisplayFormatterContract
{
    public function __invoke(Model $user): string
    {
        return "{$user->name} ({$user->department}) - {$user->email}";
    }
}

// In config/data-lens.php
'display_formatter' => \App\DataLens\UserDisplayFormatter::class,
```

### Pivot Table Tenant Relationships

When users relate to tenants via a pivot table (not a direct foreign key), set `skip_auto_tenant_scope` to `true` and handle tenant filtering in your `filter_query`:

```php
// app/DataLens/TeamUserFilter.php
namespace App\DataLens;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Contracts\UserFilterContract;
use Padmission\DataLens\Models\CustomReport;

class TeamUserFilter implements UserFilterContract
{
    public function __invoke(Builder $query, ?CustomReport $report): Builder
    {
        $tenantId = Filament::getTenant()?->id;

        if ($tenantId) {
            $query->whereHas('teams', fn ($q) => $q->where('teams.id', $tenantId));
        }

        return $query;
    }
}

// In config/data-lens.php
'user_selection' => [
    'filter_query' => \App\DataLens\TeamUserFilter::class,
    'skip_auto_tenant_scope' => true,
],
```

### Notification Channels

Control how users are notified when reports are shared:

```php
'notifications' => [
    'database' => true,  // In-app notifications
    'email' => true,     // Email notifications
],
```

## Model Directories Configuration

**Type: Per-Panel Setting**

Configure multiple model directories independently for each panel:

```php
// AdminPanelProvider.php
public function panel(Panel $panel): Panel
{
    return $panel
        ->plugins([
            DataLensPlugin::make()
                ->modelDirectories([
                    'app/Models',
                    'app/Admin/Models',
                ]),
        ]);
}

// UserPanelProvider.php
public function panel(Panel $panel): Panel
{
    return $panel
        ->plugins([
            DataLensPlugin::make()
                ->modelDirectories([
                    'app/Models',
                    'app/User/Models',
                ]),
        ]);
}
```

## Third-Party Integrations

```php
'integrations' => [
    'custom_fields' => false,    // Relaticle Custom Fields package
    'advanced_tables' => false,  // Advanced Tables package
],
```

## Relationship Configuration

### Eligible Relationships

```php
'eligible_relationships' => [
    BelongsTo::class,
    HasOne::class,
    HasOneThrough::class,
    MorphOne::class,
    MorphTo::class,
    HasMany::class,
    HasManyThrough::class,
    BelongsToMany::class,
],
```

### Custom Relation Classes

Data Lens matches a relationship by its exact class, so a relation that extends one of the Eloquent types (for example a custom `HasMany` subclass) is hidden from the column and filter pickers. Map it to the type it behaves as:

```php
'relationship_type_aliases' => [
    App\Models\Relations\ActiveUsers::class => HasMany::class,
],
```

The relation must extend the type it is mapped to; an alias to any other type is ignored and the relation stays hidden. Without an alias, saved columns that already use the relation still display and still open for editing; only the pickers hide it. It must also eager load, lazy load and run in `whereHas`/`withCount` subqueries like that type. Relationship types and relationship lists are cached (`cache.ttl.relationship_type` and `cache.ttl.model_relationships`), so a new alias shows up once both expire, or right away after `php artisan data-lens:clear-cache`.

### Exclusions

```php
'excluded_relationships' => [
    // 'tenant', // Add relationship names to exclude
],

'excluded_models' => [
    // \App\Models\Tenant::class,
],
```

## Export Configuration

### Per-Panel Export Settings

```php
// Configure via plugin methods
DataLensPlugin::make()
    ->exportsEnabled()              // Enable/disable exports
    ->exportFormats(['csv', 'xlsx']) // Available formats
    ->defaultExportFormat('xlsx')    // Default format
    ->useTimestampsInFilename(false) // Timestamps in filenames
```

### Global Export Settings

```php
// In config/data-lens.php
'exports' => [
    'enabled' => true,
    'formats' => ['csv', 'xlsx'],
    'default_format' => 'csv',
    'chunk_size' => 2000,                          // Rows processed per chunk
    'should_queue' => true,                        // Queue large exports
    'queue' => env('DATA_LENS_QUEUE'),
    'chunk_rows' => 25000,                         // Rows per id-range part
    'xlsx_max_rows' => 250000,                     // Larger XLSX requests are refused
    'queue_connection' => env('DATA_LENS_QUEUE_CONNECTION'),
    'prune_after_days' => 30,                      // data-lens:prune-exports deletes older finished exports and their files
    'stale_after_minutes' => 360,                  // An active export with no progress this long is marked failed
],
```

> Exports always stream row-by-row (cursor-based, via `spatie/simple-excel`) rather than loading the full result set into memory.

### Filename Templates

```php
'filename_templates' => [
    // Manual exports: {report_name}, {report_id}, {date}, {time}
    'exports' => 'report_{report_name}_{date}',
    
    // Scheduled: {report_name}, {report_id}, {date}, {time}, {schedule_name}, {schedule_id}
    'scheduling' => 'scheduled_{report_name}_{date}',
],
```

## Scheduling Configuration

### Per-Panel Scheduling

```php
// Enable/disable scheduling per panel
DataLensPlugin::make()
    ->schedulingEnabled()  // Enable for this panel
```

### Global Scheduling Settings

```php
// In config/data-lens.php - all settings are global
'scheduling' => [
    'enabled' => false,
    'from_email' => env('MAIL_FROM_ADDRESS'),
    'from_name' => env('MAIL_FROM_NAME'),
    'queue' => env('DATA_LENS_QUEUE'),

    'max_attachment_size' => 1024, // KB — larger reports fall back to a download link
    'download_link_expiry_days' => 7,
    'max_recipients_per_schedule' => 50,
    'history_retention_days' => 30,
],
```

### Scheduled Report Job Architecture

Scheduled reports use a job chain for reliable processing:

1. **GenerateAndSendReportJob**: Entry point that validates the schedule and dispatches the chain
2. **GenerateScheduledExportJob**: Generates the export file via the streaming export writer
3. **SendScheduledReportEmailsJob**: Sends emails to all recipients (or a download link, once the file exceeds `max_attachment_size`)

Each job updates the schedule history status as it progresses:

- `pending` → `processing` → `generated` → `sending` → `success`
- On failure: status becomes `failed` with error details stored

### Custom Job Classes

Override the default job classes for custom behavior:

```php
use Padmission\DataLens\DataLens;

// In AppServiceProvider boot method
DataLens::useStreamingExportJobClass(CustomStreamingExportJob::class);
DataLens::useExportRangeJobClass(CustomExportRangeJob::class);
DataLens::useMergeExportPartsJobClass(CustomMergeExportPartsJob::class);
DataLens::useNotifyExportCompleteJobClass(CustomNotifyExportCompleteJob::class);
DataLens::useNotifyExportFailedJobClass(CustomNotifyExportFailedJob::class);
```

Extend the shipped class and keep its constructor, because Data Lens builds each job with these arguments:

- `StreamingExportJob(DataLensExport $export)`: exports a table without a usable primary key in one job.
- `ExportRangeJob(DataLensExport $export, int|string $fromId, int|string $toId, int $partIndex)`: writes one primary key range to its part file.
- `MergeExportPartsJob(DataLensExport $export, int $partsCount)`: joins the parts into the final file once every part is written.

A subclass written for an earlier version of `StreamingExportJob`, or for the removed `MergeExportChunksJob`, needs updating. See the 3.x upgrade notes in the changelog.

## Column Security

### Excluded Columns

```php
'excluded_columns' => [
    'global' => [
        'password',
        'remember_token',
        'two_factor_secret',
        'api_token',
    ],
    'models' => [
        // \App\Models\User::class => ['social_security_number'],
    ],
],
```

### Auto-Detection Command

```bash
# Scan all models for sensitive columns
php artisan data-lens:suggest-excluded-columns

# Get copy-pastable config
php artisan data-lens:suggest-excluded-columns --format=config

# Check specific model
php artisan data-lens:suggest-excluded-columns --model="App\Models\User"
```

## Column Type Detection

```php
'column_type_detection' => [
    'money_field_patterns' => [
        'price', 'cost', 'amount', 'total', 'subtotal', 'fee',
        'charge', 'payment', 'salary', 'wage', 'revenue',
        'profit', 'expense', 'balance', 'deposit', 'refund',
    ],
    'boolean_field_patterns' => [
        'is_', 'has_', 'can_', 'should_', 'active', 'enabled',
    ],
],
```

## Cache Configuration

```php
'cache' => [
    'enabled' => true,
    'force_in_local' => false,  // Cache is off in the `local` environment unless this is true
    'prefix' => 'data_lens',

    'summary_data_enabled' => true,  // Cache summary results

    // Cached summary results are keyed by the query each viewer runs, with
    // your global scopes applied (on the report's model and on related models
    // the summary loads), plus the timezone and locale. Viewers who see the
    // same rows share one result; viewers a scope narrows differently get
    // their own. Set to true only if you narrow rows per user in PHP after
    // the query runs: each viewer then gets their own result.
    'summary_per_user' => false,

    'ttl' => [
        'model_fields' => 21600,          // 6 hours
        'model_relationships' => 21600,   // 6 hours
        'relationship_type' => 21600,     // 6 hours
        'summary_data' => 7200,           // 2 hours
        'report_data' => 3600,            // 1 hour
    ],

    // Performance optimization settings
    'lazy_collection_threshold' => 10000, // Use lazy collections above this record count
    'chunk_size' => 1000,                 // Chunk size for large dataset processing

    // Optional: custom tenant resolver for cache key isolation (see Multi-Tenancy guide).
    // Must be a serializable callable — a closure breaks `php artisan config:cache`.
    // 'tenant_resolver' => [\App\Support\TenantResolver::class, 'resolve'],
],
```

### Cache Management

```bash
# Clear all Data Lens cache
php artisan data-lens:clear-cache

# Clear specific cache type
php artisan data-lens:clear-cache --type=model_fields

# Skip confirmation
php artisan data-lens:clear-cache --force
```

## Through Relationships

Tuning for `HasOneThrough` / `HasManyThrough` traversal:

```php
'through_relationships' => [
    'max_depth' => 3,          // Maximum chain depth considered when resolving through relationships
    'optimize_queries' => true, // Enable query optimizations for through relationships
    'cache_ttl' => 43200,       // 12 hours — cache duration for through-relationship metadata
],
```

## Database Tables

```php
'table_names' => [
    'custom_reports' => 'custom_reports',
    'custom_report_user' => 'custom_report_user',
    'custom_report_schedules' => 'custom_report_schedules',
    'custom_report_schedule_history' => 'custom_report_schedule_history',
    'custom_report_schedule_recipients' => 'custom_report_schedule_recipients',
    'custom_report_summaries' => 'custom_report_summaries',
    'custom_report_revisions' => 'custom_report_revisions',
],
```

## Storage Configuration

```php
'storage_disk' => env('FILAMENT_FILESYSTEM_DISK', 'local'),
```

## Timezone Configuration

```php
'timezone' => [
    'default' => env('DATA_LENS_TIMEZONE', 'UTC'),
],
```

### Custom Timezone Resolver

```php
use Padmission\DataLens\DataLens;

// In AppServiceProvider boot method
DataLens::setTimezoneResolver(function () {
    return tenant()?->timezone ?? config('app.timezone');
});
```

## Date & Time Formatting

```php
'date_formatting' => [
    'default_date_format' => 'Y-m-d',
    'default_datetime_format' => 'Y-m-d H:i:s',
    'default_time_format' => 'H:i:s',
    'use_locale_formatting' => false,
    'locale' => env('APP_LOCALE', 'en'),
],
```

## Currency Configuration

```php
'currency' => [
    'default' => env('DATA_LENS_DEFAULT_CURRENCY', 'USD'),
],
```

A custom currency resolver can be registered the same way as the timezone resolver:

```php
use Padmission\DataLens\DataLens;

DataLens::setCurrencyResolver(function () {
    return tenant()?->currency ?? config('data-lens.currency.default');
});
```

## Custom Mailable Classes

```php
'mailable_classes' => [
    'report_email' => Padmission\DataLens\Mail\ReportEmail::class,
],
```

## Programmatic Configuration

### Custom Models

```php
use App\Models\CustomReport;
use App\Models\Tenant;
use Padmission\DataLens\DataLens;

// In AppServiceProvider boot method
DataLens::useCustomReportModel(CustomReport::class);
DataLens::useTenantModel(Tenant::class);
```

### Table Configuration

```php
use Filament\Tables\Table;
use Padmission\DataLens\DataLens;

DataLens::configureTableUsing(function (Table $table) {
    return $table
        ->paginated([10, 25, 50, 100])
        ->striped();
});
```
