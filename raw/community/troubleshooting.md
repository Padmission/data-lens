# Troubleshooting

> Common issues and how to fix them

## Installation Issues

### Styles Missing

**Problem:** Column and filter builders look broken or unstyled

**Solution:**

1. Ensure you have a custom Filament theme
2. Add the plugin's views to your theme CSS file (`resources/css/filament/admin/theme.css`):
```css
@source '../../../../vendor/padmission/data-lens';
```
3. Rebuild your assets:
```bash
npm run build
```

### Plugin Not Appearing

**Problem:** Data Lens doesn't show in Filament navigation

**Solution:**

1. Clear all caches:```bash
php artisan cache:clear
php artisan config:clear
php artisan view:clear
```
2. Verify plugin registration:```php
use Padmission\DataLens\DataLensPlugin;

->plugins([
    DataLensPlugin::make(),
])
```
3. Check navigation visibility:```php
DataLensPlugin::make()
    ->shouldRegisterNavigation(true)
```

## Configuration Issues

### Multi-Tenant Data Leakage

**Problem:** Users see data from other tenants

**Solution:**

1. Enable tenant awareness in config **before** migrations:```php
'tenant_aware' => true,
```
2. Verify tenant foreign key exists in database tables
3. Verify tenant is properly detected in your application
4. If using custom tenant resolution, configure it in the cache settings:```php
// config/data-lens.php
'cache' => [
    'tenant_resolver' => [\App\Support\TenantResolver::class, 'resolve'],
],
```

<br />

Use an array callable, not a closure — `config:cache` cannot serialise
closures, so a cached config would fail to load. See
[Multi-Tenancy](/essentials/multi-tenancy) for the resolver class.

### Excluded Columns Still Appearing

**Problem:** Sensitive columns show in report builder

**Solution:**

1. Run the detection command:```bash
php artisan data-lens:suggest-excluded-columns --format=config
```
2. Update config with suggestions:```php
'excluded_columns' => [
    'global' => ['password', 'api_token'],
    'models' => [
        User::class => ['ssn'],
    ],
],
```
3. Clear cache:```bash
php artisan data-lens:clear-cache
```

## Performance Issues

### Slow Report Loading

**Problem:** Reports take too long to generate

**Solution:**

1. Enable caching in `config/data-lens.php` (on by default outside the `local` environment):```php
'cache' => [
    'enabled' => true,
    'force_in_local' => true, // Also cache when APP_ENV=local
],
```
2. Add database indexes on filtered columns:```sql
CREATE INDEX idx_orders_created_at ON orders(created_at);
CREATE INDEX idx_orders_status ON orders(status);
```
3. Optimize through relationships:```php
'through_relationships' => [
    'optimize_queries' => true,
],
```

### Export Timeouts

**Problem:** Large exports fail or timeout

**Solution:**

1. Enable queued exports in config/data-lens.php:```php
'exports' => [
    'should_queue' => true,
],
```
2. Exports already split across workers in `chunk_rows` parts. Point every worker at a shared disk (S3 or NFS). Only a table without a usable primary key is written by one streaming job:```php
// config/data-lens.php
'exports' => [
    'chunk_rows' => 25000,
    'queue' => env('DATA_LENS_QUEUE'),
],
```
3. Ensure queue workers are running:```bash
php artisan queue:work
```

### XLSX Export Download Fails Over HTTP

**Problem:** XLSX file downloads fail over HTTP but work correctly over HTTPS

**Solution:**

1. Use HTTPS for your application. XLSX exports require a secure connection to download properly.
2. For local development with Laravel Herd:```bash
herd secure
```
3. For production, ensure your server is configured with a valid SSL certificate.

> **Note:** The file format itself does not require HTTPS. This is a mixed-content
> rule: when an HTTPS page starts a download that is served over — or redirects to —
> plain HTTP, browsers block it as a mixed download. Serving the whole application,
> including the download URL, over HTTPS avoids it.

## API Issues

### 403 Forbidden Error

**Problem:** API requests return 403 Forbidden

**Solution:**

1. Check IP whitelisting in config/data-lens.php:```php
'api' => [
    'ip_whitelist' => ['your.ip.address'],
],
```
2. Verify API is enabled for the report:
  - Navigate to report settings
  - Enable API access
  - Generate API key
3. Check authentication method is correct

### Report Not Found via API

**Problem:** 404 error when accessing report via API

**Solution:**

1. Verify using correct UUID (not ID)
2. Check API is enabled for report:```sql
-- MySQL / MariaDB
SELECT api_uuid, settings->>'$.api.enabled'
FROM custom_reports
WHERE name = 'Your Report';
```

```sql
-- PostgreSQL (settings is jsonb; the MySQL path syntax does not apply)
SELECT api_uuid, settings->'api'->>'enabled'
FROM custom_reports
WHERE name = 'Your Report';
```
3. Ensure report exists and user has access

## Scheduling Issues

### Scheduled Reports Not Sending

**Problem:** Reports don't run at scheduled times

**Solution:**

1. Verify Laravel scheduler is running:```bash
* * * * * cd /your-project && php artisan schedule:run
```
2. Add Data Lens command to scheduler:```php
Schedule::command('data-lens:check-scheduled-reports')->everyMinute();
```
3. Check for errors:```bash
php artisan data-lens:check-scheduled-reports --debug
```
4. Verify email configuration:```bash
MAIL_MAILER=smtp
MAIL_FROM_ADDRESS=noreply@example.com
```

### Scheduled Report Stuck in Processing

**Problem:** Schedule history shows `processing` status but never completes

**Solution:**

1. Check queue workers are running:```bash
php artisan queue:work
```
2. Check for failed jobs:```bash
php artisan queue:failed
```
3. Retry failed jobs:```bash
php artisan queue:retry all
```
4. The job chain (`GenerateScheduledExportJob` → `SendScheduledReportEmailsJob`) has proper failure handling - if a job fails, the history status updates to `failed` with error details stored in `error_message`.

### Remote Storage Export Failures

**Problem:** Exports to S3 or other remote storage fail silently

**Solution:**

1. Check your storage disk configuration in `config/filesystems.php`
2. Verify credentials and permissions for the remote disk
3. Export jobs now throw clear exceptions on write failures:```text
RuntimeException: Failed to write file to remote disk: {filename}
```
4. Check Laravel logs for detailed error messages

### Attachment Size Errors

**Problem:** Email reports fail with attachment too large

**Solution:**

1. Configure max attachment size:```php
'scheduling' => [
    'max_attachment_size' => 5120, // 5MB in KB
],
```
2. Large reports will automatically use download links instead

## Cache Issues

### Stale Data After Model Changes

**Problem:** New fields don't appear after database changes

**Solution:**

1. Clear all Data Lens cache:```bash
php artisan data-lens:clear-cache --force
```
2. Clear specific cache type:```bash
php artisan data-lens:clear-cache --type=model_fields
```
3. For multi-tenant apps, ensure cache is cleared for all tenants

### Cache Not Clearing on File/Database Drivers

**Problem:** Cache entries persist after `data-lens:clear-cache` on the `file` or `database` cache driver

**Solution:**

1. File/database drivers don't support cache tags, so Data Lens falls back to a tracked key registry per cache type. Only keys written *after* this tracking was in place will be cleared reliably.
2. Prefer Redis (or another tag-supporting driver) in production for more reliable clearing:
```bash
CACHE_DRIVER=redis
```

## Common Error Messages

### "Relationship class could not be determined"

**Cause:** Invalid relationship path or excluded relationship

**Fix:**

- Check relationship exists in model
- Verify not in `excluded_relationships` config
- Ensure proper relationship naming

### "Column type could not be resolved"

**Cause:** Unknown database column type

**Fix:**

- Check column exists in database
- Verify column isn't in `excluded_columns`
- Clear cache and retry

### "Export file not found"

**Cause:** Export job failed or file was cleaned up

**Fix:**

- Check Laravel logs for export errors
- Verify storage disk permissions
- Ensure queue workers are running

## Debug Mode

Enable detailed logging for troubleshooting:

1. Set environment variables:```bash
APP_DEBUG=true
LOG_LEVEL=debug
```
2. Run commands with debug flag:```bash
php artisan data-lens:check-scheduled-reports --debug
```
3. Check logs:```bash
tail -f storage/logs/laravel.log
```

## Getting Help

If issues persist:

1. Gather information:
  - PHP version: `php -v`
  - Laravel version: `php artisan --version`
  - Filament version: `composer show filament/filament`
  - Data Lens version: `composer show padmission/data-lens`
  - Error messages and stack traces
2. Check for updates:```bash
composer update padmission/data-lens
```
3. [Open an issue on GitHub](https://github.com/Padmission/data-lens/issues), including all gathered information and steps to reproduce.
