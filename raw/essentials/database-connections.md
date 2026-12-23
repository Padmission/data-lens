# Database connections

> Route report queries and schema introspection to a read replica

## Overview

By default, Data Lens runs report queries and schema introspection on the connection defined by the reportable model. Set a reporting connection when those reads should hit a replica or warehouse instead of the primary.

Data Lens internal tables — custom reports, schedules, summaries, and sharing — stay on the application's default connection. The override is not applied to those models.

## Configuration

Publish the config and set `db_connection`:

```bash
php artisan vendor:publish --tag="data-lens-config"
```

```php
// config/data-lens.php
'db_connection' => env('DATA_LENS_DB_CONNECTION'),
```

```env
DATA_LENS_DB_CONNECTION=reporting
```

Leave it empty to keep today's behavior: each reportable model uses its own connection.

## Per-model routing

Register a resolver when only some models should leave the primary. Return `null` to fall through to `db_connection`, then to the model's connection.

```php
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\DataLens;

DataLens::resolveConnectionUsing(function (Model $model): ?string {
    return str_starts_with($model::class, 'App\\Models\\Analytics\\')
        ? 'analytics_warehouse'
        : null;
});
```

The resolver is static for the process. In a long-lived worker, do not capture per-request state in the closure. Call `DataLens::clearConnectionResolver()` when the resolution should not outlive the current job, or decide only from the model.

A non-empty string wins. An empty string, whitespace, or a non-string falls through.

## What is routed

The resolved connection is used for:

- The report query, including filters, aggregates, eager loads of related models that do not set their own connection, exports, and summaries
- Schema introspection (fields, column types, filter types, suggested column exclusions)
- Custom-field aggregate SQL, which joins `custom_field_values` on that connection

Field and filter caches include the resolved connection name, so a replica with a different schema does not reuse the primary's cached metadata.

## Tenant safety

When tenant awareness is on and a tenant id is present:

- Models whose **native** table has no tenant column stay unscoped, even if the reporting schema has the column.
- Models whose native table has the tenant column, and whose reporting schema does not, throw instead of running the query unscoped.
- When both schemas have the column, the report query and aggregate joins constrain it to the current tenant.

## Caveats

The override is meant for a replica or warehouse that mirrors the primary schema.

- **custom_field_values must exist on the override** when a report uses custom-field aggregate columns. A warehouse that does not replicate that table will error on those columns.
- **Related models that set protected $connection stay on that connection.** Eager loads and on-demand aggregate queries follow the related model's own connection. Related models with no connection of their own follow the parent report query.
- **Keep the tenant column in sync.** A replica that drops `tenant_id` from a tenant-scoped table fails closed.
- **Cache keys include the connection name.** Entries written before this change are orphaned until they expire (about six hours). Run `php artisan data-lens:clear-cache` after deploying if you want them gone immediately.
