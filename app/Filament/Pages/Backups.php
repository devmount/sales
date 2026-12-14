<?php

namespace App\Filament\Pages;

use App\Jobs\CreateBackup;
use App\Listeners\AddAppVersionToBackup;
use App\Services\BackupRestoreService;
use Filament\Facades\Filament;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\IconSize;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\View\ComponentAttributeBag;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Spatie\Backup\BackupDestination\Backup;
use Spatie\Backup\Config\MonitoredBackupsConfig;
use Spatie\Backup\Helpers\Format;
use Spatie\Backup\Tasks\Monitor\BackupDestinationStatus;
use Spatie\Backup\Tasks\Monitor\BackupDestinationStatusFactory;
use Throwable;
use ZipArchive;

use function Filament\Support\generate_icon_html;

/**
 * Lists, creates, uploads, downloads, restores and deletes backups of spatie/laravel-backup and shows their health
 */
class Backups extends Page implements HasTable
{
    use InteractsWithTable;

    // Translation keys of the backup types
    private const TYPE_LABELS = [
        'only-db' => 'backupOnlyDb',
        'only-files' => 'backupOnlyFiles',
        'db-and-files' => 'backupDbAndFiles',
    ];

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-database-export';
    protected static ?int $navigationSort = 100;

    private ?BackupDestinationStatus $status = null;

    public static function getNavigationLabel(): string
    {
        return __('backups');
    }

    public function getTitle(): string|Htmlable
    {
        return __('backups');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            // Stat cards like on the edit pages, stacked on small screens
            Grid::make(['default' => 1, 'md' => 3])
                ->schema(fn() => $this->statusStats()),
            Section::make()
                ->schema([
                    TextEntry::make('healthIssues')
                        ->hiddenLabel()
                        ->state(fn() => $this->healthIssues())
                        ->listWithLineBreaks()
                        ->bulleted()
                        ->color('danger'),
                ])
                ->visible(fn() => !empty($this->healthIssues())),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (
                int|string $page,
                int|string $recordsPerPage,
                ?string $sortColumn,
                ?string $sortDirection,
                ?array $filters,
            ): LengthAwarePaginator {
                $disk = $this->status()->backupDestination()->diskName();
                // Newest first by default, as spatie lists them
                $backups = $this->status()->backupDestination()->backups();
                // Filtering opens all archives, unreadable ones are only listed without active filters
                $type = $filters['type']['value'] ?? null;
                $encrypted = $filters['encrypted']['value'] ?? null;
                if (filled($type) || filled($encrypted)) {
                    $backups = $backups->filter(function (Backup $backup) use ($disk, $type, $encrypted): bool {
                        return (blank($type) || self::backupType($disk, $backup->path()) === $type)
                            && (blank($encrypted) || self::isEncrypted($disk, $backup->path()) === ($encrypted === '1'));
                    });
                }
                if ($sortColumn) {
                    $backups = $backups->sortBy(fn(Backup $backup) => match ($sortColumn) {
                        'path' => $backup->path(),
                        'date' => $backup->date()->getTimestamp(),
                        'size' => $backup->sizeInBytes(),
                    }, descending: $sortDirection === 'desc');
                }
                $perPage = $recordsPerPage === 'all' ? max($backups->count(), 1) : (int) $recordsPerPage;
                // Without filters, only archives of the current page are opened to read their content and encryption
                $records = $backups->forPage($page, $perPage)
                    ->mapWithKeys(fn(Backup $backup) => [$backup->path() => [
                        'path' => $backup->path(),
                        'disk' => $disk,
                        'date' => $backup->date(),
                        'size' => Format::humanReadableSize($backup->sizeInBytes()),
                        'type' => self::backupType($disk, $backup->path()),
                        'encrypted' => self::isEncrypted($disk, $backup->path()),
                    ]])
                    ->all();
                return new LengthAwarePaginator($records, $backups->count(), $perPage, $page);
            })
            ->columns([
                TextColumn::make('path')->label(__('path'))->fontFamily(FontFamily::Mono)->sortable(),
                TextColumn::make('disk')->label(__('storage'))->fontFamily(FontFamily::Mono),
                TextColumn::make('date')->label(__('date'))->dateTime('j. F Y, H:i:s')->sortable(),
                // Icons for database and files, grayed out and without tooltip if not contained
                IconColumn::make('type')
                    ->label(__('content'))
                    ->state(fn(array $record) => $record['type'] ? ['db', 'files'] : [])
                    ->icon(fn(string $state) => $state === 'files' ? 'tabler-files' : 'tabler-database')
                    ->color(fn(string $state, array $record) => self::contains($record['type'], $state) ? 'gray' : 'faded')
                    ->tooltip(fn(string $state, array $record) => self::contains($record['type'], $state)
                        ? __(self::TYPE_LABELS[$record['type']])
                        : null)
                    ->placeholder('-'),
                IconColumn::make('encrypted')
                    ->label('')
                    ->icon(fn(?bool $state) => $state ? 'tabler-lock' : 'tabler-lock-open')
                    ->color(fn(?bool $state) => $state ? 'success' : 'gray')
                    ->tooltip(fn(?bool $state) => $state === null ? null : __($state ? 'backupEncrypted' : 'backupUnencrypted')),
                TextColumn::make('size')->label(__('size'))->badge()->sortable(),
            ])
            // Applied in records(), as the table has no query
            ->filters([
                SelectFilter::make('type')
                    ->label(__('content'))
                    ->options(array_map(fn(string $key) => __($key), self::TYPE_LABELS)),
                SelectFilter::make('encrypted')
                    ->label(__('encryption'))
                    ->options(['1' => __('backupEncrypted'), '0' => __('backupUnencrypted')]),
            ])
            // Applied right away without an apply button
            ->deferFilters(false)
            ->recordActions([
                Action::make('download')
                    ->label('')
                    ->tooltip(__('downloadFiletype', ['type' => 'zip']))
                    ->icon('tabler-download')
                    ->action(fn(array $record) => Storage::disk($record['disk'])->download($record['path'])),
                Action::make('restore')
                    ->label('')
                    ->tooltip(__('restoreBackup'))
                    ->icon('tabler-restore')
                    ->color('primary')
                    ->modalHeading(__('restoreBackup'))
                    ->modalDescription(fn(array $record) => __('backupRestoreDescription', [
                        'content' => self::restoredContent($record['path']),
                    ]))
                    ->modalIcon('tabler-restore')
                    ->modalIconColor('warning')
                    ->modalSubmitActionLabel(__('restoreBackup'))
                    // Only enabled once all required toggles are switched on
                    ->modalSubmitAction(fn(Action $action) => $action->disabled(fn(): bool => !$this->canRestore()))
                    ->schema(fn(array $record) => $this->restoreFields($record['path']))
                    ->action(fn(array $record, array $data) => $this->restore($record['path'], $data)),
                Action::make('delete')
                    ->label('')
                    ->tooltip(__('filament-actions::delete.single.label'))
                    ->icon('tabler-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('filament-actions::delete.single.label'))
                    ->modalIcon('tabler-trash')
                    ->action(function (array $record) {
                        Storage::disk($record['disk'])->delete($record['path']);
                        $this->refreshBackups();
                        Notification::make()->title(__('backupDeleted'))->success()->send();
                    }),
            ])
            ->emptyStateHeading(__('noBackups'))
            ->emptyStateIcon('tabler-ban')
            // Queued backups appear without reloading the page
            ->poll('30s');
    }

    protected function getHeaderActions(): array
    {
        return [
            // Uploaded archives are added to the list and restored from there, e.g. for a server migration
            Action::make('upload')
                ->label(__('uploadBackup'))
                ->color('gray')
                ->modalHeading(__('uploadBackup'))
                ->modalWidth(Width::Large)
                ->schema([
                    FileUpload::make('archive')
                        ->hiddenLabel()
                        ->disk('backups')
                        ->directory(config('backup.backup.name'))
                        ->acceptedFileTypes(['application/zip', 'application/x-zip-compressed'])
                        ->maxSize(102400)
                        ->required()
                        // Keep the original name, which contains the backup date, unless it's already taken
                        ->getUploadedFileNameForStorageUsing(fn(TemporaryUploadedFile $file) => Storage::disk('backups')
                            ->exists(config('backup.backup.name') . '/' . $file->getClientOriginalName())
                            ? 'uploaded-' . now()->format('Y-m-d-H-i-s') . '-' . $file->getClientOriginalName()
                            : $file->getClientOriginalName())
                        ->helperText(__('backupUploadLimits', [
                            'upload' => ini_get('upload_max_filesize'),
                            'post' => ini_get('post_max_size'),
                        ])),
                ])
                ->action(function () {
                    $this->refreshBackups();
                    Notification::make()->title(__('backupUploaded'))->success()->send();
                }),
            Action::make('create')
                ->label(__('createBackup'))
                ->modalHeading(__('createBackup'))
                ->modalWidth(Width::Large)
                ->modalSubmitAction(false)
                ->modalCancelAction(false)
                ->schema([
                    // Without a password there is nothing to choose, backups are unencrypted anyway
                    Toggle::make('encrypt')
                        ->label(__('backupEncrypt'))
                        ->default(true)
                        ->visible(fn() => filled(config('backup.backup.password'))),
                ])
                ->modalFooterActions(fn(Action $action) => [
                    $action->makeModalSubmitAction('onlyDb', ['type' => 'only-db'])->label(__('backupOnlyDb')),
                    $action->makeModalSubmitAction('onlyFiles', ['type' => 'only-files'])->label(__('backupOnlyFiles')),
                    $action->makeModalSubmitAction('dbAndFiles', ['type' => 'db-and-files'])
                        ->label(__('backupDbAndFiles'))
                        ->color('primary'),
                ])
                ->action(fn(array $arguments, array $data) => $this->create(
                    $arguments['type'] ?? 'db-and-files',
                    $data['encrypt'] ?? true,
                )),
        ];
    }

    /**
     * Queue a backup of the given type, optionally without encryption
     */
    public function create(string $type, bool $encrypt = true): void
    {
        // With the sync queue the backup runs right away, so failures have to be caught here
        try {
            CreateBackup::dispatch(
                onlyDb: $type === 'only-db',
                onlyFiles: $type === 'only-files',
                encrypt: $encrypt,
            );
        } catch (Throwable $e) {
            report($e);
            Notification::make()->title(__('backupFailed'))->danger()->send();
            return;
        }
        $this->refreshBackups();
        Notification::make()
            ->title(config('queue.default') === 'sync' ? __('backupCreated') : __('backupQueued'))
            ->success()
            ->send();
    }

    /**
     * Form fields to restore a backup: optional password (not for unencrypted archives), confirmation and accepting a
     * newer version
     */
    private function restoreFields(string $path): array
    {
        $isFromNewerVersion = rescue(fn() => BackupRestoreService::isFromNewerVersion($path), false, report: false);

        return [
            TextInput::make('password')
                ->label(__('password'))
                ->password()
                ->revealable()
                ->helperText(__('backupRestorePasswordHint'))
                ->visible(self::isEncrypted('backups', $path) !== false),
            Toggle::make('confirmRestore')
                ->label(__('backupRestoreConfirm', ['content' => self::restoredContent($path)]))
                ->live()
                ->accepted(),
            Toggle::make('acceptRisks')
                ->label(__('backupRestoreAcceptRisks'))
                ->helperText(fn() => $isFromNewerVersion ? __('backupRestoreVersionNewer', [
                    'backup' => BackupRestoreService::archiveVersion($path),
                    'app' => config('app.version'),
                ]) : null)
                ->live()
                ->accepted()
                ->visible($isFromNewerVersion),
        ];
    }

    /**
     * Translated description of what restoring a backup replaces, everything if the archive is unreadable
     */
    private static function restoredContent(string $path): string
    {
        return __(match (self::backupType('backups', $path)) {
            'only-db' => 'backupRestoreContentDb',
            'only-files' => 'backupRestoreContentFiles',
            default => 'backupRestoreContentDbAndFiles',
        });
    }

    /**
     * Whether the restore form currently has all required toggles switched on
     */
    private function canRestore(): bool
    {
        $action = $this->getMountedAction();
        $data = $action?->getRawData() ?? [];
        $path = $action?->getRecord()['path'] ?? null;
        $isFromNewerVersion = $path
            && rescue(fn() => BackupRestoreService::isFromNewerVersion($path), false, report: false);
        return ($data['confirmRestore'] ?? false) && (!$isFromNewerVersion || ($data['acceptRisks'] ?? false));
    }

    /**
     * Restore a backup and log out if the current user doesn't exist in the restored database
     */
    private function restore(string $path, array $data): void
    {
        try {
            $safetyBackup = BackupRestoreService::restore($path, $data['password'] ?? null, $data['acceptRisks'] ?? false);
        } catch (Throwable $e) {
            report($e);
            Notification::make()->title($e->getMessage())->danger()->persistent()->send();
            return;
        }
        $this->refreshBackups();
        Notification::make()->title(__('backupRestored', ['backup' => $safetyBackup]))->success()->persistent()->send();

        if (!auth()->user()?->fresh()) {
            Filament::auth()->logout();
            session()->invalidate();
            $this->redirect(Filament::getLoginUrl());
        }
    }

    /**
     * Stat cards with health and count, newest backup and used storage of the backup destination
     */
    private function statusStats(): array
    {
        $destination = $this->status()->backupDestination();
        $issues = count($this->healthIssues());
        $newest = $destination->newestBackup()?->date();
        $mono = fn(string $text) => new HtmlString(
            '<span style="font-family: var(--font-family-mono), monospace">' . e($text) . '</span>',
        );

        return [
            Stat::make(
                __('status') . ': ' . ($issues ? trans_choice('backupIssues', $issues) : __('healthy')),
                generate_icon_html(
                    $issues ? 'tabler-alert-triangle' : 'tabler-circle-check',
                    // Same height as the values of the other cards (text-3xl line height)
                    attributes: new ComponentAttributeBag([
                        'style' => 'color: var(--' . ($issues ? 'danger' : 'success') . '-500); width: 2.25rem; height: 2.25rem',
                    ]),
                    size: IconSize::ExtraLarge,
                ),
            )
                ->description(__('backupCount') . ': ' . $destination->backups()->count()),
            Stat::make(__('newestBackup'), $newest?->diffForHumans() ?? __('noBackups'))
                ->description($newest?->isoFormat('LLL')),
            Stat::make(__('usedStorage'), $mono(Format::humanReadableSize($destination->usedStorage())))
                ->description($destination->backupName() . ' · ' . $destination->diskName()),
        ];
    }

    /**
     * Forget the backups loaded in this request, so created or deleted backups are shown right away
     */
    private function refreshBackups(): void
    {
        $this->status = null;
        // Filament keeps array records for the whole request, as there's no query to run again
        $this->cachedTableRecords = null;
    }

    /**
     * Status of the backup destination with the health checks configured in config/backup.php, loaded once per request
     */
    public function status(): BackupDestinationStatus
    {
        return $this->status ??= BackupDestinationStatusFactory::createForMonitorConfig(
            MonitoredBackupsConfig::fromArray(config('backup.monitor_backups')),
        )->first();
    }

    /**
     * Reasons why backups are unhealthy: failed spatie health checks or a missing password
     */
    public function healthIssues(): array
    {
        $status = $this->status();
        $issues = $status->isHealthy()
            ? []
            : $status->getHealthCheckFailures()->map(fn($failure) => $failure->exception()->getMessage())->all();
        if (blank(config('backup.backup.password'))) {
            $issues[] = __('backupPasswordMissing');
        }
        return $issues;
    }

    /**
     * Content type of a backup archive derived from its entries (names are readable even if encrypted), null if unreadable
     */
    public static function backupType(string $disk, string $path): ?string
    {
        $zip = new ZipArchive();
        if ($zip->open(Storage::disk($disk)->path($path), ZipArchive::RDONLY) !== true) {
            return null;
        }
        $hasDb = false;
        $hasFiles = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_starts_with($name, 'db-dumps/')) {
                $hasDb = true;
            } elseif ($name !== AddAppVersionToBackup::FILENAME) {
                $hasFiles = true;
            }
        }
        $zip->close();
        return match (true) {
            $hasDb && $hasFiles => 'db-and-files',
            $hasDb => 'only-db',
            $hasFiles => 'only-files',
            default => null,
        };
    }

    /**
     * Whether a backup of the given type contains the given part (db or files)
     */
    private static function contains(?string $type, string $part): bool
    {
        return $type === 'db-and-files' || $type === "only-$part";
    }

    /**
     * Whether the entries of a backup archive are encrypted (readable without password), null if unreadable or empty
     */
    public static function isEncrypted(string $disk, string $path): ?bool
    {
        $zip = new ZipArchive();
        if ($zip->open(Storage::disk($disk)->path($path), ZipArchive::RDONLY) !== true) {
            return null;
        }
        $encrypted = null;
        for ($i = 0; $i < $zip->numFiles && $encrypted === null; $i++) {
            $stat = $zip->statIndex($i);
            // The version file is never encrypted and directories have no content to encrypt
            if ($stat['name'] !== AddAppVersionToBackup::FILENAME && !str_ends_with($stat['name'], '/')) {
                $encrypted = $stat['encryption_method'] !== ZipArchive::EM_NONE;
            }
        }
        $zip->close();
        return $encrypted;
    }
}
