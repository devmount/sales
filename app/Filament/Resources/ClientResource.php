<?php

namespace App\Filament\Resources;

use App\Enums\LanguageCode;
use App\Filament\Relations\InvoicesRelationManager;
use App\Filament\Relations\ProjectsRelationManager;
use App\Filament\Resources\ClientResource\Pages\EditClient;
use App\Filament\Resources\ClientResource\Pages\ListClients;
use App\Mail\ContactClient;
use App\Models\Client;
use App\Models\Setting;
use App\Services\ExternalApiService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ReplicateAction;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Illuminate\Database\Eloquent\Builder;

class ClientResource extends Resource
{
    protected static ?string $model = Client::class;
    protected static string|\BackedEnum|null $navigationIcon = 'tabler-users';
    protected static ?int $navigationSort = 10;

    public static function getNavigationBadge(): ?string
    {
        return static::getModel()::count();
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'gray';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return __('totalNumber');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(10)
            ->components([
                Section::make()
                    ->columnSpan(['lg' => 8])
                    ->schema(self::formFields(12, false)),
                Grid::make()
                    ->hidden(fn(?Client $record) => !$record)
                    ->columns(1)
                    ->columnSpan(['lg' => 2])
                    ->schema(fn(?Client $record) => [
                        Stat::make(
                            ($count = $record?->projects()->count() ?? 0) . ' ' . trans_choice('project', $count),
                            Number::format($years = $record?->years ?? 0) . ' ' . trans_choice('year', $years),
                        )
                            ->description(($count = $record?->invoices()->count() ?? 0) . ' ' . trans_choice('invoice', $count)),
                        Stat::make(__('netRevenue'), new HtmlString(
                            '<span style="font-family: var(--font-family-mono), monospace">'
                            . e(Number::currency($record?->net ?? 0, 'eur')) . '</span>',
                        )),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // Eager load relations needed for the computed columns
            ->modifyQueryUsing(fn(Builder $query) => $query->with('projects.invoices.positions'))
            ->columns([
                ColorColumn::make('color')
                    ->label(''),
                TextColumn::make('name')
                    ->label(__('name'))
                    ->searchable()
                    ->sortable()
                    ->description(fn(Client $record): string => $record->full_address)
                    ->wrap(),
                TextColumn::make('language')
                    ->label(__('language'))
                    ->badge()
                    ->sortable(),
                TextColumn::make('net')
                    ->label(__('net'))
                    ->money('eur')
                    ->fontFamily(FontFamily::Mono)
                    ->state(fn(Client $record): float => $record->net)
                    ->description(fn(Client $record): string => $record->hours . ' ' . trans_choice('hour', $record->hours)),
                TextColumn::make('days_to_pay')
                    ->label(__('payment'))
                    ->abbr(__('averagePaymentDuration'), asTooltip: true)
                    ->numeric(1)
                    ->fontFamily(FontFamily::Mono)
                    ->state(fn(Client $record): float => $record->avg_payment_delay)
                    ->description(trans_choice('day', 2)),
                TextColumn::make('created_at')
                    ->label(__('createdAt'))
                    ->since()
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label(__('updatedAt'))
                    ->datetime('j. F Y, H:i:s')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('language')
                    ->label(__('language'))
                    ->options(LanguageCode::class),
            ])
            ->recordActions(ActionGroup::make([
                EditAction::make()->icon('tabler-edit'),
                Action::make('kontaktieren')
                    ->disabled(fn(Client $record) => !boolval($record->email))
                    ->icon('tabler-mail')
                    ->schema(fn(Client $record) => [
                        TextInput::make('subject')
                            ->label(__('subject'))
                            ->required(),
                        RichEditor::make('content')
                            ->label(__('content'))
                            ->required()
                            ->default(__("email.template.contact.body", [
                                'name' => $record->name,
                                'sender' => Setting::get('name'),
                            ])),
                    ])
                    ->action(function (Client $record, array $data) {
                        Mail::to($record->email)->send(
                            (new ContactClient(body: $data['content']))->subject($data['subject']),
                        );
                    })
                    ->slideOver()
                    ->modalWidth(Width::Large),
                ReplicateAction::make()
                    ->icon('tabler-copy')
                    ->excludeAttributes(['api_config'])
                    ->schema(self::formFields(6, false))
                    ->slideOver()
                    ->modalWidth(Width::Large),
                DeleteAction::make()->icon('tabler-trash')->requiresConfirmation(),
            ]))
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->icon('tabler-trash'),
                ])
                ->icon('tabler-dots-vertical'),
            ])
            ->emptyStateActions([
                CreateAction::make()
                    ->icon('tabler-plus')
                    ->schema(self::formFields(6, false))
                    ->slideOver()
                    ->modalWidth(Width::Large),
            ])
            ->emptyStateIcon('tabler-ban')
            ->defaultSort('created_at', 'desc')
            ->deferLoading();
    }

    public static function getRelations(): array
    {
        return [
            ProjectsRelationManager::class,
            InvoicesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClients::route('/'),
            'edit'  => EditClient::route('/{record}/edit'),
        ];
    }

    public static function getNavigationGroup(): ?string
    {
        return __('coreData');
    }

    public static function getNavigationLabel(): string
    {
        return trans_choice('client', 2);
    }

    public static function getModelLabel(): string
    {
        return trans_choice('client', 1);
    }

    public static function getPluralModelLabel(): string
    {
        return trans_choice('client', 2);
    }

    /**
     * Return a list of components containing form fields
     */
    public static function formFields(int $columns = 12, bool $useSection = true): array
    {
        $half = intval($columns / ($columns > 6 ? 2 : 1));
        $fields = [
            TextInput::make('name')
                ->label(__('name'))
                ->hint(__('client.name.hint'))
                ->hintIcon('tabler-info-circle')
                ->columnSpan($half)
                ->required(),
            TextInput::make('short')
                ->label(__('short'))
                ->columnSpan($half / 2)
                ->suffixIcon('tabler-letter-spacing'),
            ColorPicker::make('color')
                ->label(__('color'))
                ->columnSpan($half / 2)
                ->suffixIcon('tabler-palette'),
            TextInput::make('address')
                ->label(__('address'))
                ->columnSpan($half),
            Select::make('language')
                ->label(__('language'))
                ->columnSpan($half / 2)
                ->suffixIcon('tabler-language')
                ->options(LanguageCode::class)
                ->required(),
            TextInput::make('vat_id')
                ->label(__('vatId'))
                ->suffixIcon('tabler-tax-euro')
                ->columnSpan($half / 2),
            TextInput::make('street')
                ->label(__('street'))
                ->columnSpan($half / 2),
            TextInput::make('zip')
                ->label(__('zip'))
                ->columnSpan($half / 2),
            TextInput::make('city')
                ->label(__('city'))
                ->columnSpan($half / 2),
            TextInput::make('country')
                ->label(__('country'))
                ->columnSpan($half / 2),
            TextInput::make('email')
                ->label(__('email'))
                ->columnSpan($half / 2)
                ->suffixIcon('tabler-mail')
                ->email(),
            TextInput::make('phone')
                ->label(__('phone'))
                ->columnSpan($half / 2)
                ->suffixIcon('tabler-phone')
                ->tel(),
            Toggle::make('has_api')
                ->label(__('clientProvidesAPI'))
                ->live()
                ->dehydrated(false)
                ->inline(false)
                ->extraAttributes(['style' => 'margin-block: .375rem']) // Center vertically with neighbouring inputs
                ->columnSpan($half),
            Section::make(__('api'))
                ->visible(fn(Get $get): bool => (bool) $get('has_api'))
                ->description(__('api.description'))
                ->icon('tabler-api')
                ->collapsible()
                ->collapsed()
                ->columnSpanFull()
                ->columns(4)
                ->schema(self::apiFields()),
        ];

        return $useSection
            ? [Section::make()->columnSpan($columns)->schema($fields)->columns($columns)]
            : [Grid::make()->columns($columns)->schema($fields)];
    }

    /**
     * Return form fields for the external API config, only required if an url is given
     * Stored secrets are never sent to the browser and kept if left blank
     */
    private static function apiFields(): array
    {
        $required = fn(Get $get): bool => filled($get('api_config.url'));
        $authIsNot = fn(string ...$types) => fn(Get $get): bool => !in_array($get('api_config.auth'), $types);
        $stored = fn(?Client $record, string $key): ?string => $record?->api_config[$key] ?? null;

        return [
            TextInput::make('api_config.url')
                ->label(__('url'))
                // Hydrated after the toggle, so it can switch the toggle on if an url is configured
                ->afterStateHydrated(fn(Set $set, ?string $state) => $set('has_api', filled($state)))
                ->url()
                ->startsWith(['https://'])
                ->suffixIcon('tabler-world')
                ->columnSpan(2),
            Select::make('api_config.method')
                ->label(__('method'))
                ->options(['POST' => 'POST', 'PUT' => 'PUT', 'PATCH' => 'PATCH'])
                ->placeholder('POST')
                ->columnSpan(1),
            Select::make('api_config.auth')
                ->label(__('authentication'))
                ->options([
                    'token' => __('api.auth.token'),
                    'basic' => __('api.auth.basic'),
                    'login' => __('api.auth.login'),
                ])
                ->placeholder(__('api.auth.none'))
                ->live()
                ->columnSpan(1),
            TextInput::make('api_config.token')
                ->label(__('token'))
                ->password()
                ->revealable()
                ->formatStateUsing(fn() => null)
                ->dehydrateStateUsing(fn(?string $state, ?Client $record) => $state ?: $stored($record, 'token'))
                ->placeholder(fn(?Client $record) => $stored($record, 'token') ? __('api.secret.keep') : null)
                ->required(fn(Get $get, ?Client $record) => $required($get) && !$stored($record, 'token'))
                ->hidden($authIsNot('token'))
                ->columnSpanFull(),
            TextInput::make('api_config.login_url')
                ->label(__('loginUrl'))
                ->url()
                ->startsWith(['https://'])
                ->required($required)
                ->hidden($authIsNot('login'))
                ->columnSpan(2),
            TextInput::make('api_config.token_field')
                ->label(__('tokenField'))
                ->placeholder('token')
                ->hidden($authIsNot('login'))
                ->columnSpan(2),
            TextInput::make('api_config.username')
                ->label(__('username'))
                ->required($required)
                ->hidden($authIsNot('basic', 'login'))
                ->columnSpan(2),
            TextInput::make('api_config.password')
                ->label(__('password'))
                ->password()
                ->revealable()
                ->formatStateUsing(fn() => null)
                ->dehydrateStateUsing(fn(?string $state, ?Client $record) => $state ?: $stored($record, 'password'))
                ->placeholder(fn(?Client $record) => $stored($record, 'password') ? __('api.secret.keep') : null)
                ->required(fn(Get $get, ?Client $record) => $required($get) && !$stored($record, 'password'))
                ->hidden($authIsNot('basic', 'login'))
                ->columnSpan(2),
            Textarea::make('api_config.body')
                ->label(__('requestBody'))
                ->helperText(__('api.body.hint', [
                    'placeholders' => collect(ExternalApiService::PLACEHOLDERS)->map(fn($p) => '{' . $p . '}')->join(', '),
                ]))
                ->placeholder('{"date": {date}, "hours": {hours}, "comment": {description}}')
                ->autosize()
                ->required($required)
                ->columnSpanFull(),
            TextInput::make('api_config.id_field')
                ->label(__('idField'))
                ->hint(__('api.idField.hint'))
                ->hintIcon('tabler-info-circle')
                ->placeholder('id')
                ->columnSpanFull(),
        ];
    }
}
