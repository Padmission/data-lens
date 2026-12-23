# Report Builder API

> Create draft reports, edit working copies and publish them from your own code

The builder API lets your own code create and change reports through one validated write path. Everything lives in the `Padmission\DataLens\Builder` namespace.

Before it makes a working copy of a report, or saves one over its original, the writer checks that the user may see that report and passes your `view` policy, and refuses with an `AuthorizationException` otherwise. It never checks your `create` or `update` policies. `ReportInspector` takes no user; on a tenant-aware install it refuses, with `InvalidReportDefinition`, a report outside the current tenant. Authorize the user for creating and updating reports before you call either, as your own pages would. The draft strip on the report page does this for its own buttons: **Save changes** needs your `update` policy on the original and otherwise offers **Save as new report**, and **Save report**, **Save as my copy** and **Save as new report** need your `create` policy.

## Drafts and Working Copies

Code never edits a saved report in place. It works on a draft, and a person (or your code) then publishes it.

- A **draft** is a new report with `is_draft` set. It has no original.
- A **working copy** is a draft made from a saved report. Its `draft_of_id` points at that report, and its summaries remember their source through `source_summary_id`.

Draft rules, enforced inside Data Lens:

- Only the creator sees a draft. The report list hides drafts unless you set its **Report status** filter to Drafts or All reports, which shows your own.
- A draft can't be shared, scheduled or served by the API. Those actions are hidden and refused. `createDraft` never shares a report with the tenant.
- Dashboard widgets refuse drafts. A widget that points at a draft shows nothing, and drafts are missing from the widget pickers.
- Drafts and working copies that nobody touches for 14 days are deleted by `data-lens:prune-drafts`. Schedule it daily. See [Commands](/essentials/commands).

The draft columns, a `custom_report_revisions` table and the working copy fingerprint come from three new migrations, `07_`, `08_` and `09_`. Run `php artisan migrate` after upgrading. Rename the revisions table with `data-lens.table_names.custom_report_revisions`.

## A Report Definition

A `ReportDefinition` is the full desired state of a report. It is never a partial patch. Columns and filter groups use the same shape Data Lens stores.

```php
use Padmission\DataLens\Builder\ReportDefinition;

$definition = ReportDefinition::from([
    'data_model' => App\Models\Order::class,
    'columns' => [
        ['field' => 'number', 'label' => 'Number', 'type' => 'text', 'classification' => 'simple'],
        ['field' => 'name', 'label' => 'Customer', 'type' => 'text', 'classification' => 'simple', 'relationship' => 'customer'],
    ],
    'filter_groups' => [[
        'type' => 'filter_group',
        'id' => 'open-orders',
        'data' => [
            'logic_operator' => 'and',
            'expressions' => [
                ['type' => 'field_expression', 'id' => 'open-orders-status', 'data' => ['field' => 'status', 'operator' => 'equals', 'value' => 'open']],
            ],
        ],
    ]],
    'summaries' => [[
        'id' => null,
        'name' => 'Orders by customer',
        'configuration' => [
            'grouping' => ['columns' => [['field_name' => 'customer.name']]],
            'aggregations' => [['id' => 'total', 'source_column' => 'id', 'function' => 'count', 'label' => 'Total']],
        ],
    ]],
]);
```

A summary with an `id` keeps that existing summary. A summary with a `null` id is new. A summary missing from the list is removed.

`FilterTreeConverter` turns the builder tree that `FilterConditionValidator` accepts into stored filter groups, with `toStorage()`, and back, with `toBuilderTree()`.

## Validating with an Allowlist

`ReportDefinitionValidator::validate($definition, $allowlist)` throws `InvalidReportDefinition` with a plain-language message. `validateAndCount()` does the same and returns the row count. With `null`, it checks only that the model is allowed, the columns exist and the query runs: Data Lens's excluded columns and relationships are not checked. Pass an allowlist for any definition built from input you don't fully control.

`createDraft` and `apply` take an optional `FilterAllowlist`. With one, every column, relationship, filter field and summary grouping or aggregation field must be listed. Filters also go through `FilterConditionValidator`. See [Limiting What People Can Filter On](/usage/advanced-features#limiting-what-people-can-filter-on) for how to write one.

Validation always runs the report's query and a count, and a query failure is an `InvalidReportDefinition`. Every summary is built, and each new or changed one runs on the first 100 rows, set by `data-lens.builder.summary_test_rows`, so a summary that won't build or whose query fails is refused. A summary that fails only on a later row is not caught, and the report page shows the error when it renders that summary. On a plain draft, a change that removes a total, calculated or fallback column a summary groups by or totals is refused, because such a summary would still run and show blanks (a summary on a plain model field keeps working without its column); a working copy is checked when it is saved over its original instead (`SummaryDependencyBroken`).

With an allowlist, these are refused, each with its own message:

- Filter conditions on aggregates.
- Filter conditions with extra `settings`.
- Calculated columns.
- Fallback columns.
- Columns with `aggregate_filters`.
- A `data_model` other than the allowlist's `model()`.

## Writing

Resolve `ReportWriter` from the container. Each method acts for the user you pass. Only a draft's creator can change it, and a stranger gets an `AuthorizationException`. On a tenant-aware install, a workspace must be resolved first.

```php
use Padmission\DataLens\Builder\ReportWriter;

$writer = app(ReportWriter::class);

$result = $writer->createDraft($user, 'Open orders', $definition, $allowlist);

$result->report;         // the draft
$result->revisionId;     // createDraft: the draft as built. apply and undo: the state before the change
$result->changeSummary;  // ['Added column Number', ...]
$result->rowCount;
```

<table>
<thead>
  <tr>
    <th>
      Method
    </th>
    
    <th>
      What it does
    </th>
  </tr>
</thead>

<tbody>
  <tr>
    <td>
      <code>
        createDraft($user, $name, $definition, $allowlist = null)
      </code>
    </td>
    
    <td>
      Creates a private draft and its first revision, which holds the draft as built. There is no earlier state, so undoing this revision right away changes nothing: offer Undo from the first <code>
        apply
      </code>
      
      . After later changes, undoing it returns the draft to its first build.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        apply($draft, $definition, $user, $allowlist = null)
      </code>
    </td>
    
    <td>
      Stores a revision of the current state, then saves the new definition.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        undo($draft, $revisionId, $user, $expectedNewestRevisionId = null)
      </code>
    </td>
    
    <td>
      Restores a revision, and stores the state it replaced as a new revision. With <code>
        $expectedNewestRevisionId
      </code>
      
      , it refuses when the draft has a newer revision, or was edited after that revision.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        workingCopyFor($original, $user)
      </code>
    </td>
    
    <td>
      Returns your working copy of a saved report, or creates it.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        publish($draft, $user, $name = null)
      </code>
    </td>
    
    <td>
      Saves a draft as a report. See below.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        publishAsNew($draft, $user, $name)
      </code>
    </td>
    
    <td>
      Turns a draft or working copy into your own saved report. Any original stays as it is.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        discard($draft, $user)
      </code>
    </td>
    
    <td>
      Deletes a draft and its summaries. With a soft-deleting report model, the draft is soft-deleted and its revisions stay until it is force-deleted.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        impactOf($original)
      </code>
    </td>
    
    <td>
      Counts who is affected by changing a saved report.
    </td>
  </tr>
</tbody>
</table>

`publish` behaves by case:

- A plain draft becomes a saved report. It is shared with the tenant only if auto-share is on.
- A working copy of your own report is written onto the original, with the copy's name unless you pass one. If the original's definition, filter logic, name or summaries changed after the copy was made, it throws `OriginalChangedSinceCopy` and changes nothing; `publishAsNew` is the way out, and the report page offers **Save as new report**. Summaries update in place through `source_summary_id`, with their settings and widget configuration, new ones are created, and missing ones are deleted. The copy is deleted and the original is returned.
- A working copy of someone else's report becomes your own report, named "Copy of <name>

". If you can no longer see the original, it throws `AuthorizationException`, and `publishAsNew` is the way out.

</name>
- A working copy whose original was deleted becomes your own report under its current name.

`impactOf` returns a `ReportImpact` with `sharedUsers`, `schedules`, `summaries`, `dashboardWidgets` and `apiEnabled`. `affectsOthers()` is true when people, schedules, widgets or the API depend on the report. The report page uses it in the Save confirmation.

### Exceptions

All exceptions live in `Padmission\DataLens\Builder`, next to the services. This differs from the rest of Data Lens, which keeps exceptions in `Padmission\DataLens\Exceptions`.

<table>
<thead>
  <tr>
    <th>
      Exception
    </th>
    
    <th>
      Thrown when
    </th>
  </tr>
</thead>

<tbody>
  <tr>
    <td>
      <code>
        InvalidReportDefinition
      </code>
    </td>
    
    <td>
      The definition fails validation, or the report belongs to another workspace. The message is safe to show to a person.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        NotADraft
      </code>
    </td>
    
    <td>
      <code>
        apply
      </code>
      
      , <code>
        undo
      </code>
      
      , <code>
        publish
      </code>
      
      , <code>
        publishAsNew
      </code>
      
       or <code>
        discard
      </code>
      
       gets a saved report. Call <code>
        workingCopyFor()
      </code>
      
       first.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        SummaryDependencyBroken
      </code>
    </td>
    
    <td>
      <code>
        publish
      </code>
      
       would remove a column that a summary groups by or aggregates. <code>
        missingFields
      </code>
      
       maps each summary name to its missing fields.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        OriginalChangedSinceCopy
      </code>
    </td>
    
    <td>
      <code>
        publish
      </code>
      
       gets a working copy of your own report, and something publishing would write over changed on the original after the copy was made: its data model, columns, filters, filter logic, name or summaries. The copy keeps a fingerprint of those (<code>
        source_fingerprint
      </code>
      
      , migration <code>
        09_
      </code>
      
      ). Sharing, the API settings and the API link do not count, because publishing keeps them as they are. A copy made before <code>
        09_
      </code>
      
       ran has no fingerprint and falls back to comparing the original's <code>
        updated_at
      </code>
      
       with the copy's <code>
        created_at
      </code>
      
      .
    </td>
  </tr>
</tbody>
</table>

`apply` and `undo` also run the validator, so they throw `InvalidReportDefinition` for a bad definition. They validate before locking the draft, so a draft that changed while the change was checked is refused with `InvalidReportDefinition` too. Try `apply` again, or `undo` without `$expectedNewestRevisionId`; with it, the refusal is the stale one below, and a retry gets the same answer. `undo` throws Eloquent's `ModelNotFoundException` for a revision that doesn't belong to the draft. With `$expectedNewestRevisionId`, `undo` throws `InvalidReportDefinition` when the draft changed after that revision. Pass the `revisionId` of the change you are undoing, so a person's edits in the meantime are not overwritten.

## Reading

`ReportInspector` reads any report back as data.

```php
use Padmission\DataLens\Builder\ReportInspector;

$inspector = app(ReportInspector::class);

$definition = $inspector->definitionOf($report);
$description = $inspector->describe($report);
```

- `definitionOf()` returns the report as a `ReportDefinition`, ready to change and pass to `apply()`.
- `describe()` returns a `ReportDescription`: `definitionText` (one sentence about the data, filters and grouping), `rowCount`, `columnLabels` and `sampleRows`. Both arrays are keyed by column name. When two columns read the same field, the second is keyed `name__2`, the third `name__3`, skipping any key that is another column's own field name, so every column keeps its own label and values.

`describe()` returns at most five sample rows. Set `data-lens.builder.sample_rows` to a lower number to return fewer, or to `0` for none.

## Render Hooks

Hosts can add content to two pages with Filament render hooks. The names are constants on `DataLensRenderHook`.

<table>
<thead>
  <tr>
    <th>
      Constant
    </th>
    
    <th>
      Where it renders
    </th>
  </tr>
</thead>

<tbody>
  <tr>
    <td>
      <code>
        CREATE_PAGE_START
      </code>
    </td>
    
    <td>
      In a <strong>
        Describe it
      </strong>
      
       tab on the New report page.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        REPORT_LIST_HEADER_ACTIONS
      </code>
    </td>
    
    <td>
      In the header actions of the report list.
    </td>
  </tr>
</tbody>
</table>

```php
use Filament\Support\Facades\FilamentView;
use Illuminate\Support\Facades\Blade;
use Padmission\DataLens\Builder\DataLensRenderHook;

FilamentView::registerRenderHook(
    DataLensRenderHook::CREATE_PAGE_START,
    fn (): string => Blade::render('<x-my-report-helper />'),
);
```

When `CREATE_PAGE_START` renders anything for the current user, the New report page shows two tabs: **Describe it** with your content, open by default, and **Build it yourself** with the form and its Create buttons. When it renders nothing, the page shows the form alone. Rename the tabs with the `data-lens::data-lens.create_page.describe` and `create_page.build_yourself` translation keys.

Pass `scopes: ListCustomReports::class` to limit the list hook to that page. A subclass of the list page keeps working with it.

## Report Status Filter and Custom Tables

The report list shows only saved reports by default. A **Report status** filter (Saved reports, Drafts, All reports) switches it to your own drafts. If you call `->filters([...])` inside a `DataLens::configureTableUsing()` callback, that call replaces the Report status filter. Add it back there:

```php
use Filament\Tables\Filters\TernaryFilter;

DataLens::configureTableUsing(function (Table $table) {
    return $table->filters([
        // your filters
        TernaryFilter::make('is_draft')
            ->label(__('data-lens::data-lens.builder.filter.label'))
            ->placeholder(__('data-lens::data-lens.builder.filter.all'))
            ->trueLabel(__('data-lens::data-lens.builder.filter.drafts_only'))
            ->falseLabel(__('data-lens::data-lens.builder.filter.saved_reports'))
            ->searchable(false)
            ->default(false),
    ]);
});
```

## Testing Your Host App

Draft privacy runs against your report model, tenancy and panel, so Data Lens ships a Pest contract for your own test suite. Each check fails with a message that says what to fix.

- **Report model.** `reportModel()` must equal `DataLens::customReportModel()`. Call `DataLens::useCustomReportModel()` in a service provider if it doesn't.
- **Tenancy.** `data-lens.tenant_aware` must be on exactly when `tenantKey()` returns a column, and that column must be the Data Lens tenant key (`data-lens.column_names.tenant_foreign_key`).
- **Draft creation.** `ReportWriter::createDraft` builds your report model, marked as a draft, owned by the creator, with the current tenant when `tenantKey()` is set.
- **Draft privacy.** A colleague opening the creator's draft gets a 404 from the view page. This pins that your resource query doesn't leak drafts. It does not test your policy, because Data Lens refuses drafts to anyone but the creator before your policy runs.
- **Shared report.** A published report shared with the colleague opens. This is the check that exercises your view policy, so the colleague needs view access, not create.

Extend `ReportDraftHost` with two users in the same tenant, then run the contract:

```php
use App\Models\CustomReport;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Testing\ReportDraftContract;
use Padmission\DataLens\Testing\ReportDraftHost;

describe('report drafts', fn () => ReportDraftContract::run(new class extends ReportDraftHost
{
    public function reportModel(): string
    {
        return CustomReport::class;
    }

    public function creator(): Model&Authenticatable
    {
        return User::factory()->create(['tenant_id' => test()->tenant->id]);
    }

    public function colleague(): Model&Authenticatable
    {
        return User::factory()->create(['tenant_id' => test()->tenant->id]);
    }

    public function panelId(): ?string
    {
        return 'app';
    }

    public function tenantKey(): ?string
    {
        return 'tenant_id';
    }

    public function currentTenantId(): mixed
    {
        return test()->tenant->id;
    }
}));
```

Skip `tenantKey()` and `currentTenantId()` on an app without tenancy. Each check boots the panel from `panelId()`, or the default panel when it returns `null`, and opens the view page of that panel's resource for your report model. Override `viewPage()` to return a page class when your resource subclass lives elsewhere. Override `actingAs()` when your access rules read more than the signed-in user, such as a Filament tenant. The contract builds its report on the creator's model, so that model must be available to Data Lens.
