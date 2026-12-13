<?php

namespace Tests\Feature;

use App\Enums\PricingUnit;
use App\Filament\Resources\ClientResource;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\ProjectResource;
use App\Models\Client;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Position;
use App\Models\Project;
use App\Models\Setting;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class InvoiceResourceTest extends TestCase
{
    use RefreshDatabase;

    private string $logoPath;
    private string $signaturePath;

    #[Test]
    public function it_redirects_guests_away_from_the_invoice_list(): void
    {
        $this->get(InvoiceResource::getUrl('index'))->assertRedirect();
    }

    #[Test]
    public function it_renders_the_invoice_list_page_for_authenticated_users(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ListInvoices::class)->assertSuccessful();
    }

    #[Test]
    public function it_lists_invoices_in_the_table(): void
    {
        $this->actingAs(User::factory()->create());
        $invoices = Invoice::factory()->count(3)->create();

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->loadTable()
            ->assertCanSeeTableRecords($invoices);
    }

    #[Test]
    public function it_creates_an_invoice(): void
    {
        $this->actingAs(User::factory()->create());
        $project = Project::factory()->create();

        $data = [
            'project_id' => $project->getKey(),
            'title' => 'New invoice',
            'description' => 'Some work',
            'price' => 500,
            'pricing_unit' => PricingUnit::Project->value,
            'taxable' => true,
            'vat_rate' => 0.19,
        ];

        Livewire::test(ListInvoices::class)
            ->callAction(CreateAction::class, data: $data)
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('invoices', [
            'project_id' => $project->getKey(),
            'title' => 'New invoice',
            'price' => 500,
        ]);
    }

    #[Test]
    public function it_requires_a_project_title_price_and_pricing_unit_when_creating_an_invoice(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ListInvoices::class)
            ->callAction(CreateAction::class, data: [
                'project_id' => '',
                'title' => '',
                'price' => '',
                'pricing_unit' => '',
            ])
            ->assertHasFormErrors([
                'project_id' => 'required',
                'title' => 'required',
                'price' => 'required',
                'pricing_unit' => 'required',
            ]);

        $this->assertDatabaseCount('invoices', 0);
    }

    #[Test]
    public function it_updates_an_invoice(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create(['title' => 'Old title']);

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->fillForm(['title' => 'New title'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('New title', $invoice->refresh()->title);
    }

    #[Test]
    public function it_requires_a_title_when_updating_an_invoice(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->fillForm(['title' => ''])
            ->call('save')
            ->assertHasFormErrors(['title' => 'required']);
    }

    #[Test]
    public function it_warns_about_related_records_when_deleting_invoice_from_the_edit_page(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->mountAction(DeleteAction::class)
            ->assertMountedActionModalSee(__('deleteInvoiceDescription'));
    }

    #[Test]
    public function it_warns_about_related_records_when_deleting_invoice_from_the_table(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->mountAction(TestAction::make(DeleteAction::class)->table($invoice))
            ->assertMountedActionModalSee(__('deleteInvoiceDescription'));
    }

    #[Test]
    public function it_deletes_an_invoice_from_the_edit_page(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->callAction(DeleteAction::class);

        $this->assertModelMissing($invoice);
    }

    #[Test]
    public function it_deletes_an_invoice_from_the_table(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->callAction(TestAction::make(DeleteAction::class)->table($invoice));

        $this->assertModelMissing($invoice);
    }

    #[Test]
    public function it_disables_pdf_and_xml_downloads_on_the_edit_page_until_matching_documents_exist(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->assertActionDisabled('pdf')
            ->assertActionDisabled('xml');

        Document::factory()->for($invoice, 'documentable')->create(['filename' => 'invoice.pdf', 'attachment_path' => null]);

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->assertActionEnabled('pdf')
            ->assertActionDisabled('xml');

        Document::factory()->for($invoice, 'documentable')->create([
            'filename' => 'invoice.pdf',
            'attachment_path' => 'documents/invoice.xml',
            'attachment_filename' => 'invoice.xml',
        ]);

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->assertActionEnabled('pdf')
            ->assertActionEnabled('xml');
    }

    #[Test]
    public function it_hides_pdf_and_xml_downloads_in_the_table_until_matching_documents_exist(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->assertTableActionHidden('pdf', $invoice)
            ->assertTableActionHidden('xml', $invoice);

        Document::factory()->for($invoice, 'documentable')->create([
            'filename' => 'invoice.pdf',
            'attachment_path' => 'documents/invoice.xml',
            'attachment_filename' => 'invoice.xml',
        ]);

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->assertTableActionVisible('pdf', $invoice)
            ->assertTableActionVisible('xml', $invoice);
    }

    #[Test]
    public function it_links_to_the_client_on_the_edit_page(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();
        $client = $invoice->project->client;
        $client->update(['name' => 'Smith & "Sons" GmbH']);

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->assertSeeHtml('<span>' . e($client->short) . '</span>')
            ->assertSeeHtml('x-tooltip.raw="' . e(__('editName', ['name' => $client->name])) . '"')
            ->assertSee(ClientResource::getUrl('edit', ['record' => $client]));
    }

    #[Test]
    public function it_links_to_the_project_on_the_edit_page(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();
        $project = $invoice->project;
        $project->update(['title' => 'Map & "More" 2026']);

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->assertSee(ProjectResource::getUrl('edit', ['record' => $project]))
            ->assertSeeHtml('x-tooltip.raw="' . e(__('editName', ['name' => $project->title])) . '"');
    }

    #[Test]
    public function it_shows_the_project_progress_with_one_decimal_on_the_edit_page(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();
        $invoice->project->update(['scope' => 40]);

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->assertSeeInOrder([
                __('projectProgress'),
                Number::format($invoice->project->progress, 1) . ' %',
                Number::format($invoice->project->hours, 1) . ' / ' . $invoice->project->scope_with_label,
            ]);
    }

    #[Test]
    public function it_groups_the_header_actions_in_a_dropdown(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->assertActionVisible('generate')
            ->assertActionVisible('pdf')
            ->assertActionVisible('xml')
            ->assertActionVisible('delete')
            ->assertSeeHtml('fi-dropdown');
    }

    #[Test]
    public function it_shows_the_client_name_as_heading_if_no_short_is_given(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();
        $client = $invoice->project->client;
        $client->update(['short' => null]);

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->assertSeeHtml('<span>' . e($client->name) . '</span>');
    }

    #[Test]
    public function it_shows_an_api_icon_for_clients_with_an_api_config_on_the_edit_page(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();
        $icon = 'aria-label="' . e(__('api')) . '"';

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->assertDontSeeHtml($icon);

        $invoice->project->client->update(['api_config' => ['url' => 'https://api.example.com', 'body' => '{}']]);

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->assertSeeHtml($icon);
    }

    #[Test]
    public function it_hides_the_register_action_for_clients_without_an_api_config(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();
        Position::factory()->for($invoice)->create();

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->assertTableActionHidden('register', $invoice);
    }

    #[Test]
    public function it_hides_the_register_action_when_all_positions_were_sent(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = $this->makeApiInvoice();
        Position::factory()->for($invoice)->create(['external_id' => '1']);

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->assertTableActionHidden('register', $invoice);
    }

    #[Test]
    public function it_shows_the_register_action_when_unsent_positions_exist(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = $this->makeApiInvoice();
        Position::factory()->for($invoice)->create(['external_id' => '1']);
        Position::factory()->for($invoice)->create();

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->assertTableActionVisible('register', $invoice);
    }

    #[Test]
    public function it_registers_unsent_positions_via_the_api(): void
    {
        Http::fake(['https://api.example.com/*' => Http::response(['id' => 99], 201)]);
        $this->actingAs(User::factory()->create());
        $invoice = $this->makeApiInvoice();
        $position = Position::factory()->for($invoice)->create();

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->callAction(TestAction::make('register')->table($invoice))
            ->assertNotified(__('apiPositionsSent', ['sent' => 1]));

        $this->assertSame('99', $position->fresh()->external_id);
    }

    #[Test]
    public function it_notifies_about_positions_that_could_not_be_registered(): void
    {
        Http::fake(['https://api.example.com/*' => Http::response(['message' => 'Nope'], 422)]);
        $this->actingAs(User::factory()->create());
        $invoice = $this->makeApiInvoice();
        $position = Position::factory()->for($invoice)->create();

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->callAction(TestAction::make('register')->table($invoice))
            ->assertNotified(__('apiPositionsFailed', ['sent' => 0, 'failed' => 1]));

        $this->assertNull($position->fresh()->external_id);
    }

    #[Test]
    public function it_generates_and_attaches_a_single_invoice_document_from_the_edit_page(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = Invoice::factory()->create();

        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->callAction('generate');

        $this->assertSame(1, $invoice->documents()->count());
        $this->assertDatabaseHas('documents', [
            'documentable_type' => Invoice::class,
            'documentable_id' => $invoice->id,
            'mime_type' => 'application/pdf',
            'attachment_mime_type' => 'application/xml',
        ]);
    }

    #[Test]
    public function it_duplicates_selected_invoices_without_positions_and_dates_via_bulk_action(): void
    {
        $this->actingAs(User::factory()->create());
        $paid = Invoice::factory()->finished()->create(['title' => 'Paid']);
        $running = Invoice::factory()->active()->create(['title' => 'Running']);
        Position::factory()->for($paid)->count(2)->create();

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->loadTable()
            ->callTableBulkAction('bulkReplicate', [$paid, $running])
            ->assertNotified(trans_choice('invoicesDuplicated', 2));

        $this->assertDatabaseCount('invoices', 4);
        $this->assertDatabaseCount('positions', 2);
        $replica = Invoice::where('title', 'Paid')->whereKeyNot($paid->id)->sole();
        $this->assertSame($paid->project_id, $replica->project_id);
        $this->assertNull($replica->invoiced_at);
        $this->assertNull($replica->paid_at);
        $this->assertNotNull($paid->fresh()->paid_at);
    }

    #[Test]
    public function it_generates_documents_for_selected_invoices_via_bulk_action(): void
    {
        $this->actingAs(User::factory()->create());
        $invoices = Invoice::factory()->count(2)->create();

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->loadTable()
            ->callTableBulkAction('bulkGenerate', $invoices)
            ->assertNotified(trans_choice('invoiceDocumentsGenerated', 2));

        foreach ($invoices as $invoice) {
            $this->assertDatabaseHas('documents', [
                'documentable_type' => Invoice::class,
                'documentable_id' => $invoice->id,
                'mime_type' => 'application/pdf',
                'attachment_mime_type' => 'application/xml',
            ]);
        }
    }

    #[Test]
    public function it_issues_only_running_invoices_via_bulk_action(): void
    {
        $this->actingAs(User::factory()->create());
        $running = Invoice::factory()->active()->count(2)->create();
        $sent = Invoice::factory()->waiting()->create();
        $sentInvoicedAt = $sent->invoiced_at;

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->loadTable()
            ->callTableBulkAction('bulkIssue', [...$running, $sent])
            ->assertNotified(trans_choice('invoicesIssued', 2));

        foreach ($running as $invoice) {
            $this->assertNotNull($invoice->fresh()->invoiced_at);
        }
        $this->assertEquals($sentInvoicedAt, $sent->fresh()->invoiced_at);
    }

    #[Test]
    public function it_marks_only_sent_invoices_as_paid_via_bulk_action(): void
    {
        $this->actingAs(User::factory()->create());
        $sent = Invoice::factory()->waiting()->count(2)->create();
        $running = Invoice::factory()->active()->create();

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->loadTable()
            ->callTableBulkAction('bulkPaid', [...$sent, $running], data: ['paid_at' => '2026-12-01'])
            ->assertHasNoFormErrors()
            ->assertNotified(trans_choice('invoicesPaid', 2));

        foreach ($sent as $invoice) {
            $this->assertSame('2026-12-01', $invoice->fresh()->paid_at->format('Y-m-d'));
        }
        $this->assertNull($running->fresh()->paid_at);
    }

    #[Test]
    public function it_requires_a_payment_date_for_the_paid_bulk_action(): void
    {
        $this->actingAs(User::factory()->create());
        $sent = Invoice::factory()->waiting()->create();

        Livewire::test(ListInvoices::class, ['activeTab' => 'all'])
            ->loadTable()
            ->callTableBulkAction('bulkPaid', [$sent], data: ['paid_at' => null])
            ->assertHasFormErrors(['paid_at' => 'required']);

        $this->assertNull($sent->fresh()->paid_at);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake();

        $this->logoPath = tempnam(sys_get_temp_dir(), 'logo') . '.jpg';
        imagejpeg(imagecreatetruecolor(10, 10), $this->logoPath);

        $this->signaturePath = tempnam(sys_get_temp_dir(), 'signature') . '.png';
        imagepng(imagecreatetruecolor(10, 10), $this->signaturePath);

        $values = [
            'accountHolder' => 'Account Holder',
            'bank' => 'Test Bank',
            'bic' => 'TESTBIC1',
            'city' => 'Berlin',
            'company' => 'Acme UG',
            'country' => 'Germany',
            'email' => 'contact@acme.test',
            'iban' => 'DE00000000000000000000',
            'logo' => $this->logoPath,
            'name' => 'Acme UG',
            'phone' => '+49123456789',
            'signature' => $this->signaturePath,
            'street' => 'Main Street 1',
            'taxOffice' => 'Finanzamt Berlin',
            'vatId' => 'DE123456789',
            'vatRate' => '0.19',
            'website' => 'https://acme.test',
            'zip' => '12345',
        ];

        foreach ($values as $field => $value) {
            Setting::where('field', $field)->update(['value' => $value]);
        }
    }

    protected function tearDown(): void
    {
        @unlink($this->logoPath);
        @unlink($this->signaturePath);

        parent::tearDown();
    }

    /**
     * Create an invoice whose client has a minimal api config
     */
    private function makeApiInvoice(): Invoice
    {
        $client = Client::factory()->create(['api_config' => [
            'url' => 'https://api.example.com/entries',
            'body' => '{"comment": {description}}',
        ]]);

        return Invoice::factory()->for(Project::factory()->for($client))->create();
    }
}
