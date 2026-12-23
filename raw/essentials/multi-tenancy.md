# Multi-Tenancy

> Set up tenant-isolated reporting from scratch

## Overview

Data Lens provides comprehensive multi-tenant support with automatic data isolation, cache management, and tenant-aware scheduling. This guide walks you through setting up multi-tenancy from scratch with proper configuration order and best practices.

### What Multi-Tenancy Provides

- **Data Isolation**: Automatic query scoping to current tenant
- **Cache Isolation**: Separate cache namespaces per tenant
- **Job Context**: Tenant awareness in queued operations
- **Export Security**: Reports only contain tenant-specific data
- **Email Scheduling**: Tenant context preserved in scheduled reports

## Prerequisites Checklist

Before beginning multi-tenant setup:

- [ ] **Plan your tenant model** - Decide what represents a "tenant" (Team, Organization, Company)
- [ ] **Choose tenant key name** - Default is `tenant_id`, but you can customize (e.g., `team_id`, `company_id`)
- [ ] **Database not migrated yet** - Multi-tenant config must be enabled BEFORE running migrations
- [ ] **Understand resolution strategy** - How will Data Lens identify the current tenant?

## Step-by-Step Setup

### Step 1: Configure Tenant Awareness (BEFORE Migrations)

**⚠️ CRITICAL:** This must be done before running `php artisan migrate`

Publish and edit the Data Lens configuration:

```bash
php artisan vendor:publish --tag="data-lens-config"
```

Edit `config/data-lens.php`:

```php
'tenant_aware' => true, // Enable multi-tenant mode

'tenant_context' => [
    'key' => 'team_id', // Context key for queued jobs
],

'column_names' => [
    'tenant_foreign_key' => 'team_id', // Database column name
],
```

**Why this order matters:** When `tenant_aware = true`, migrations automatically add the tenant foreign key to all Data Lens tables.

### Step 2: Set Up Your Tenant Model

Your tenant model should implement the `HasCurrentTenantLabel` interface if using Filament's tenancy:

```php
<?php

namespace App\Models;

use Filament\Models\Contracts\HasCurrentTenantLabel;
use Illuminate\Database\Eloquent\Model;

class Team extends Model implements HasCurrentTenantLabel
{
    public function getCurrentTenantLabel(): string
    {
        return $this->name;
    }
    
    // Add any tenant-specific methods
    public function timezone(): string
    {
        return $this->attributes['timezone'] ?? config('app.timezone');
    }
}
```

### Step 3: Configure Tenant Model in Data Lens

Register your tenant model in `AppServiceProvider`:

```php
<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Padmission\DataLens\DataLens;
use App\Models\Team;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Register tenant model with Data Lens
        DataLens::useTenantModel(Team::class);
        
        // Optional: Custom timezone resolver
        DataLens::setTimezoneResolver(function () {
            $tenant = filament()->getTenant(); // or tenant() helper
            return $tenant?->timezone() ?? config('app.timezone');
        });
    }
}
```

### Step 4: Run Migrations

Now it's safe to run migrations with tenant support:

```bash
# Publish migrations first if not using installer
php artisan vendor:publish --tag="data-lens-migrations"

# Run migrations - will include tenant foreign keys
php artisan migrate
```

**Database tables created:**

- `custom_reports` (with `team_id` foreign key)
- `custom_report_schedules` (with `team_id` foreign key)
- `custom_report_schedule_history` (with `team_id` foreign key)
- `custom_report_schedule_recipients` (with `team_id` foreign key)
- `custom_report_user` (with `team_id` foreign key)

### Step 5: Configure Your Application Models for Tenancy

Ensure your application models are tenant-aware. If using the demo pattern:

```php
<?php

namespace App\Models\Shop;

use App\Models\Concerns\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use BelongsToTeam; // Applies global scope for automatic tenant filtering
    
    // Your model implementation
}
```

The `BelongsToTeam` trait typically adds:

```php
trait BelongsToTeam
{
    protected static function bootBelongsToTeam(): void
    {
        static::addGlobalScope(new TeamScope);
    }
    
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
```

## Tenant Resolution Strategies

Data Lens resolves the current tenant using multiple strategies in priority order:

### 1. Custom Resolver (Highest Priority)

For complex tenant resolution logic:

Put the logic in a class with a static method, then reference it as an array
callable. Do not use a closure here: `php artisan config:cache` serialises the
config to a PHP file, closures cannot be exported, and the cached config then
fails to load.

```php
// app/Support/TenantResolver.php
namespace App\Support;

use App\Models\Team;

class TenantResolver
{
    public static function resolve(): int|string|null
    {
        return auth()->user()?->team_id
            ?? request()->route('tenant_id')
            ?? session('current_tenant_id')
            ?? self::fromSubdomain();
    }

    private static function fromSubdomain(): int|string|null
    {
        if (! preg_match('/^([^.]+)\./', request()->getHost(), $matches)) {
            return null;
        }

        return Team::where('subdomain', $matches[1])->value('id');
    }
}
```

Host-derived tenant IDs (`request()->getHost()`, route parameters, subdomains)
must only run behind Laravel's `TrustHosts` middleware (or equivalent host
validation). The resolved id still has to be authorized against the
authenticated user — an untrusted `Host` header is not proof of tenancy.

```php
// config/data-lens.php
'cache' => [
    'tenant_resolver' => [\App\Support\TenantResolver::class, 'resolve'],
],
```

Each strategy is only consulted when the previous one returns `null`, so the
fallback order above is the order they are actually tried.

### 2. Laravel Context (Queued Jobs)

Automatically handled for background jobs:

```php
// In your job
use Illuminate\Support\Facades\Context;

$tenantKey = config('data-lens.tenant_context.key', 'tenant_id');
$tenantId = Context::get($tenantKey);
```

### 3. Filament Tenant System

If using Filament's built-in tenancy:

```php
// Automatically resolved from:
filament()->getTenant()?->getKey()
```

### 4. Popular Package Auto-Detection

Automatically detects:

- **Spatie Laravel Multitenancy**: `tenant()`
- **Tenancy for Laravel**: `tenant('id')`

### When No Tenant Resolves

With `tenant_aware` on, every report query on a table that has the tenant column is limited to the resolved tenant. When none of the strategies above returns a tenant, the query throws `Padmission\DataLens\Exceptions\MissingTenantException` ("Tenant awareness is enabled but no tenant is resolvable") instead of returning every tenant's rows. This applies to the Results tab, summaries (cached ones too), summary and dashboard widgets, the reports API and aggregate filters; the filter builder's **Count matches** and the Summaries table say no tenant is selected. A query that touches no table with the tenant column needs no tenant, but an aggregate filter on a related table that has one still needs it. Data Lens adds its own tenant filter only to the report's base table and to aggregate filter joins. Relationship columns, relationship filters, calculated and aggregate columns, and filter value suggestions rely on your models' own tenant scopes, so give tenant-owned models a global scope.

A context that reports across tenants on purpose, such as an admin panel that clears the tenant, allows it with a callable:

```php
// config/data-lens.php
'tenant_context' => [
    'key' => 'tenant_id',
    'allow_without_tenant' => [\App\Support\AdminReporting::class, 'acrossTenants'],
],
```

```php
namespace App\Support;

use Illuminate\Support\Facades\Context;

class AdminReporting
{
    public static function acrossTenants(): bool
    {
        return Context::get('admin_reporting') === true;
    }
}
```

Data Lens asks the callable for each query, and only when no tenant resolves, so it never widens a query that has a tenant. Only a return value of `true` allows the query. Use the `[Class::class, 'method']` form so `php artisan config:cache` can store it.

## Tenant-Shared Reports

By default, reports are owned by their creator and only visible to that user (plus anyone they explicitly share with via the per-user pivot). For teams that want every report to be visible to every member of a tenant, Data Lens ships an opt-in tenant-sharing layer that lives on top of the multi-tenancy you configured above.

Both modes can be enabled at the same time — visibility combines additively.

### Enable

Two independent feature flags under `features.sharing` in `config/data-lens.php`:

```php
'features' => [
    'sharing' => [
        // Existing per-user sharing — unaffected
        'user_sharing_enabled' => true,

        // New: expose a per-report "Share with my team" toggle
        'tenant_sharing_enabled' => true,

        // New: every newly created report is shared with the tenant
        'auto_share_with_tenant' => false,
    ],
],
```

Both flags require `data-lens.tenant_aware => true` (set in [Step 1](#step-1-configure-tenant-awareness-before-migrations) above). Setting either flag without tenancy enabled logs a boot-time warning and the flags are ignored.

`auto_share_with_tenant => true` implies `tenant_sharing_enabled => true` — you don't need to set both; enabling auto-share is sufficient on its own.

When `auto_share_with_tenant` is on:

- The per-report toggle is hidden in the form.
- Every new report is created with `shared_with_tenant = true`.
- The "newly shared" notification is suppressed (otherwise every report creation would notify every tenant member).
- Existing reports are **not** retroactively shared. See [Backfill](#backfill) below.

### What gets shared

When a report is tenant-shared:

- Every user in the same tenant sees it in their report list, under the **Shared with My Team** tab (see [Finding Shared Reports](/usage/reports#finding-shared-reports)).
- Every user in the tenant can run it and export it. Scheduling it and managing its API access stay with the creator by default.
- Only the **creator** can edit or delete it by default. This is enforced by the default policy and can be overridden.

### Permissions

Data Lens ships with `Padmission\DataLens\Policies\DefaultCustomReportPolicy`, registered automatically only if your application has not already registered a policy for `CustomReport`. The default rules:

<table>
<thead>
  <tr>
    <th>
      Action
    </th>
    
    <th>
      Default rule
    </th>
  </tr>
</thead>

<tbody>
  <tr>
    <td>
      <code>
        viewAny
      </code>
      
      , <code>
        create
      </code>
    </td>
    
    <td>
      Always allowed
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        view
      </code>
    </td>
    
    <td>
      Creator, per-user pivot member, or tenant member of a shared report
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        update
      </code>
      
      , <code>
        delete
      </code>
      
      , <code>
        share
      </code>
      
      , <code>
        schedule
      </code>
    </td>
    
    <td>
      Creator only
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        export
      </code>
    </td>
    
    <td>
      Anyone who can <code>
        view
      </code>
      
       the report
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        manageSchedules
      </code>
    </td>
    
    <td>
      Follows <code>
        schedule
      </code>
      
      , then <code>
        update
      </code>
      
       (creator only)
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        manageApi
      </code>
      
      , <code>
        createSummary
      </code>
    </td>
    
    <td>
      Follow <code>
        update
      </code>
      
       (creator only)
    </td>
  </tr>
</tbody>
</table>

`export`, `manageSchedules`, `manageApi`, `createSummary` and `share` are answered, in order, by a policy method of that name, a `Gate::define()`, or an `authorizeUsing()` callback. When none of them answers, Data Lens asks the abilities in the table instead (`view`, `schedule` or `update`), through your own policy if you registered one. When nothing answers those either, only the report's creator may manage it. None of them can grant these to a user who cannot `view` the report.

Editing or deleting a report's summaries uses the report's `update` ability.

To grant edit or delete to admins or other roles, publish your own `CustomReportPolicy`:

```php
namespace App\Policies;

use App\Models\User;
use Padmission\DataLens\Models\CustomReport;

class CustomReportPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, CustomReport $report): bool
    {
        return $report->isAccessibleBy($user);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, CustomReport $report): bool
    {
        if ($user->getKey() === $report->creator_id) {
            return true;
        }

        return $user->hasPermissionTo('data-lens.reports.edit-any');
    }

    public function delete(User $user, CustomReport $report): bool
    {
        return $user->hasPermissionTo('data-lens.reports.delete-any');
    }

    public function share(User $user, CustomReport $report): bool
    {
        return $this->update($user, $report);
    }

    public function schedule(User $user, CustomReport $report): bool
    {
        return $this->update($user, $report);
    }

    // Optional: without these, Data Lens falls back to schedule(), then update(), then the creator.
    public function manageSchedules(User $user, CustomReport $report): bool
    {
        return $this->schedule($user, $report);
    }

    public function manageApi(User $user, CustomReport $report): bool
    {
        return $this->update($user, $report);
    }
}
```

Register it in your `AuthServiceProvider`:

```php
protected $policies = [
    \Padmission\DataLens\Models\CustomReport::class => \App\Policies\CustomReportPolicy::class,
];
```

The example above uses `spatie/laravel-permission`; any permission system works the same way.

### Notifications

When a user turns on the "Share with my team" toggle, whether on a new report or an existing one, the tenant's members are notified, except the report's creator. If you configure a [`filter_query`](/essentials/configuration#report-sharing-configuration) for the share picker, only the tenant members it lets through are notified. Default channels: database **on**, email **off**.

A report is announced once. The first notice sent is recorded in `tenant_share_announced_at`, and turning sharing off and on again later does not notify the tenant again. A duplicate starts unannounced.

Configurable under `features.sharing.notifications`:

```php
'notifications' => [
    // ... existing user-sharing keys

    'tenant_database' => true,
    'tenant_email' => false,
    'tenant_notification_class' => \Padmission\DataLens\Notifications\ReportSharedWithTenantNotification::class,
],
```

If both `tenant_database` and `tenant_email` are disabled, the observer short-circuits and never dispatches the queued notification job. Replace `tenant_notification_class` to customize subject, body, or delivery — your class receives the `CustomReport` as a constructor argument.

### Backfill

When you first enable `auto_share_with_tenant`, existing reports remain user-private until someone flips the toggle. To share every existing report in a tenant in one shot:

```php
$tenantId = $tenant->getKey(); // command argument, tenant lookup, or loop
$tenantColumn = config('data-lens.column_names.tenant_foreign_key', 'tenant_id');

\Padmission\DataLens\Models\CustomReport::query()
    ->where($tenantColumn, $tenantId)
    ->update(['shared_with_tenant' => true]);
```

Read the column from config rather than hardcoding `tenant_id` — the name is
configurable via `column_names.tenant_foreign_key`, and the package itself
resolves it that way.

### Creator deletion

`creator_id` is nullable so reports survive author offboarding. Review any code that accesses `$report->creator->name` for null safety. We recommend nulling `creator_id` in your `User` model's `deleting` event:

```php
namespace App\Models;

protected static function booted(): void
{
    static::deleting(function (User $user): void {
        \Padmission\DataLens\Models\CustomReport::query()
            ->where('creator_id', $user->getKey())
            ->update(['creator_id' => null]);
    });
}
```

A report with a null `creator_id` is still accessible to every tenant member if `shared_with_tenant = true`. If it is not shared, only an admin (via your policy override) can act on it.

## Testing Your Setup

### Test 1: Verify Database Schema

Check that tenant foreign keys were added:

```sql
-- Should show team_id column
DESCRIBE custom_reports;
DESCRIBE custom_report_schedules;
```

### Test 2: Test Tenant Resolution

Create a simple test command or tinker session:

```php
// In php artisan tinker
use Padmission\DataLens\Support\TenantResolver;

// Test current tenant resolution
dd(TenantResolver::getTenantId()); // Should return your expected tenant ID
```

### Test 3: Cache Isolation

`CacheManager` automatically appends a `tenant_{id}` segment to every cache key and tag when `tenant_aware` is enabled and a tenant can be resolved (see `buildKey()` in `Padmission\DataLens\Services\CacheManager`). To verify isolation in practice, create data as two different tenants and confirm a `data-lens:clear-cache` under one tenant doesn't affect cached data visible under the other.

### Test 4: Create Test Report

1. Log in to your Filament admin
2. Navigate to Custom Reports
3. Create a simple report
4. Check database: `SELECT * FROM custom_reports` should show your tenant ID

## Troubleshooting

### Issue: Migration Failed - Tenant Column Missing

**Problem:** Ran migrations before enabling `tenant_aware = true`. The tenant
column is only created when tenancy is enabled at migration time, so the table
exists without it.

**Do not roll back.** `migrate:rollback` drops the `custom_reports` table and
takes every saved report with it. Add the column with a forward migration
instead:

```bash
php artisan make:migration add_tenant_key_to_custom_reports_table
```

```php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\Support\Utils;

return new class extends Migration
{
    public function up(): void
    {
        $table = config('data-lens.table_names.custom_reports');
        $tenantKey = Utils::getTenantKeyName();

        if (Schema::hasColumn($table, $tenantKey)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($tenantKey): void {
            $blueprint->foreignId($tenantKey)->nullable();
        });
    }
};
```

Enable `tenant_aware => true`, run `php artisan migrate`, then backfill the new
column with the correct tenant for each existing report before making it
non-nullable. Existing rows have no tenant, so they stay invisible under tenant
scoping until you do.

### Issue: "Tenant awareness is enabled but no tenant is resolvable"

**Problem:** A report ran where no tenant resolves, so Data Lens refused to return every tenant's rows. Fix the tenant resolution with the debug steps below. If the context reports across tenants on purpose, allow it with `tenant_context.allow_without_tenant` ([When No Tenant Resolves](#when-no-tenant-resolves)).

### Issue: Reports Show All Data (No Tenant Isolation)

**Problem:** One of these:

- The report's table has no tenant column, so Data Lens adds no tenant filter.
- The rows come from a relationship column, a relationship filter, a calculated or aggregate column, or a filter value suggestion. Data Lens adds no tenant filter there, so the related model needs its own tenant scope.
- `allow_without_tenant` returned `true` in a context where the tenant should have resolved but did not.

**Debug steps:**

```php
// 1. Check tenant resolution
dd(\Padmission\DataLens\Support\TenantResolver::getTenantId()); // Should not be null

// 2. Check if user is properly authenticated with tenant context
dd(auth()->user(), filament()->getTenant());

// 3. Verify your models have tenant scoping
dd(\App\Models\Shop\Product::withoutGlobalScopes()->count()); // All records
dd(\App\Models\Shop\Product::count()); // Tenant-scoped records
```

### Issue: Cache Not Isolated

**Problem:** Cache keys don't include tenant prefix

**Solution:** Verify tenant resolver in cache config:

```php
// app/Support/TenantResolver.php
public static function resolve(): int|string|null
{
    return auth()->user()?->company_id; // Must return the actual tenant ID
}
```

```php
// config/data-lens.php
'cache' => [
    'tenant_resolver' => [\App\Support\TenantResolver::class, 'resolve'],
],
```

### Issue: Scheduled Reports Missing Tenant Context

**Problem:** Background jobs don't have tenant context

**Debug:**

```php
// Check if Context is set in job
use Illuminate\Support\Facades\Context;

// In your job or scheduled task
$tenantKey = config('data-lens.tenant_context.key', 'tenant_id');
$tenantId = Context::get($tenantKey);
if (!$tenantId) {
    \Log::error('Tenant context missing in scheduled job');
}
```

### Issue: Foreign Key Constraint Errors

**Problem:** Models not properly configured with tenant relationships

**Solution:** Ensure all your models have tenant foreign keys and relationships:

```php
// Migration for your models
Schema::create('products', function (Blueprint $table) {
    $table->id();
    $table->foreignId('team_id')->constrained()->cascadeOnDelete();
    // other columns
});

// Model
class Product extends Model
{
    use BelongsToTeam;
    
    protected $fillable = ['team_id', /* other fields */];
}
```

## Advanced Configuration

### Custom Tenant Model Registration

```php
// Register custom tenant model
DataLens::useTenantModel(\App\Models\Organization::class);
```

### Performance Optimization for Large Tenants

```php
// config/data-lens.php
'cache' => [
    'ttl' => [
        'model_relationships' => 43200, // 12 hours for stable tenant data
    ],
],

'through_relationships' => [
    'optimize_queries' => true, // Enable query optimization
    'cache_ttl' => 43200, // 12 hours — cache duration for through-relationship metadata
],
```

### Custom Email Headers for Tenant Context

```php
class TenantAwareReportEmail extends \Padmission\DataLens\Mail\ReportEmail
{
    public function build()
    {
        $this->withSymfonyMessage(function ($message) {
            $message->getHeaders()->addTextHeader(
                'X-Tenant-ID', 
                $this->schedule->customReport->getTenantKey()
            );
        });
        
        return parent::build();
    }
}

// Register in config
'mailable_classes' => [
    'report_email' => TenantAwareReportEmail::class,
],
```

### Debugging Tenant Resolution Chain

Add debugging to understand resolution priority:

```php
// app/Support/TenantResolver.php
namespace App\Support;

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;

class TenantResolver
{
    public static function resolve(): int|string|null
    {
        $tenantId = auth()->user()?->team_id;

        if ($tenantId) {
            Log::debug('Tenant resolved from auth user', ['tenant_id' => $tenantId]);
        }

        if (! $tenantId && ($tenantId = Context::get('team_id'))) {
            Log::debug('Tenant resolved from context', ['tenant_id' => $tenantId]);
        }

        if (! $tenantId && ($tenantId = filament()->getTenant()?->getKey())) {
            Log::debug('Tenant resolved from Filament', ['tenant_id' => $tenantId]);
        }

        Log::debug('Final tenant resolution', ['tenant_id' => $tenantId]);

        return $tenantId;
    }
}
```

```php
// config/data-lens.php
'cache' => [
    'tenant_resolver' => [\App\Support\TenantResolver::class, 'resolve'],
],
```

## Security Considerations

### Preventing Cross-Tenant Data Access

1. **Always use tenant-aware queries** - Never bypass global scopes without explicit reason
2. **Validate tenant ownership** - In API endpoints, verify user belongs to tenant
3. **Secure cache isolation** - Ensure tenant resolver never returns null unexpectedly
4. **Audit tenant access** - Log tenant switches for security monitoring

### Testing Multi-Tenant Security

Create tests to verify tenant isolation:

```php
it('prevents cross-tenant data access', function () {
    $tenant1 = Team::factory()->create();
    $tenant2 = Team::factory()->create();
    
    $report1 = CustomReport::factory()->for($tenant1, 'team')->create();
    $report2 = CustomReport::factory()->for($tenant2, 'team')->create();
    
    // Act as tenant1 user
    $user1 = User::factory()->for($tenant1, 'team')->create();
    actingAs($user1);
    
    // Should only see tenant1 reports
    expect(CustomReport::count())->toBe(1);
    expect(CustomReport::first()->id)->toBe($report1->id);
});
```

## Best Practices

1. **Enable tenant awareness early** - Before any migrations
2. **Test thoroughly** - Verify isolation at query, cache, and job levels
3. **Monitor performance** - Multi-tenant queries can be slower
4. **Plan for scaling** - Consider tenant-specific databases for large installations
5. **Document your setup** - Include tenant model relationships in your project docs

## Migration from Non-Tenant Setup

If you need to add multi-tenancy to existing Data Lens installation:

1. **Backup your data** - Custom reports will need tenant assignment
2. **Update configuration** - Enable tenant awareness
3. **Create migration** to add tenant foreign keys to existing tables
4. **Assign existing data** to appropriate tenants
5. **Test thoroughly** - Ensure no data loss during transition

This completes your multi-tenant setup. Your Data Lens installation now provides secure, isolated reporting for each tenant with automatic query scoping and cache isolation.
