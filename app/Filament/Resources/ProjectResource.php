<?php

namespace App\Filament\Resources;

use App\Enums\PricingUnit;
use App\Filament\Relations\DocumentsRelationManager;
use App\Filament\Relations\EstimatesRelationManager;
use App\Filament\Relations\InvoicesRelationManager;
use App\Filament\Resources\ProjectResource\Pages\EditProject;
use App\Filament\Resources\ProjectResource\Pages\ListProjects;
use App\Models\Client;
use App\Models\Project;
use App\Services\ProjectService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ReplicateAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Illuminate\Database\Eloquent\Builder;

class ProjectResource extends Resource
{
    protected static ?string $model = Project::class;
    protected static string|\BackedEnum|null $navigationIcon = 'tabler-package';
    protected static ?int $navigationSort = 20;

    public static function getNavigationBadge(): ?string
    {
        return static::getModel()::active()->count();
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return __('active');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(['lg' => 1, '2xl' => 12]) // Override the page's default of 2 columns from lg on
            ->components([
                Section::make()
                    ->columnSpan(['2xl' => 9])
                    ->schema(self::formFields(false)),
                Grid::make()
                    ->hidden(fn(?Project $record) => !$record)
                    ->columns(['sm' => 2, '2xl' => 1])
                    ->columnSpan(['2xl' => 3])
                    ->schema(fn(?Project $record) => [
                        self::progressStat($record),
                        Stat::make(__('netRevenue'), new HtmlString(
                            '<span style="font-family: var(--font-family-mono), monospace">'
                            . e(Number::currency($record?->net ?? 0, 'eur')) . '</span>',
                        ))
                            // Compare with the quoted amount, omitted if nothing was estimated
                            ->description($record?->estimated_net > 0
                                ? __('ofEstimated', ['amount' => Number::currency($record->estimated_net, 'eur')])
                                : null),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // Eager load relations needed for the computed columns
            ->modifyQueryUsing(fn(Builder $query) => $query->with(['invoices.positions', 'documents']))
            ->columns([
                ColorColumn::make('client.color')
                    ->label(''),
                TextColumn::make('title')
                    ->label(__('title'))
                    ->searchable()
                    ->sortable()
                    ->description(fn(Project $record): string => $record->client?->name)
                    ->tooltip(fn(Project $record): ?string => $record->description),
                TextColumn::make('date_range')
                    ->label(__('dateRange'))
                    ->state(
                        fn(Project $record): string => Carbon::parse($record->start_at)
                        ->longAbsoluteDiffForHumans(Carbon::parse($record->due_at), 2),
                    )
                    ->description(
                        fn(Project $record): string => Carbon::parse($record->start_at)
                        ->isoFormat('ll') . ' - ' . ($record->due_at ? Carbon::parse($record->due_at)->isoFormat('ll') : '∞'),
                    ),
                TextColumn::make('scope')
                    ->label(__('scope'))
                    ->state(fn(Project $record): string => $record->scope_with_label)
                    ->description(fn(Project $record): string => $record->price_per_unit),
                TextColumn::make('progress')
                    ->label(__('progress'))
                    ->state(fn(Project $record): string => $record->hours_with_label)
                    ->description(fn(Project $record): string => $record->progress_percent),
                TextColumn::make('created_at')
                    ->label(__('createdAt'))
                    ->datetime('j. F Y, H:i:s')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label(__('updatedAt'))
                    ->datetime('j. F Y, H:i:s')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('client')
                    ->label(trans_choice('client', 1))
                    ->relationship('client', 'name'),
            ])
            ->recordActions([
                Action::make('pdf')
                    ->label('')
                    ->tooltip(__('downloadFiletype', ['type' => 'pdf']))
                    ->icon('tabler-file-type-pdf')
                    ->hidden(fn(Project $record) => $record->documents->isEmpty())
                    ->action(function (Project $record) {
                        $document = $record->documents()->latest()->firstOrFail();
                        return Storage::disk($document->disk)->download($document->path, $document->filename);
                    }),
                ActionGroup::make([
                    EditAction::make()->icon('tabler-edit'),
                    ReplicateAction::make()
                        ->icon('tabler-copy')
                        ->beforeFormFilled(function (Project $record) {
                            $year = Carbon::parse($record->due_at)->year + 1;
                            $record->start_at = Carbon::create($year)->format('Y-m-d');
                            $record->due_at = Carbon::create($year, 12, 31)->format('Y-m-d');
                        })
                        ->schema(self::formFields(false))
                        ->slideOver()
                        ->modalWidth(Width::Large),
                    Action::make('generate')
                        ->label(__('generateQuote'))
                        ->icon('tabler-file-plus')
                        ->action(function (Project $record) {
                            ProjectService::generateDocument($record);
                            Notification::make()->title(__('quoteGenerated'))->success()->send();
                        }),
                    DeleteAction::make()
                        ->icon('tabler-trash')
                        ->requiresConfirmation()
                        ->modalDescription(__('deleteProjectDescription')),
                ])
                ->icon('tabler-dots-vertical'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->icon('tabler-trash'),
                ])
                ->icon('tabler-dots-vertical'),
            ])
            ->emptyStateActions([
                CreateAction::make()
                    ->icon('tabler-plus')
                    ->schema(self::formFields(false))
                    ->slideOver()
                    ->modalWidth(Width::Large),
            ])
            ->emptyStateIcon('tabler-ban')
            ->defaultSort('due_at', 'desc')
            ->deferLoading();
    }

    public static function getRelations(): array
    {
        return [
            EstimatesRelationManager::class,
            InvoicesRelationManager::class,
            DocumentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProjects::route('/'),
            'edit' => EditProject::route('/{record}/edit'),
        ];
    }

    public static function getNavigationGroup(): ?string
    {
        return __('coreData');
    }

    public static function getNavigationLabel(): string
    {
        return trans_choice('project', 2);
    }

    public static function getModelLabel(): string
    {
        return trans_choice('project', 1);
    }

    public static function getPluralModelLabel(): string
    {
        return trans_choice('project', 2);
    }

    /**
     * Return a stat with the project progress and worked hours over scope
     * Always shows one decimal, as opposed to the project's progress_percent attribute
     */
    public static function progressStat(?Project $project, ?string $label = null): Stat
    {
        return Stat::make($label ?? __('progress'), new HtmlString(
            '<span style="font-family: var(--font-family-mono), monospace">'
            . e($project?->scope > 0 ? Number::format($project->progress, 1) . ' %' : __('n/a')) . '</span>',
        ))
            ->description(Number::format($project?->hours ?? 0, 1) . ' / ' . $project?->scope_with_label);
    }

    /**
     * Return a list of components containing form fields
     * Columns depend on the container width: 1 column, 2 from @sm on and 4 from @3xl on
     */
    public static function formFields(bool $useSection = true): array
    {
        $columns = ['@sm' => 2, '@3xl' => 4];
        $fields = [
            Select::make('client_id')
                ->label(trans_choice('client', 1))
                ->relationship('client', 'name')
                ->searchable()
                ->preload()
                ->suffixIcon('tabler-users')
                ->columnSpan(['@sm' => 2])
                ->live()
                ->required(),
            DatePicker::make('start_at')
                ->label(__('startAt'))
                ->weekStartsOnMonday()
                ->suffixIcon('tabler-calendar-plus')
                ->required(),
            DatePicker::make('due_at')
                ->label(__('dueAt'))
                ->weekStartsOnMonday()
                ->suffixIcon('tabler-calendar-check'),
            TextInput::make('title')
                ->label(__('title'))
                ->columnSpan(['@sm' => 2])
                ->required(),
            Textarea::make('description')
                ->label(__('description'))
                ->autosize()
                ->maxLength(65535)
                ->columnSpan(['@sm' => 2]),
            TextInput::make('scope')
                ->label(__('scope'))
                ->numeric()
                ->step(0.1)
                ->minValue(0.1)
                ->suffix('h')
                ->suffixIcon('tabler-clock-exclamation')
                ->required(),
            TextInput::make('price')
                ->label(__('price'))
                ->numeric()
                ->step(0.01)
                ->minValue(0.01)
                ->suffixIcon('tabler-currency-euro')
                ->required(),
            Select::make('pricing_unit')
                ->label(__('pricingUnit'))
                ->options(PricingUnit::class)
                ->suffixIcon('tabler-clock-2')
                ->placeholder('')
                ->required(),
            Toggle::make('aborted')
                ->label(__('aborted'))
                ->inline(false)
                ->extraAttributes(['style' => 'margin-block: .375rem']), // Center vertically with neighbouring inputs
            TextInput::make('api_reference')
                ->label(__('apiReference'))
                ->helperText(__('apiReference.hint'))
                ->suffixIcon('tabler-api')
                ->hidden(fn(Get $get): bool => !Client::find($get('client_id'))?->api_config)
                ->columnSpan(['@sm' => 2]),
        ];

        return $useSection
            ? [Section::make()->columnSpanFull()->gridContainer()->schema($fields)->columns($columns)]
            : [Grid::make()->gridContainer()->columns($columns)->schema($fields)];
    }

}
