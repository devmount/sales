<?php

namespace App\Filament\Resources;

use App\Enums\InvoiceStatus;
use App\Enums\PricingUnit;
use App\Filament\Relations\DocumentsRelationManager;
use App\Filament\Relations\PositionsRelationManager;
use App\Filament\Resources\ClientResource;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\ProjectResource;
use App\Models\Invoice;
use App\Models\Project;
use App\Services\ExternalApiService;
use App\Services\InvoiceService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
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
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\IconSize;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Illuminate\View\ComponentAttributeBag;
use Throwable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class InvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;
    protected static string|\BackedEnum|null $navigationIcon = 'tabler-file-stack';
    protected static ?int $navigationSort = 30;

    public static function getNavigationBadge(): ?string
    {
        return Invoice::waiting()->count();
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return Invoice::waiting()->count() > 0 ? 'warning' : 'gray';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        $waitingNet = Invoice::waiting()->with('positions')->get()->reduce(fn($p, $c) => $p + $c->net, 0);
        return __('waitingForPayment', ['net' => Number::currency($waitingNet, 'eur') ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(['lg' => 1, '2xl' => 12]) // Override the page's default of 2 columns from lg on
            ->components([
                Section::make()
                    ->columnSpan(['2xl' => fn(?Invoice $record) => !$record?->project ? 12 : 9])
                    ->schema(self::formFields()),
                Grid::make()
                    ->hidden(fn(?Invoice $record) => !$record?->project)
                    ->columns(['sm' => 2, 'xl' => 3, '2xl' => 1])
                    ->columnSpan(['2xl' => 3])
                    ->schema(fn(?Invoice $record) => [
                        Stat::make('', new HtmlString(
                            '<span style="display: flex; align-items: center; gap: .5rem">'
                            . '<span style="flex-shrink: 0; width: .6em; height: .6em; border-radius: 50%; background: '
                            . e($record->project?->client?->color) . '"></span>'
                            . '<span>' . e($record->project?->client?->short ?: $record->project?->client?->name) . '</span>'
                            . ($record->project?->client?->api_config ? \Filament\Support\generate_icon_html(
                                'tabler-api',
                                attributes: new ComponentAttributeBag(['aria-label' => __('api'), 'style' => 'margin-left: .25rem']),
                                size: IconSize::Large,
                            )->toHtml() : '')
                            . '</span>',
                        ))
                            ->extraAttributes(['x-tooltip.raw' => e(__('editName', ['name' => $record->project?->client?->name]))])
                            ->url(ClientResource::getUrl('edit', ['record' => $record->project?->client])),
                        ProjectResource::progressStat($record->project, __('projectProgress'))
                            ->extraAttributes(['x-tooltip.raw' => e(__('editName', ['name' => $record->project?->title]))])
                            ->url(ProjectResource::getUrl('edit', ['record' => $record->project])),
                        Stat::make(trans_choice('invoice', 1), $record->hours_formatted)
                            ->description(new HtmlString(
                                "$record->positions_formatted<br />$record->net_formatted " . __('net'),
                            )),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // Eager load relations needed for the computed columns
            ->modifyQueryUsing(fn(Builder $query) => $query->with(['positions', 'documents', 'project.client']))
            ->columns([
                ColorColumn::make('project.client.color')
                    ->label(''),
                TextColumn::make('title')
                    ->label(__('title'))
                    ->searchable()
                    ->sortable()
                    ->description(fn(Invoice $record): string => $record->project?->client?->name)
                    ->tooltip(fn(Invoice $record): ?string => $record->description),
                TextColumn::make('price')
                    ->label(__('price'))
                    ->money('eur')
                    ->fontFamily(FontFamily::Mono)
                    ->description(fn(Invoice $record): string => $record->pricing_unit->getLabel()),
                TextColumn::make('net')
                    ->label(__('net'))
                    ->money('eur')
                    ->fontFamily(FontFamily::Mono)
                    ->state(fn(Invoice $record): float => $record->net)
                    ->description(fn(Invoice $record): string => $record->hours . ' ' . trans_choice('hour', $record->hours)),
                TextColumn::make('total')
                    ->label(__('total'))
                    ->money('eur')
                    ->fontFamily(FontFamily::Mono)
                    ->state(fn(Invoice $record): float => $record->final)
                    ->description(fn(Invoice $record): string => Number::currency($record->vat, 'eur') . ' ' . __('vat')),
                TextColumn::make('invoiced_at')
                    ->label(__('invoiceDates'))
                    ->date('j. F Y')
                    ->description(
                        fn(Invoice $record): string => $record->paid_at
                        ? Carbon::parse($record->paid_at)->isoFormat('LL')
                        : '',
                    ),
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
                SelectFilter::make('project')
                    ->label(trans_choice('project', 1))
                    ->relationship('project', 'title'),
                SelectFilter::make('client')
                    ->label(trans_choice('client', 1))
                    ->relationship('project.client', 'name'),
            ])
            ->recordActions([
                Action::make('pdf')
                    ->label('')
                    ->tooltip(__('downloadFiletype', ['type' => 'pdf']))
                    ->icon('tabler-file-type-pdf')
                    ->hidden(fn(Invoice $record) => $record->documents->isEmpty())
                    ->action(function (Invoice $record) {
                        $document = $record->documents()->latest()->firstOrFail();
                        return Storage::disk($document->disk)->download($document->path, $document->filename);
                    }),
                Action::make('xml')
                    ->label('')
                    ->tooltip(__('downloadFiletype', ['type' => 'xml']))
                    ->icon('tabler-file-type-xml')
                    ->hidden(fn(Invoice $record) => $record->documents->whereNotNull('attachment_path')->isEmpty())
                    ->action(function (Invoice $record) {
                        $document = $record->documents()->whereNotNull('attachment_path')->latest()->firstOrFail();
                        return Storage::disk($document->disk)->download($document->attachment_path, $document->attachment_filename);
                    }),
                ActionGroup::make([
                    EditAction::make()->icon('tabler-edit'),
                    ReplicateAction::make()
                        ->icon('tabler-copy')
                        ->beforeFormFilled(function (Invoice $record) {
                            $record->invoiced_at = null;
                            $record->paid_at = null;
                        })
                        ->schema(self::formFields())
                        ->slideOver()
                        ->modalWidth(Width::ExtraLarge),
                    Action::make('generate')
                        ->label(__('generateInvoiceDocument'))
                        ->icon('tabler-file-plus')
                        ->action(function (Invoice $record) {
                            InvoiceService::generateDocuments($record);
                            Notification::make()->title(__('invoiceDocumentGenerated'))->success()->send();
                        }),
                    Action::make('register')
                        ->label(__('registerPositions'))
                        ->icon('tabler-cloud-upload')
                        ->hidden(fn(Invoice $record) => !$record->project?->client?->api_config
                            || $record->positions->whereNull('external_id')->isEmpty())
                        ->requiresConfirmation()
                        ->modalDescription(__('registerPositionsDescription'))
                        ->action(function (Invoice $record) {
                            ['sent' => $sent, 'errors' => $errors] = ExternalApiService::pushInvoice($record);
                            if (!$errors) {
                                Notification::make()->title(__('apiPositionsSent', ['sent' => $sent]))->success()->send();
                                return;
                            }
                            Notification::make()
                                ->title(__('apiPositionsFailed', ['sent' => $sent, 'failed' => count($errors)]))
                                ->body(new HtmlString(collect($errors)->map(fn(string $error) => e($error))->join('<br>')))
                                ->danger()
                                ->persistent()
                                ->send();
                        }),
                    Action::make('send')
                        ->label(__('send'))
                        ->icon('tabler-mail-forward')
                        ->hidden(fn(Invoice $record) => $record->status != InvoiceStatus::RUNNING)
                        ->url(fn(Invoice $record): string => 'mailto:' . $record->project?->client?->email
                            . '?subject=' . rawurlencode(trans_choice('invoice', 1, [], $record->project?->client?->language->value)) . ' ' . $record->current_number
                            . '&body=' . rawurlencode(__('email.template.invoicing.body.url', ['title' => $record->project?->title], $record->project?->client?->language->value))),
                    Action::make('issue')
                        ->label(__('invoiceIssued'))
                        ->icon('tabler-calendar-up')
                        ->hidden(fn(Invoice $record) => $record->status != InvoiceStatus::RUNNING)
                        ->action(function (Invoice $record) {
                            $record->invoiced_at = now();
                            $record->save();
                            Notification::make()->title(__('invoiceDateSet'))->success()->send();
                            return true;
                        }),
                    Action::make('paid')
                        ->label(__('invoicePaid'))
                        ->icon('tabler-calendar-down')
                        ->hidden(fn(Invoice $record) => $record->status != InvoiceStatus::SENT)
                        ->schema([
                            DatePicker::make('paid_at')
                                ->label(__('paidAt'))
                                ->weekStartsOnMonday()
                                ->suffixIcon('tabler-calendar-down')
                                ->default(now())
                                ->required(),
                        ])
                        ->action(function (array $data, Invoice $record) {
                            $record->paid_at = $data['paid_at'];
                            $record->save();
                            Notification::make()->title(__('paidDateSet'))->success()->send();
                            return true;
                        }),
                    Action::make('remind')
                        ->label(__('paymentReminder'))
                        ->icon('tabler-mail-exclamation')
                        ->hidden(fn(Invoice $record) => $record->status != InvoiceStatus::SENT)
                        ->url(fn(Invoice $record): string => 'mailto:' . $record->project?->client?->email
                            . '?subject=' . rawurlencode(__('paymentReminder') . ' ' . trans_choice('invoice', 1, [], $record->project?->client?->language->value)) . ' ' . $record->final_number
                            . '&body=' . rawurlencode(__('email.template.paymentReminder.body.url', ['number' => $record->final_number], $record->project?->client?->language->value))),
                    DeleteAction::make()
                        ->icon('tabler-trash')
                        ->requiresConfirmation()
                        ->modalDescription(__('deleteInvoiceDescription')),
                ])
                ->icon('tabler-dots-vertical'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    // Copy only the invoices themselves without positions and dates, like the replicate row action
                    BulkAction::make('bulkReplicate')
                        ->label(__('filament-actions::replicate.single.label'))
                        ->icon('tabler-copy')
                        ->requiresConfirmation()
                        ->action(function (BulkAction $action, Collection $records) {
                            $records->each(function (Invoice $record) {
                                $replica = $record->replicate();
                                $replica->invoiced_at = null;
                                $replica->paid_at = null;
                                $replica->save();
                            });
                            $action->successNotificationTitle(trans_choice('invoicesDuplicated', $records->count()));
                        })
                        ->deselectRecordsAfterCompletion(),
                    // Generate documents one by one, so a single failing invoice doesn't abort the others
                    BulkAction::make('bulkGenerate')
                        ->label(__('generateInvoiceDocument'))
                        ->icon('tabler-file-plus')
                        ->action(function (BulkAction $action, Collection $records) {
                            $records->each(function (Invoice $record) use ($action) {
                                try {
                                    InvoiceService::generateDocuments($record);
                                } catch (Throwable $e) {
                                    report($e);
                                    $action->reportBulkProcessingFailure(
                                        'generation_failed',
                                        message: fn(int $failureCount) => trans_choice('invoiceDocumentsFailed', $failureCount),
                                    );
                                }
                            });
                            $action->successNotificationTitle(trans_choice('invoiceDocumentsGenerated', $records->count()));
                        })
                        ->failureNotificationTitle(fn(int $successCount) => trans_choice('invoiceDocumentsGenerated', $successCount))
                        ->deselectRecordsAfterCompletion(),
                    // Set the invoice date only for running invoices, like the issue row action, and skip the others
                    BulkAction::make('bulkIssue')
                        ->label(__('invoiceIssued'))
                        ->icon('tabler-calendar-up')
                        ->requiresConfirmation()
                        ->action(function (BulkAction $action, Collection $records) {
                            $records->each(function (Invoice $record) use ($action) {
                                if ($record->status !== InvoiceStatus::RUNNING) {
                                    $action->reportBulkProcessingFailure(
                                        'not_running',
                                        message: fn(int $failureCount) => trans_choice('invoicesSkippedNotRunning', $failureCount),
                                    );
                                    return;
                                }
                                $record->invoiced_at = now();
                                $record->save();
                            });
                            $action->successNotificationTitle(trans_choice('invoicesIssued', $records->count()));
                        })
                        ->failureNotificationTitle(fn(int $successCount) => trans_choice('invoicesIssued', $successCount))
                        ->deselectRecordsAfterCompletion(),
                    // Set the entered payment date only for sent invoices, like the paid row action, and skip the others
                    BulkAction::make('bulkPaid')
                        ->label(__('invoicePaid'))
                        ->icon('tabler-calendar-down')
                        ->schema([
                            DatePicker::make('paid_at')
                                ->label(__('paidAt'))
                                ->weekStartsOnMonday()
                                ->suffixIcon('tabler-calendar-down')
                                ->default(now())
                                ->required(),
                        ])
                        ->action(function (BulkAction $action, Collection $records, array $data) {
                            $records->each(function (Invoice $record) use ($action, $data) {
                                if ($record->status !== InvoiceStatus::SENT) {
                                    $action->reportBulkProcessingFailure(
                                        'not_sent',
                                        message: fn(int $failureCount) => trans_choice('invoicesSkippedNotSent', $failureCount),
                                    );
                                    return;
                                }
                                $record->paid_at = $data['paid_at'];
                                $record->save();
                            });
                            $action->successNotificationTitle(trans_choice('invoicesPaid', $records->count()));
                        })
                        ->failureNotificationTitle(fn(int $successCount) => trans_choice('invoicesPaid', $successCount))
                        ->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make()->icon('tabler-trash')->label(__('filament-actions::delete.single.label')),
                ])
                ->icon('tabler-dots-vertical'),
            ])
            ->emptyStateActions([
                CreateAction::make()
                    ->icon('tabler-plus')
                    ->schema(self::formFields())
                    ->slideOver()
                    ->modalWidth(Width::ExtraLarge),
            ])
            ->emptyStateIcon('tabler-ban')
            ->defaultSort('created_at', 'desc')
            ->lazyLoaded();
    }

    public static function getRelations(): array
    {
        return [
            PositionsRelationManager::class,
            DocumentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInvoices::route('/'),
            'edit' => EditInvoice::route('/{record}/edit'),
        ];
    }

    public static function getNavigationGroup(): ?string
    {
        return __('coreData');
    }

    public static function getNavigationLabel(): string
    {
        return trans_choice('invoice', 2);
    }

    public static function getModelLabel(): string
    {
        return trans_choice('invoice', 1);
    }

    public static function getPluralModelLabel(): string
    {
        return trans_choice('invoice', 2);
    }

    /**
     * Return a list of components containing form fields
     * Columns depend on the container width: 1 column, 2 from @sm on and 4 from @3xl on
     */
    public static function formFields(): array
    {
        $columns = ['@sm' => 2, '@3xl' => 4];
        $fields = [
            Select::make('project_id')
                ->label(trans_choice('project', 1))
                // Eager load the client used in the option labels
                ->relationship('project', 'title', fn(Builder $query) => $query->with('client'))
                ->getOptionLabelFromRecordUsing(fn(Project $record) => "{$record->title} ({$record->client->name})")
                ->searchable()
                ->preload()
                ->suffixIcon('tabler-package')
                ->required()
                ->columnSpan(['@sm' => 2]),
            Toggle::make('transitory')
                ->label(__('transitory'))
                ->inline(false)
                ->extraAttributes(['style' => 'margin-block: .375rem']) // Center vertically with neighbouring inputs
                ->hintIcon('tabler-info-circle', __('invoice.onlyTransitory')),
            Toggle::make('undated')
                ->label(__('undated'))
                ->inline(false)
                ->extraAttributes(['style' => 'margin-block: .375rem']) // Center vertically with neighbouring inputs
                ->hintIcon('tabler-info-circle', __('hidePositionsDate')),
            TextInput::make('title')
                ->label(__('title'))
                ->required()
                ->columnSpan(['@sm' => 2]),
            Textarea::make('description')
                ->label(__('description'))
                ->autosize()
                ->maxLength(65535)
                ->columnSpan(['@sm' => 2]),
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
                ->required(),
            TextInput::make('discount')
                ->label(__('discount'))
                ->numeric()
                ->step(0.01)
                ->minValue(0.01)
                ->suffixIcon('tabler-currency-euro')
                ->helperText(__('priceBeforeTax')),
            TextInput::make('deduction')
                ->label(__('deduction'))
                ->numeric()
                ->step(0.01)
                ->minValue(0.01)
                ->suffixIcon('tabler-currency-euro')
                ->helperText(__('priceAfterTax')),
            Toggle::make('taxable')
                ->label(__('taxable'))
                ->inline(false)
                ->extraAttributes(['style' => 'margin-block: .375rem']) // Center vertically with neighbouring inputs
                ->default(true)
                ->live(),
            TextInput::make('vat_rate')
                ->label(__('vatRate'))
                ->numeric()
                ->step(0.01)
                ->minValue(0.01)
                ->default(0.19)
                ->suffixIcon('tabler-receipt-tax')
                ->hidden(fn(Get $get): bool => ! $get('taxable')),
            DatePicker::make('invoiced_at')
                ->label(__('invoicedAt'))
                ->weekStartsOnMonday()
                ->suffixIcon('tabler-calendar-up'),
            DatePicker::make('paid_at')
                ->label(__('paidAt'))
                ->weekStartsOnMonday()
                ->suffixIcon('tabler-calendar-down'),
        ];

        return [Grid::make()->gridContainer()->columns($columns)->schema($fields)];
    }

}
