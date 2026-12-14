<?php

namespace App\Providers;

use App\Services\MysqlDumper;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Livewire\Notifications;
use Filament\Support\Assets\Css;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\IconSize;
use Filament\Support\Enums\VerticalAlignment;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\View\Components\ModalComponent;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Illuminate\Support\ServiceProvider;
use Spatie\Backup\Tasks\Backup\DbDumperFactory;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Set default locale for number helper
        Number::useLocale($this->app->getLocale());

        // Format a value in thousands of euros with one decimal, e.g. 49,6 k€ (rounded half up, not ICU's half even)
        Number::macro('kiloEuro', fn(float $value): string => Number::format(round($value / 1000, 1), 1) . ' k€');

        // Filament only saves valid data to models so the models can be unguarded safely
        Model::unguard();

        // Dump databases with PHP for backups, as some hosts don't allow executing mysqldump
        DbDumperFactory::extend('mysql', fn() => new MysqlDumper());
        DbDumperFactory::extend('mariadb', fn() => new MysqlDumper());

        // Allow uploading backup archives up to 100 MB (Livewire's default limit is 12 MB)
        config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:102400']]);

        Action::configureUsing(function (Action $obj): void {
            $obj->iconSize(IconSize::Large);
        });

        // Form
        Select::configureUsing(function (Select $obj): void {
            $obj->native(false);
        });
        DatePicker::configureUsing(function (DatePicker $obj): void {
            $obj->native(false)->locale(config('app.locale'));
        });
        DateTimePicker::configureUsing(function (DateTimePicker $obj): void {
            $obj->native(false)->locale(config('app.locale'));
        });

        // Filter
        TernaryFilter::configureUsing(function (TernaryFilter $obj): void {
            $obj->native(false);
        });
        SelectFilter::configureUsing(function (SelectFilter $obj): void {
            $obj->native(false);
        });

        // Register assets
        FilamentAsset::register([
            Css::make('app-styles', asset('css/app.css')),
        ]);

        // Extend table headers
        TextColumn::macro('abbr', function (?string $abbr = null, bool $asTooltip = false) {
            /** @var TextColumn $this */
            $label = $this->getLabel();
            $abbr = $abbr ?? $label;
            $classes = $this->isSortable() ? 'cursor-pointer' : 'cursor-help';
            $attributes = $asTooltip ? "x-tooltip.raw=\"$abbr\" title=\"\"" : "title=\"$abbr\"";
            return $this->label(new HtmlString("<abbr class=\"$classes\" $attributes>$label</abbr>"));
        });

        // Customize Filament colors
        FilamentColor::register([
            'teal' => Color::Teal,
            'blue' => Color::Blue,
            'purple' => Color::Purple,
            'rose' => Color::Rose,
            'amber' => Color::Amber,
            'indigo' => Color::Indigo,
            'cyan' => Color::Cyan,
            'lime' => Color::Lime,
            'fuchsia' => Color::Fuchsia,
        ]);

        // Customize Filament icons
        FilamentIcon::register([
            // Panel Builder icon aliases
            // 'panels::global-search.field' => 'tabler-', // Global search field
            // 'panels::pages.dashboard.navigation-item' => 'tabler-', // Dashboard navigation item
            // 'panels::pages.tenancy.register-tenant.open-tenant-button' => 'tabler-', // Button to open a tenant from the tenant registration page
            // 'panels::sidebar.collapse-button' => 'tabler-', // Button to collapse the sidebar
            // 'panels::sidebar.expand-button' => 'tabler-', // Button to expand the sidebar
            // 'panels::sidebar.group.collapse-button' => 'tabler-', // Collapse button for a sidebar group
            // 'panels::tenant-menu.toggle-button' => 'tabler-', // Button to toggle the tenant menu
            // 'panels::theme-switcher.light-button' => 'tabler-', // Button to switch to the light theme from the theme switcher
            // 'panels::theme-switcher.dark-button' => 'tabler-', // Button to switch to the dark theme from the theme switcher
            // 'panels::theme-switcher.system-button' => 'tabler-', // Button to switch to the system theme from the theme switcher
            // 'panels::topbar.close-sidebar-button' => 'tabler-', // Button to close the sidebar
            // 'panels::topbar.open-sidebar-button' => 'tabler-', // Button to open the sidebar
            // 'panels::topbar.open-database-notifications-button' => 'tabler-', // Button to open the database notifications modal
            // 'panels::user-menu.profile-item' => 'tabler-', // Profile item in the user menu
            // 'panels::user-menu.logout-button' => 'tabler-', // Button in the user menu to log out
            // 'panels::widgets.account.logout-button' => 'tabler-', // Button in the account widget to log out
            // 'panels::widgets.filament-info.open-documentation-button' => 'tabler-', // Button to open the documentation from the Filament info widget
            // 'panels::widgets.filament-info.open-github-button' => 'tabler-', // Button to open GitHub from the Filament info widget

            // Form Builder icon aliases
            // 'forms:components.checkbox-list.search-field' => 'tabler-', // Search input in a checkbox list
            // 'forms::components.wizard.completed-step' => 'tabler-', // Completed step in a wizard

            // Table Builder icon aliases
            // 'tables::columns.collapse-button' => 'tabler-columns-3',
            'tables::filters.remove-all-button' => 'tabler-x', // Button to remove all filters
            // 'tables::grouping.collapse-button' => 'tabler-', // Button to collapse a group of records
            'tables::header-cell.sort-asc-button' => 'tabler-chevron-up', // Sort button of a column sorted in ascending order
            'tables::header-cell.sort-desc-button' => 'tabler-chevron-down', // Sort button of a column sorted in descending order
            // 'tables::reorder.handle' => 'tabler-', // Handle to grab in order to reorder a record with drag and drop
            'tables::search-field' => 'tabler-search', // Search input

            // Notifications icon aliases
            // 'notifications::database.modal.empty-state' => 'tabler-ban', // Empty state of the database notifications modal
            // 'notifications::notification.close-button' => 'tabler-', // Button to close a notification

            // UI components icon aliases
            // 'badge.delete-button' => 'tabler-', // Button to delete a badge
            'breadcrumbs.separator' => 'tabler-chevron-right', // Separator between breadcrumbs
            'modal.close-button' => 'tabler-x', // Button to close a modal
            'pagination.previous-button' => 'tabler-chevron-left', // Button to go to the previous page
            'pagination.next-button' => 'tabler-chevron-right', // Button to go to the next page
            // 'section.collapse-button' => 'tabler-', // Button to collapse a section
        ]);

        // Notifications
        Notifications::verticalAlignment(VerticalAlignment::End);

        // Modals
        ModalComponent::closedByClickingAway(false);
    }
}
