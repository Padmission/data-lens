# Installation

> Get started with Data Lens in just a few steps

## System Requirements

- **PHP**: 8.3 or higher
- **Laravel**: 12.x or 13.x
- **Filament**: 5.12.1 or higher

## Installation

```bash
composer require padmission/data-lens
php artisan data-lens:install
```

The interactive installer will:

- Detect existing Filament panels
- Publish migrations and configuration
- Run database migrations
- Configure the plugin with your preferences
- Register the plugin in your panel provider(s)
- Suggest security configurations

### Register the Plugin

If you skip the interactive installer, register the plugin manually in your panel provider:

```php
use Padmission\DataLens\DataLensPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        ->plugins([
            DataLensPlugin::make()
        ]);
}
```

## Configure Theme

Add Data Lens to your Filament theme to ensure all styles are included. If you have not yet created a custom theme, follow the [Filament theming documentation](https://filamentphp.com/docs/5.x/styling/overview#creating-a-custom-theme) to create one.

Add to your `theme.css`:

```css
@source '../../../../vendor/padmission/data-lens';
```

Then rebuild your theme assets:

```bash
npm run build
```

## Manual Installation

If you prefer to manually configure Data Lens instead of using the interactive installer:

### 1. Publish and Run Migrations

```bash
php artisan vendor:publish --tag="data-lens-migrations"
```

**Important**: For multi-tenant support, configure `tenant_aware = true` in the config file **before** running migrations.

> See the [Multi-Tenancy](/essentials/multi-tenancy) guide for step-by-step instructions.

```bash
php artisan migrate
```

### 2. Register the Plugin

In your Filament panel provider:

```php
use Padmission\DataLens\DataLensPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        ->plugins([
            DataLensPlugin::make()
        ]);
}
```

### 3. Configure Scheduled Reports (Optional)

To enable scheduled reports, add this to your Laravel scheduler:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('data-lens:check-scheduled-reports')->everyMinute();
```

Add this to `routes/console.php`.

## Verification

After installation:

1. Visit your Filament admin panel
2. Look for "Custom Reports" in the navigation
3. Create your first report to test functionality

## Next Steps

- Follow the [Quickstart](/getting-started/quickstart) to create your first report
- See [Configuration](/essentials/configuration) for the full list of plugin and config options
