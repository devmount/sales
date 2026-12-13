<?php

namespace Tests\Feature;

use App\Enums\ExpenseCategory;
use App\Enums\PricingUnit;
use App\Filament\Relations\EstimatesRelationManager;
use App\Filament\Relations\InvoicesRelationManager;
use App\Filament\Relations\PositionsRelationManager;
use App\Filament\Relations\ProjectsRelationManager;
use App\Filament\Resources\ClientResource\Pages\EditClient;
use App\Filament\Resources\ClientResource\Pages\ListClients;
use App\Filament\Resources\ExpenseResource\Pages\ListExpenses;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\PositionResource\Widgets\RecentPositionsChart;
use App\Filament\Resources\ProjectResource\Pages\EditProject;
use App\Filament\Resources\ProjectResource\Pages\ListProjects;
use App\Filament\Resources\ProjectResource\Widgets\CurrentProjects;
use App\Filament\Widgets;
use App\Models\Client;
use App\Models\Estimate;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Position;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Ensures that the number of database queries doesn't grow with the number of records (no N+1 queries).
 */
class QueryCountTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Create clients with an active project, each with a paid and an active invoice holding some positions
     */
    private function seedRecords(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $project = Project::factory()->for(Client::factory())->create([
                'start_at' => now()->subMonths(2),
                'due_at' => now()->addMonths(2),
                'aborted' => false,
            ]);
            foreach ([now()->subDays(5), null] as $paidAt) {
                $invoice = Invoice::factory()->for($project)->create([
                    'pricing_unit' => PricingUnit::Hour,
                    'transitory' => false,
                    'invoiced_at' => $paidAt,
                    'paid_at' => $paidAt,
                ]);
                foreach ([3, 10, 20] as $daysAgo) {
                    Position::factory()->for($invoice)->create([
                        'started_at' => now()->subDays($daysAgo)->setTime(9, 0),
                        'finished_at' => now()->subDays($daysAgo)->setTime(12, 0),
                    ]);
                }
            }
            Expense::factory()->create([
                'expended_at' => now()->subDays(5),
                'category' => ExpenseCategory::MinorAssets,
            ]);
        }
    }

    /**
     * Add a project with a waiting invoice to the client, and a waiting invoice, an estimate and positions to the
     * given project and invoice, so every record-bound component gets more related records to render
     */
    private function seedRelatedRecords(Client $client, Project $project, Invoice $invoice, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            foreach ([$project, Project::factory()->for($client)->create()] as $p) {
                $waiting = Invoice::factory()->for($p)->create([
                    'pricing_unit' => PricingUnit::Hour,
                    'transitory' => false,
                    'invoiced_at' => now()->subDays(10),
                    'paid_at' => null,
                ]);
                Position::factory()->for($waiting)->count(2)->create();
            }
            Position::factory()->for($invoice)->create();
            Estimate::factory()->for($project)->create();
        }
    }

    private function countQueries(string $component, bool $lazyLoadedTable, array $params = []): int
    {
        DB::flushQueryLog();
        $test = Livewire::test($component, $params);
        if ($lazyLoadedTable) {
            $test->call('loadTable');
        }
        $test->assertSuccessful();
        return count(DB::getQueryLog());
    }

    public static function components(): array
    {
        return [
            'StatsOverview' => [Widgets\StatsOverview::class],
            'EventMatrix' => [Widgets\EventMatrix::class],
            'CurrentProjects' => [CurrentProjects::class],
            'RevenueExpensesChart' => [Widgets\RevenueExpensesChart::class],
            'MonthlyIncomeChart' => [Widgets\MonthlyIncomeChart::class],
            'HourlyRateChart' => [Widgets\HourlyRateChart::class],
            'ClientRevenueDistributionChart' => [Widgets\ClientRevenueDistributionChart::class],
            'ClientRevenueChart' => [Widgets\ClientRevenueChart::class],
            'ClientHoursChart' => [Widgets\ClientHoursChart::class],
            'SumProductiveHoursChart' => [Widgets\SumProductiveHoursChart::class],
            'WeeklyHoursChart' => [Widgets\WeeklyHoursChart::class],
            'OfftimeChart' => [Widgets\OfftimeChart::class],
            'RecentPositionsChart' => [RecentPositionsChart::class],
            'TaxOverview' => [Widgets\TaxOverview::class],
            'TaxReturnFormInput' => [Widgets\TaxReturnFormInput::class],
            'MinorAssetsList' => [Widgets\MinorAssetsList::class],
            'ListInvoices' => [ListInvoices::class, true],
            'ListClients' => [ListClients::class, true],
            'ListProjects' => [ListProjects::class, true],
            'ListExpenses' => [ListExpenses::class, true],
        ];
    }

    #[Test]
    #[DataProvider('components')]
    public function it_does_not_scale_queries_with_number_of_records(string $component, bool $lazyLoadedTable = false): void
    {
        $this->actingAs(User::factory()->create());
        DB::enableQueryLog();

        $this->seedRecords(2);
        $before = $this->countQueries($component, $lazyLoadedTable);

        $this->seedRecords(3);
        $after = $this->countQueries($component, $lazyLoadedTable);

        $this->assertSame($before, $after, "$component query count grew from $before to $after");
    }

    public static function recordComponents(): array
    {
        return [
            'EditClient' => ['client', EditClient::class],
            'EditProject' => ['project', EditProject::class],
            'EditInvoice' => ['invoice', EditInvoice::class],
            'ProjectsRelationManager' => ['client', ProjectsRelationManager::class, EditClient::class],
            'InvoicesRelationManager (client)' => ['client', InvoicesRelationManager::class, EditClient::class],
            'InvoicesRelationManager (project)' => ['project', InvoicesRelationManager::class, EditProject::class],
            'EstimatesRelationManager' => ['project', EstimatesRelationManager::class, EditProject::class],
            'PositionsRelationManager' => ['invoice', PositionsRelationManager::class, EditInvoice::class],
        ];
    }

    #[Test]
    #[DataProvider('recordComponents')]
    public function it_does_not_scale_queries_with_number_of_related_records(
        string $owner,
        string $component,
        ?string $pageClass = null,
    ): void {
        $this->actingAs(User::factory()->create());
        DB::enableQueryLog();
        $client = Client::factory()->create();
        $project = Project::factory()->for($client)->create();
        $invoice = Invoice::factory()->for($project)->create();
        $record = compact('client', 'project', 'invoice')[$owner];
        // Relation managers get the owner record, edit pages its key; fresh() avoids reusing loaded relations
        $params = fn() => $pageClass
            ? ['ownerRecord' => $record->fresh(), 'pageClass' => $pageClass]
            : ['record' => $record->getKey()];

        $this->seedRelatedRecords($client, $project, $invoice, 2);
        $before = $this->countQueries($component, (bool) $pageClass, $params());

        $this->seedRelatedRecords($client, $project, $invoice, 3);
        $after = $this->countQueries($component, (bool) $pageClass, $params());

        $this->assertSame($before, $after, "$component query count grew from $before to $after");
    }

    #[Test]
    public function it_does_not_scale_navigation_badge_queries_with_number_of_waiting_invoices(): void
    {
        $this->actingAs(User::factory()->create());
        DB::enableQueryLog();
        $client = Client::factory()->create();
        $project = Project::factory()->for($client)->create();
        $invoice = Invoice::factory()->for($project)->create();
        $countQueries = function (): int {
            DB::flushQueryLog();
            InvoiceResource::getNavigationBadge();
            InvoiceResource::getNavigationBadgeColor();
            InvoiceResource::getNavigationBadgeTooltip();
            return count(DB::getQueryLog());
        };

        $this->seedRelatedRecords($client, $project, $invoice, 2);
        $before = $countQueries();

        $this->seedRelatedRecords($client, $project, $invoice, 3);
        $after = $countQueries();

        $this->assertSame($before, $after, "Navigation badge query count grew from $before to $after");
    }
}
