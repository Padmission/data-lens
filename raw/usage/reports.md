# Reports

> Building, sharing, exporting, and scheduling reports

## Creating Reports

1. Navigate to "Custom Reports" in your Filament panel
2. Click "New Custom Report"
3. Enter a name and select your data model

### Column Configuration

#### Adding Columns

Use the column builder to add:

- Direct model fields
- Related model fields through relationships
- Aggregate columns for calculations

#### Column Formatting

Click the paint brush icon to customize:

**Display Options:**

- Text color (danger, gray, info, primary, success, warning)
- Text size (xs, sm, md, lg)
- Font weight (thin to black)
- Font family (sans-serif, serif, monospace)

**Text Enhancements:**

- Prefix/suffix text (e.g., "$" for currency, "%" for percentages)
- Heroicons with customizable position and color
- Character/word limits with truncation
- Line clamping for multi-line text
- HTML rendering (sanitized)

**Numeric Formatting:**

- Decimal places control
- Locale-specific formatting (e.g., "en_US", "de_DE")
- Value division (e.g., cents to dollars with divideBy: 100)

**Date Formatting:**

- Predefined formats: date only, datetime, time only, relative time
- Custom PHP date format strings
- Date tooltips on hover

**Interactive Features:**

- Copy to clipboard functionality
- Custom success messages

### Aggregate Columns

Create calculated columns using the aggregate configuration modal (gear icon):

**Supported Functions:**

- COUNT - Count related records
- COUNT DISTINCT - Count unique values
- SUM - Total numeric values
- AVG - Average values
- MIN/MAX - Find minimum/maximum values

**Aggregate Filtering:**

- Complex filter conditions
- Multiple filter groups with AND/OR logic
- Field and relationship-based filters

### Relationship Support

Data Lens intelligently handles all Laravel relationship types:

**Single-Value Relationships:**

- BelongsTo - Direct parent record access
- HasOne - Single related record fields
- HasOneThrough - Navigate through intermediate models
- MorphOne - Polymorphic single relationships

**Multi-Value Relationships:**

- HasMany - Aggregate multiple related records
- HasManyThrough - Aggregate through intermediates
- BelongsToMany - Many-to-many aggregations

### Report Filtering

The **Filters** tab lists a report's conditions as plain-English sentences, such as "Status is any of Paid" or "Has a unit where Bedrooms is at least 3". Select a sentence to edit it in the panel beside the list.

- **Add condition** opens a field picker. Search finds the report's fields, its relationships, and fields on related records ("status" also finds "Tenancies › Status").
- **Related records** conditions check for at least one, or no, related record. Every condition inside one applies to the same related record. You can follow up to three relationships deep.
- **Show records matching all / any** sets how the top-level conditions combine.
- **Add "or"** on a condition (or **Add "any of" set**) creates a set whose conditions are combined with "any" or "all", independently of the top level.
- **Count matches** counts the records the unsaved filters match.
- Aggregate conditions (counts or totals of related records) are under **Related records** in the picker when aggregate filters are enabled.

Incomplete conditions are flagged in amber and must be finished before a new or changed condition can be saved. Conditions saved by an earlier version are never blocked: you can always open and re-save an existing report.

The builder reads and writes the same stored filters as earlier versions, so existing reports, the API, exports and schedules behave exactly as before. To keep the previous filter-group builder, set `features.filter_builder.style` to `classic` (see [Configuration](/essentials/configuration#feature-toggles)).

## Report Sharing

Share reports with other users in your organization.

### Sharing a Report

1. Open a report and click "Edit"
2. In the "Share with Users" dropdown, select users
3. Save the report

### Notifications

When you share a report, selected users receive:

- **In-app notification** - Appears in the notification bell
- **Email notification** - Sent to their email address

Both notification types can be enabled/disabled in configuration. See [Report Sharing Configuration](/essentials/configuration#report-sharing-configuration) for details.

### Finding Shared Reports

When sharing is enabled, the Custom Reports list is split into tabs:

<table>
<thead>
  <tr>
    <th>
      Tab
    </th>
    
    <th>
      Lists
    </th>
  </tr>
</thead>

<tbody>
  <tr>
    <td>
      <strong>
        My Custom Reports
      </strong>
    </td>
    
    <td>
      Reports you created.
    </td>
  </tr>
  
  <tr>
    <td>
      <strong>
        Shared with Me
      </strong>
    </td>
    
    <td>
      Reports someone else shared with you directly. Shown when <code>
        user_sharing_enabled
      </code>
      
       is on.
    </td>
  </tr>
  
  <tr>
    <td>
      <strong>
        Shared with My Team
      </strong>
    </td>
    
    <td>
      Reports a teammate shared with your whole tenant that weren't also shared with you directly. Shown when <a href="/essentials/multi-tenancy#tenant-shared-reports">
        tenant sharing
      </a>
      
       is on and the panel has a Filament tenant.
    </td>
  </tr>
</tbody>
</table>

A report appears in only one tab. The tabs sort the reports the list already showed into groups and don't change who can see a report. Your own reports never appear under the shared tabs, even if they're also on their own share list. A copy you make with **Duplicate** belongs to you, so it appears under My Custom Reports. The copy doesn't keep the original's shared users, isn't shared with your tenant (unless your app shares every new report with the tenant), and its API access is off, whatever the original's settings.

To take a report someone shared with you off your list, use **Remove from my list** on its row or in the report's Actions menu. Only you are removed from its share list; the report and everyone else it is shared with keep it. It isn't offered on a report shared with your whole tenant, because that report would stay on your list through the tenant share. Hosts can restrict it with a `leave` policy method or gate, and can record it by listening for `Padmission\DataLens\Events\CustomReportRemovedFromList`.

- The list opens on the first tab that has reports. Someone who has created no reports but has been sent some lands on Shared with Me.
- The shared tabs add a **Shared By** column with the report creator's name. The name comes from Filament (`HasName::getFilamentName()`, or else the user's `name` attribute).
- An empty shared tab explains what will appear there and doesn't show the empty-state **New Custom Report** button, because a new report would be listed under My Custom Reports. The header button is still there.
- With user and tenant sharing both off, the list stays one table of your own reports, with no tabs.

Shared with Me checks membership through your report model's `users()` relationship. If your app uses a custom report model (`DataLens::useCustomReportModel()`), any constraints you add to `users()` also apply here. For example, if `users()` only counts shares made in the current tenant, so does Shared with Me. The default policy checks access to view a report through the same relationship, so the tab lists exactly the shared reports a recipient can open. Tenant isolation works as it does elsewhere in Data Lens: through Filament's tenant scoping of the report model and the tenant check on team-shared reports.

#### All Reports for administrators

Hosts can give some users (administrators, say) an **All Reports** tab that lists every report in the current tenant, with a **Created By** column:

```php
use Padmission\DataLens\DataLens;

DataLens::showAllReportsTabWhen(fn (): bool => auth()->user()->isAdmin());
```

The list never opens on it. Listing a report doesn't grant access to it: viewing, editing, deleting and the other row actions still go through your report policy, so give the same users the matching policy rights if they should act on what they see. On a tenant-aware install the tab is only offered when a tenant is resolved, and only lists that tenant's reports. Pass `null` to remove the tab.

The tab keys are `ListCustomReports::MINE_TAB`, `SHARED_WITH_ME_TAB`, `SHARED_WITH_TEAM_TAB` and `ALL_REPORTS_TAB`. Labels and empty-state text are in the `list_tabs` group of the package translations, which you can override by publishing them.

### Access Control

- Report creators always have access
- Shared users can view the report
- Users only see other users from their tenant in the sharing dropdown

## Data Export

Export report data in multiple formats:

### Manual Export

1. Navigate to your report
2. Click the export button in the toolbar
3. Select format (CSV or XLSX)
4. Download begins automatically

### Queued Exports

For large datasets, exports are automatically queued:

- Progress tracked via notifications
- Download link provided when complete
- Configurable chunk size for performance

### Export Configuration

```php
// Per-panel settings in your panel provider
DataLensPlugin::make()
    ->exportsEnabled()
    ->exportFormats(['csv', 'xlsx'])
    ->defaultExportFormat('xlsx')
    ->useTimestampsInFilename(false)

// Global settings in config/data-lens.php
'exports' => [
    'should_queue' => true,  // Queue large exports
    'chunk_size' => 2000,    // Rows per batch
],
```

## Report Scheduling

Schedule reports for automatic generation and email delivery.

### Setting Up Schedules

**Note:** The Schedules tab only appears when scheduling is enabled in the plugin configuration.

1. Open a report and navigate to the "Schedules" tab
2. Click "New Schedule"
3. Configure schedule settings:

  - **Name**: Schedule identifier
  - **Frequency**: One-time, daily, weekly, monthly
  - **Recipients**: Email addresses for delivery
  - **Export Format**: CSV or XLSX
  - **Email Content**: Subject and optional body text

### Frequency Options

- **One-time**: Run once on a specific date
- **Daily**: Every day at specified time
- **Weekdays**: Monday-Friday only
- **Weekly**: Specific days of the week
- **Monthly by Date**: e.g., 1st and 15th
- **Monthly by Day**: e.g., First Monday

### Schedule Requirements

Add to your Laravel scheduler (`routes/console.php`):

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('data-lens:check-scheduled-reports')->everyMinute();
```

## Multi-Tenant Usage

For multi-tenant applications:

1. Enable tenant awareness in configuration
2. Reports automatically scope to current tenant
3. API calls respect tenant boundaries
4. Scheduled reports maintain tenant context

See the [Multi-Tenancy](/essentials/multi-tenancy) guide for full setup instructions.

## Performance Tips

- Add database indexes on frequently filtered columns
- Use filters to limit dataset size
- Enable caching for complex relationships
- Queue large exports
- Optimize database queries with proper indexes
