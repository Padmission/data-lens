# Commands

> Artisan commands for managing and maintaining Data Lens

## Available Commands

Data Lens provides several artisan commands to help manage and maintain your reporting system.

### data-lens:install

Interactive installation wizard for Data Lens.

```bash
php artisan data-lens:install [--force]
```

**Options:**

- `--force` - Force the operation to run, overwriting existing files

**Features:**

- Detects existing Filament panels
- Publishes configuration and migrations
- Runs migrations with confirmation
- Configures plugin settings interactively
- Registers plugin in panel providers
- Generates security policies

### data-lens:upgrade

Publishes newly added migrations and clears caches after a `composer update`. Data Lens already publishes new migrations automatically when Composer runs, so you only need this command if you set `DATA_LENS_AUTO_PUBLISH_MIGRATIONS=false`, or to clear caches.

```bash
php artisan data-lens:upgrade [--force]
```

**Options:**

- `--force` - Overwrite existing published files

Does not run migrations itself — your deploy pipeline still runs `php artisan migrate`. See the [Upgrade Guide](/getting-started/upgrade) for details.

### data-lens:check

Reports whether the database has the schema the installed package version requires, checked against the live schema.

```bash
php artisan data-lens:check [--json]
```

**Options:**

- `--json` - Output machine-readable JSON instead of a table

Exits non-zero when columns or tables are missing — wire it into CI to catch schema drift before production.

### data-lens:clear-cache

Clear Data Lens cache entries.

```bash
php artisan data-lens:clear-cache [--type=TYPE] [--force]
```

**Options:**

- `--type` - Specific cache type to clear (default: all)

  - `all` - Clear all Data Lens cache
  - `relationship_class`, `relationship_type`, `model_relationships`, `model_fields`, `filter_type` - Core metadata caches
  - `through_relationship_metadata`, `model_through_relationships` - Through-relationship caches
  - `summary_data`, `report_data` - Report and summary result caches
  - `custom_field_options` - Custom field option caches (when the Custom Fields integration is enabled)
- `--force` - Skip confirmation prompt

**Examples:**

```bash
# Clear all cache
php artisan data-lens:clear-cache

# Clear only model fields cache
php artisan data-lens:clear-cache --type=model_fields

# Clear cache without confirmation
php artisan data-lens:clear-cache --force
```

**Note:** Cache drivers that support tags (e.g. Redis) clear by tag; drivers that don't (file, database) fall back to a per-type key registry, so clearing a specific `--type` still only clears that type, not the whole cache.

### data-lens:suggest-excluded-columns

Scan models for sensitive columns that should be excluded from reports.

```bash
php artisan data-lens:suggest-excluded-columns [--model=MODEL] [--format=FORMAT] [--include-timestamps]
```

**Options:**

- `--model` - Specific model class to scan (repeatable, e.g. `--model="App\Models\User" --model="App\Models\Order"`)
- `--format` - Output format

  - `table` (default) - Display as formatted table
  - `config` - Output as copy-pastable config array
  - `json` - Output as JSON
- `--include-timestamps` - Include timestamp columns (`created_at`, `updated_at`, `deleted_at`, `email_verified_at`) in suggestions

**Examples:**

```bash
# Scan all models
php artisan data-lens:suggest-excluded-columns

# Scan specific model
php artisan data-lens:suggest-excluded-columns --model="App\Models\User"

# Get config-ready output
php artisan data-lens:suggest-excluded-columns --format=config
```

**Risk Levels:**

- **HIGH**: Passwords, tokens, API keys, secrets
- **MEDIUM**: Personal information, financial data, salaries
- **LOW**: Tracking data, analytics, configuration

### data-lens:check-scheduled-reports

Check for scheduled reports that are due and queue them for processing.

```bash
php artisan data-lens:check-scheduled-reports [--debug] [--limit=N]
```

**Options:**

- `--debug` - Enable detailed debug output
- `--limit` - Limit the number of due schedules processed in this run

**Usage:**
This command should be scheduled to run regularly via Laravel's task scheduler:

```php
// In routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('data-lens:check-scheduled-reports')->everyMinute();
```

**Features:**

- Identifies reports due for generation
- Queues report generation jobs
- Respects timezone settings
- Handles recurring schedules (daily, weekly, monthly)
- Updates next run times

### data-lens:prune-exports

Every export leaves a `data_lens_exports` record and a file on the export disk. Add the prune command to your scheduled tasks in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('data-lens:prune-exports')->daily();
```

The command first marks failed any `Queued`, `Exporting` or `Merging` export with no progress for `exports.stale_after_minutes` (default 360). It then deletes `Completed` and `Failed` exports older than `exports.prune_after_days` (default 30), with their file and any leftover part files.

### data-lens:prune-drafts

Delete drafts and working copies that nobody has touched recently. Saved reports are never deleted.

```bash
php artisan data-lens:prune-drafts [--days=14]
```

**Options:**

- `--days` - Delete drafts not updated in this many days (whole number, 1 or more, default 14)

**Usage:**
Schedule it daily. The command runs without a signed-in user and covers every workspace:

```php
// In routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('data-lens:prune-drafts')->daily();
```

**Features:**

- Removes each draft's summaries and cached data with it. With a soft-deleting report model the draft is soft-deleted, and its revisions stay until it is force-deleted
- Prunes a working copy by age even when its original was deleted
- Prints how many drafts it deleted

### data-lens:refresh-schedules

Recalculates the next run of every active schedule that is not due yet.

```bash
php artisan data-lens:refresh-schedules
```

Run it once after upgrading an app that uses immutable dates (`Date::use(CarbonImmutable::class)`) to a release with the schedule time fix, right after deploying. Schedules saved before that fix stored their next run at the wrong hour, and a stale run that is already due when the refresh runs, or fires before it, can be followed by the corrected run later the same day, so that schedule can send twice that day. A schedule keeps its stored run when that run is already due, or when the run it stands for has already passed, so the report still goes out late instead of being skipped. Exits non-zero when a schedule could not be recalculated or saved, after refreshing the rest.

## Deployment Commands

### Cache Management in Production

```bash
# Clear cache after deploying model changes
php artisan data-lens:clear-cache --force

# Warm cache by accessing reports (optional)
php artisan tinker
>>> \Padmission\DataLens\Services\ModelService::getAllModels();
```

### Multi-Tenant Deployments

For multi-tenant applications, cache is isolated per tenant. To clear cache for all tenants:

```bash
# Clear all tenant caches
php artisan data-lens:clear-cache --force

# Or manually clear cache for one tenant (requires tenant_aware => true)
php artisan tinker
>>> \Padmission\DataLens\Support\TenantResolver::setTenantContext(1); // Set tenant context
>>> \Padmission\DataLens\Services\CacheManager::clear();
```

## Maintenance Commands

### Database Cleanup

Remove old schedule history:

```sql
-- MySQL / MariaDB
DELETE FROM custom_report_schedule_history
WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY);
```

```sql
-- PostgreSQL
DELETE FROM custom_report_schedule_history
WHERE created_at < NOW() - INTERVAL '90 days';
```

### Queue Monitoring

Monitor report generation jobs:

```bash
# Check failed jobs
php artisan queue:failed

# Retry failed report jobs
php artisan queue:retry all
```

## Troubleshooting Commands

### Debug Report Generation

```bash
# Test report generation without scheduling
php artisan tinker
>>> $report = \Padmission\DataLens\Models\CustomReport::find(1);
>>> $service = app(\Padmission\DataLens\Services\ReportDataService::class);
>>> $data = $service->getData($report, 1, 50);
>>> dd($data);
```

### Check Configuration

```bash
# View current configuration
php artisan tinker
>>> config('data-lens');
```
