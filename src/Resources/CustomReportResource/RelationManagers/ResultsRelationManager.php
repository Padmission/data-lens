<?php

declare(strict_types=1);

namespace Padmission\DataLens\Resources\CustomReportResource\RelationManagers;

use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager as BaseRelationManager;
use Filament\Schemas\Schema as FilamentSchema;
use Filament\Support\Enums\Width;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Jobs\DataLensExportResultsJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Resources\CustomReportResource;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Support\SchemaColumnInspector;
use Padmission\DataLens\Support\Utils;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

use function config;

class ResultsRelationManager extends BaseRelationManager
{
    protected string $view = 'data-lens::resources.results-relation-manager';

    protected $listeners = [
        'refresh' => '$refresh',
    ];

    protected static string $relationship = 'results';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('data-lens::data-lens.results.report_results');
    }

    /**
     * Results are what the report shows, so whoever may view the report may use them. Filament's
     * default requires viewAny on the data model, which a user the report is shared with may lack.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return CustomReportResource::canView($ownerRecord);
    }

    public function form(FilamentSchema $schema): FilamentSchema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        $report = $this->getOwnerRecord();

        return $table
            ->query(fn (): Builder => $this->buildReportQuery($report))
            ->defaultKeySort(false)
            ->paginationMode(PaginationMode::Simple)
            ->headerActions([$this->configureExportAction()])
            ->filters([])
            ->columns(TableColumnBuilder::forDisplay($report))
            ->defaultSort($this->getDefaultSortColumn($report));
    }

    protected function getDefaultSortColumn(CustomReport $report): ?string
    {
        return SchemaColumnInspector::defaultSortColumn(new $report->data_model);
    }

    public function showsExportProgress(): bool
    {
        return $this->shouldQueueExport() && Utils::canExport($this->getOwnerRecord());
    }

    public function getTableRecordKey(Model | array $record): string
    {
        if (is_array($record)) {
            $keyParts = array_filter($record, fn ($v, $k): bool => str_ends_with((string) $k, '_id'), ARRAY_FILTER_USE_BOTH);

            return $keyParts === []
                ? md5(serialize($record))
                : implode('-', $keyParts);
        }

        $key = $record->getKey();

        if ($key !== null) {
            return (string) $key;
        }

        $attributes = $record->getAttributes();
        $keyParts = array_filter($attributes, fn ($k): bool => str_ends_with((string) $k, '_id'), ARRAY_FILTER_USE_KEY);

        return $keyParts === []
            ? md5(serialize($attributes))
            : implode('-', $keyParts);
    }

    protected function buildReportQuery(CustomReport $report): Builder
    {
        try {
            return app(ReportDataService::class)->buildQuery($report);
        } catch (InvalidReportDefinition $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return $this->getOwnerRecord()->newQuery()->whereRaw('1 = 0');
        }
    }

    protected function configureExportAction(): Action
    {
        $exportConfig = $this->getExportConfig();

        if ($this->areExportsDisabled($exportConfig)) {
            return $this->createHiddenExportAction();
        }

        return $this->createExportAction($exportConfig);
    }

    protected function areExportsDisabled(array $exportConfig): bool
    {
        return ! Utils::canExport($this->getOwnerRecord());
    }

    protected function createHiddenExportAction(): Action
    {
        return Action::make('export')->hidden()->authorize(false);
    }

    protected function createExportAction(array $exportConfig): Action
    {
        return Action::make('export')
            ->label(__('data-lens::data-lens.results.export'))
            ->icon('heroicon-o-arrow-down-tray')
            ->authorize(fn (): bool => Utils::canExport($this->getOwnerRecord()))
            ->schema([$this->createFormatSelector($exportConfig)])
            ->modalWidth(Width::Small)
            ->action(fn (array $data): BinaryFileResponse | StreamedResponse | null => $this->handleExport($data['format']));
    }

    protected function createFormatSelector(array $exportConfig): Select
    {
        return Select::make('format')
            ->label(__('data-lens::data-lens.results.export_format'))
            ->options($this->getFormatOptions($exportConfig))
            ->default($this->getDefaultFormat($exportConfig))
            ->required();
    }

    protected function getExportConfig(): array
    {
        return [
            'enabled' => Utils::isExportsEnabled(),
            'formats' => Utils::getExportFormats(),
            'default_format' => Utils::getDefaultExportFormat(),
            'should_queue' => Utils::shouldQueueExports(),
            'chunk_size' => Utils::getExportChunkSize(),
            'use_timestamps_in_filename' => Utils::useTimestampsInFilename(),
        ];
    }

    protected function getFormatOptions(array $exportConfig): array
    {
        $formats = $this->getAvailableFormats($exportConfig);

        return $this->formatOptionsForDisplay($formats);
    }

    protected function getAvailableFormats(array $exportConfig): array
    {
        return $exportConfig['formats'] ?? ['csv', 'xlsx'];
    }

    protected function formatOptionsForDisplay(array $formats): array
    {
        $options = [];

        foreach ($formats as $format) {
            $options[$format] = strtoupper((string) $format);
        }

        return $options;
    }

    protected function getDefaultFormat(array $exportConfig): string
    {
        return $exportConfig['default_format'] ?? 'csv';
    }

    protected function handleExport(string $format): BinaryFileResponse | StreamedResponse | null
    {
        $report = $this->getOwnerRecord();
        $format = strtolower(trim($format));
        $fileName = static::generateExportFileName($report) . '.' . $format;

        if ($this->shouldQueueExport()) {
            try {
                $totalRows = $format === 'xlsx' ? $this->countReportRows($report, $format) : 0;
            } catch (InvalidReportDefinition $exception) {
                Notification::make()->danger()->title($exception->getMessage())->send();

                return null;
            }

            $this->guardAgainstOversizedXlsx($format, $totalRows);

            $this->queueExport($report, $format, $fileName, $totalRows);

            return null;
        }

        return $this->directExport($report, $format, $fileName);
    }

    protected function countReportRows(CustomReport $report, string $format): int
    {
        return DataLens::newCustomReportExport($report, $format)->query()->count();
    }

    protected function guardAgainstOversizedXlsx(string $format, int $totalRows): void
    {
        if (strtolower($format) !== 'xlsx') {
            return;
        }

        $max = min((int) config('data-lens.exports.xlsx_max_rows', 250000), 1_048_575);

        if ($totalRows <= $max) {
            return;
        }

        throw ValidationException::withMessages([
            $this->exportFormatFieldKey() => __('data-lens::data-lens.results.xlsx_too_large', ['max' => $max]),
        ]);
    }

    protected function guardAgainstDuplicateExport(CustomReport $report, string $format): void
    {
        $user = $this->currentUser();

        $exports = fn (): Builder => DataLensExport::query()
            ->where('custom_report_id', $report->getKey())
            ->where('user_type', $user->getMorphClass())
            ->where('user_id', $user->getKey())
            ->where('format', $format);

        DataLensExport::failStale($exports());

        if (! $exports()->whereIn('status', ExportStatus::activeCases())->exists()) {
            return;
        }

        throw ValidationException::withMessages([
            $this->exportFormatFieldKey() => __('data-lens::data-lens.results.export_already_running'),
        ]);
    }

    protected function exportFormatFieldKey(): string
    {
        $statePath = $this->getMountedActionSchema()?->getStatePath();

        return filled($statePath) ? "{$statePath}.format" : 'format';
    }

    protected function currentUser(): Model | Authenticatable
    {
        return auth()->user();
    }

    protected function shouldQueueExport(): bool
    {
        return $this->getQueueSetting();
    }

    protected function getQueueSetting(): bool
    {
        return config('data-lens.exports.should_queue', false);
    }

    protected function queueExport(CustomReport $report, string $format, string $fileName, int $totalRows): void
    {
        $export = $this->createExportRecordLocked($report, $format, $totalRows);

        try {
            $this->dispatchExportJob($report, $format, $fileName, $export);
        } catch (Throwable $exception) {
            $export->update([
                'status' => ExportStatus::Failed,
                'error' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            throw $exception;
        }

        $this->dispatch('data-lens-export-started');
        $this->sendQueuedExportNotification();
    }

    protected function createExportRecordLocked(CustomReport $report, string $format, int $totalRows): DataLensExport
    {
        if (! Cache::store()->getStore() instanceof LockProvider) {
            $this->guardAgainstDuplicateExport($report, $format);

            return $this->createExportRecord($report, $format, $totalRows);
        }

        $lock = Cache::lock($this->exportCreateLockKey($report, $format), 60);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                $this->exportFormatFieldKey() => __('data-lens::data-lens.results.export_already_running'),
            ]);
        }

        try {
            $this->guardAgainstDuplicateExport($report, $format);

            return $this->createExportRecord($report, $format, $totalRows);
        } finally {
            $lock->release();
        }
    }

    protected function exportCreateLockKey(CustomReport $report, string $format): string
    {
        $user = $this->currentUser();
        $userKey = $user instanceof Model
            ? "{$user->getMorphClass()}:{$user->getKey()}"
            : (string) $user->getAuthIdentifier();

        return "data-lens-export-create:{$report->getKey()}:{$userKey}:{$format}";
    }

    protected function createExportRecord(CustomReport $report, string $format, int $totalRows): DataLensExport
    {
        $user = $this->currentUser();

        return DataLensExport::create([
            'custom_report_id' => $report->getKey(),
            'user_type' => $user->getMorphClass(),
            'user_id' => $user->getKey(),
            'tenant_key' => Utils::isTenantEnabled() ? $report->getTenantKey() : null,
            'format' => $format,
            'status' => ExportStatus::Queued,
            'total_rows' => $totalRows,
        ]);
    }

    protected function dispatchExportJob(CustomReport $report, string $format, string $fileName, DataLensExport $export): void
    {
        $user = $this->currentUser();

        DataLensExportResultsJob::dispatch($report, $format, $user, $fileName, $export);
    }

    protected function sendQueuedExportNotification(): void
    {
        Notification::make()
            ->title(__('data-lens::data-lens.results.export_queued'))
            ->body(__('data-lens::data-lens.results.export_queued_message'))
            ->info()
            ->send();
    }

    protected function directExport(CustomReport $report, string $format, string $fileName): ?StreamedResponse
    {
        $format = strtolower(trim($format));
        $export = DataLens::newCustomReportExport($report, $format);

        try {
            $query = $export->query();
            $totalRows = $format === 'xlsx' ? $query->count() : 0;
        } catch (InvalidReportDefinition $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return null;
        }

        $this->guardAgainstOversizedXlsx($format, $totalRows);

        $mimeType = match ($format) {
            'csv' => 'text/csv',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'application/octet-stream',
        };

        return response()->streamDownload(function () use ($export, $format): void {
            $tempPath = sys_get_temp_dir() . '/' . uniqid('export_') . '.' . $format;

            try {
                app(StreamingExportWriter::class)->write($export, $tempPath);
                $this->streamFileInChunks($tempPath);
            } finally {
                if (file_exists($tempPath)) {
                    unlink($tempPath);
                }
            }
        }, $fileName, [
            'Content-Type' => $mimeType,
        ]);
    }

    protected function streamFileInChunks(string $filePath, int $chunkSize = 8192): void
    {
        $handle = fopen($filePath, 'rb');

        if ($handle === false) {
            return;
        }

        try {
            while (! feof($handle)) {
                echo fread($handle, $chunkSize);
                flush();
            }
        } finally {
            fclose($handle);
        }
    }

    protected function sendExportFailureNotification(Exception $e): void
    {
        Notification::make()
            ->title(__('data-lens::data-lens.results.export_failed'))
            ->body(__('data-lens::data-lens.results.export_failed_message'))
            ->danger()
            ->send();
    }

    public static function generateExportFileName(CustomReport | Model $report): string
    {
        $placeholders = static::buildFilenamePlaceholders($report);
        $template = static::getFilenameTemplate();

        return static::replacePlaceholders($template, $placeholders);
    }

    protected static function buildFilenamePlaceholders(CustomReport | Model $report): array
    {
        return [
            '{report_name}' => self::nonEmptyOr(Str::slug((string) $report->name), 'report'),
            '{date}' => now()->format('Y-m-d'),
            '{time}' => now()->format('H-i-s'),
            '{report_id}' => $report->getKey(),
        ];
    }

    protected static function getFilenameTemplate(): string
    {
        return config('data-lens.filename_templates.exports', 'report_{report_name}_{date}');
    }

    protected static function replacePlaceholders(string $template, array $placeholders): string
    {
        $replaced = str_replace(
            array_keys($placeholders),
            array_values($placeholders),
            $template
        );

        $sanitized = self::nonEmptyOr(preg_replace('/[^A-Za-z0-9._-]/', '_', basename($replaced)), 'report');

        return self::nonEmptyOr(ltrim($sanitized, '.'), 'report');
    }

    private static function nonEmptyOr(?string $value, string $default): string
    {
        return $value === null || $value === '' ? $default : $value;
    }

    public function isReadOnly(): bool
    {
        return false;
    }
}
