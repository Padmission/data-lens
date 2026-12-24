<?php

declare(strict_types=1);

namespace Padmission\DataLens\Widgets\CustomDashboards;

use Filament\CustomDashboardsPlugin\Enums\WidgetThumbnailImage;
use Filament\CustomDashboardsPlugin\Widgets\Concerns\InteractsWithCustomDashboards;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensDashboardWidgetConfiguration;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Support\SchemaColumnInspector;
use Padmission\DataLens\Support\WidgetAuthorization;
use Padmission\DataLens\Widgets\CustomDashboards\Concerns\LoadsDataLensConfiguration;

class DataLensReportTableWidget extends TableWidget
{
    use InteractsWithCustomDashboards;
    use LoadsDataLensConfiguration;

    protected int | string | array $columnSpan = 'full';

    #[Locked]
    public ?int $reportId = null;

    public function mount(): void
    {
        $config = $this->dashboardWidget?->configuration;

        if (! $config instanceof DataLensDashboardWidgetConfiguration) {
            return;
        }

        $this->reportId = $config->custom_report_id;
    }

    public static function getCustomDashboardLabel(): string
    {
        return 'Data Lens Report Table';
    }

    public static function getCustomDashboardDescription(): ?string
    {
        return 'Display the full results table from a Data Lens report';
    }

    public static function getCustomDashboardThumbnailImage(): WidgetThumbnailImage | string
    {
        return WidgetThumbnailImage::Table;
    }

    public static function getCustomDashboardConfigurationModel(): ?string
    {
        return DataLensDashboardWidgetConfiguration::class;
    }

    public static function configureCustomDashboardConfigurationForm(Schema $schema): Schema
    {
        return $schema->schema([
            static::getReportSelectField(requireSummaries: false),
        ]);
    }

    public function getColumnSpan(): int | string | array
    {
        if ($this->dashboardWidget?->column_span) {
            return $this->dashboardWidget->column_span;
        }

        return $this->columnSpan;
    }

    public function table(Table $table): Table
    {
        $report = $this->getReport();

        if (! $report instanceof CustomReport) {
            return $table->records(static fn (): array => []);
        }

        return $table
            ->query(fn (): Builder => $this->buildReportQuery($report))
            ->defaultKeySort(false)
            ->paginationMode(PaginationMode::Simple)
            ->columns(TableColumnBuilder::forDisplay($report))
            ->defaultSort($this->getDefaultSortColumn($report));
    }

    protected function buildReportQuery(CustomReport $report): Builder
    {
        try {
            return app(ReportDataService::class)->buildQuery($report);
        } catch (InvalidReportDefinition $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return $report->newQuery()->whereRaw('1 = 0');
        }
    }

    public function getTableRecordKey(Model | array $record): string
    {
        if (is_array($record)) {
            if (array_key_exists('id', $record) && $record['id'] !== null) {
                return (string) $record['id'];
            }

            return md5(serialize($record));
        }

        $key = $record->getKey();

        if ($key !== null) {
            return (string) $key;
        }

        return md5(serialize($record->getAttributes()));
    }

    protected function getReport(): ?CustomReport
    {
        if ($this->reportId === null) {
            return null;
        }

        $reportModel = DataLens::customReportModel();
        $report = $reportModel::query()->where('is_draft', false)->find($this->reportId);

        return WidgetAuthorization::canViewReport($report) ? $report : null;
    }

    protected function getDefaultSortColumn(CustomReport $report): ?string
    {
        return SchemaColumnInspector::defaultSortColumn(new $report->data_model);
    }

    protected function getTableHeading(): ?string
    {
        return $this->getReport()?->name;
    }
}
