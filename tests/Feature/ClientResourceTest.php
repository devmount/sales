<?php

namespace Tests\Feature;

use App\Enums\LanguageCode;
use App\Filament\Resources\ClientResource;
use App\Filament\Resources\ClientResource\Pages\EditClient;
use App\Filament\Resources\ClientResource\Pages\ListClients;
use App\Mail\ContactClient;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Position;
use App\Models\Project;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Number;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ClientResourceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_shows_the_number_of_projects_and_invoices_on_the_edit_page(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();
        $this->travelTo('2026-06-01');
        $projects = Project::factory()->count(2)->create([
            'client_id' => $client->id,
            'start_at' => '2024-06-01',
            'due_at' => '2025-12-01',
        ]);
        Invoice::factory()->count(5)->create(['project_id' => $projects->first()->id]);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->assertSeeHtmlInOrder([
                'fi-wi-stats-overview-stat-label', '2 ' . trans_choice('project', 2),
                'fi-wi-stats-overview-stat-value', Number::format(1.5) . ' ' . trans_choice('year', 1.5),
                'fi-wi-stats-overview-stat-description', '5 ' . trans_choice('invoice', 5),
            ]);
    }

    #[Test]
    public function it_shows_the_net_income_on_the_edit_page(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();
        $project = Project::factory()->create(['client_id' => $client->id]);
        Invoice::factory()->finished()->project()->create([
            'project_id' => $project->id,
            'price' => 1234.5,
            'discount' => 0,
            'transitory' => false,
        ]);
        Invoice::factory()->waiting()->create(['project_id' => $project->id]);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->assertSeeHtmlInOrder([
                'fi-wi-stats-overview-stat-label', __('netRevenue'),
                'fi-wi-stats-overview-stat-value',
                '<span style="font-family: var(--font-family-mono), monospace">' . e(Number::currency(1234.5, 'eur')),
            ]);
    }

    #[Test]
    public function it_shows_the_working_time_account_on_the_edit_page(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();
        $project = Project::factory()->create(['client_id' => $client->id]);
        $paid = Invoice::factory()->create([
            'project_id' => $project->id,
            'invoiced_at' => '2026-01-01',
            'paid_at' => '2026-01-11',
        ]);
        $unpaid = Invoice::factory()->waiting()->create(['project_id' => $project->id]);
        Position::factory()->for($paid)->create([
            'started_at' => '2026-01-01 09:00:00', 'finished_at' => '2026-01-01 12:00:00', 'pause_duration' => 0,
        ]);
        Position::factory()->for($unpaid)->create([
            'started_at' => '2026-01-02 09:00:00', 'finished_at' => '2026-01-02 11:30:00', 'pause_duration' => 0,
        ]);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->assertSeeInOrder([
                __('workingTimeAccount'),
                Number::format(5.5, maxPrecision: 1) . ' ' . trans_choice('hour', 5.5),
                __('daysToPayment', ['days' => Number::format(10, 1)]),
            ]);
    }

    #[Test]
    public function it_shows_the_average_net_income_per_year_on_the_edit_page(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();
        $project = Project::factory()->create([
            'client_id' => $client->id,
            'start_at' => now()->subYears(2),
            'due_at' => now(),
        ]);
        Invoice::factory()->finished()->project()->create([
            'project_id' => $project->id,
            'price' => 1000,
            'discount' => 0,
            'transitory' => false,
        ]);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->assertSeeHtml(
                '<span style="font-family: var(--font-family-mono), monospace">' . Number::kiloEuro(500) . '</span> / '
                . trans_choice('year', 1),
            );
    }

    #[Test]
    public function it_redirects_guests_away_from_the_client_list(): void
    {
        $this->get(ClientResource::getUrl('index'))->assertRedirect();
    }

    #[Test]
    public function it_renders_the_client_list_page_for_authenticated_users(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ListClients::class)->assertSuccessful();
    }

    #[Test]
    public function it_lists_clients_in_the_table(): void
    {
        $this->actingAs(User::factory()->create());
        $clients = Client::factory()->count(3)->create();

        Livewire::test(ListClients::class)
            ->loadTable()
            ->assertCanSeeTableRecords($clients);
    }

    #[Test]
    public function it_creates_a_client(): void
    {
        $this->actingAs(User::factory()->create());

        $data = [
            'name' => 'Acme Inc.',
            'short' => 'AC',
            'color' => '#3b82f6',
            'address' => 'Suite 5',
            'street' => 'Main Street 1',
            'zip' => '12345',
            'city' => 'Berlin',
            'country' => 'Germany',
            'email' => 'contact@acme.test',
            'phone' => '+49 30 123456',
            'language' => LanguageCode::DE->value,
            'vat_id' => 'DE123456789',
        ];

        Livewire::test(ListClients::class)
            ->callAction(CreateAction::class, data: $data)
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('clients', [
            'name' => 'Acme Inc.',
            'email' => 'contact@acme.test',
            'language' => LanguageCode::DE->value,
        ]);
    }

    #[Test]
    public function it_requires_a_name_and_language_when_creating_a_client(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ListClients::class)
            ->callAction(CreateAction::class, data: [
                'name' => '',
                'language' => '',
            ])
            ->assertHasFormErrors(['name' => 'required', 'language' => 'required']);

        $this->assertDatabaseCount('clients', 0);
    }

    #[Test]
    public function it_updates_a_client(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['name' => 'Old Name']);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->fillForm(['name' => 'New Name'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('New Name', $client->refresh()->name);
    }

    #[Test]
    public function it_saves_an_api_config_for_a_client(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->fillForm([
                'has_api' => true,
                'api_config.url' => 'https://api.example.com/entries',
                'api_config.method' => 'POST',
                'api_config.auth' => 'token',
                'api_config.token' => 'secret',
                'api_config.body' => '{"comment": {description}}',
                'api_config.id_field' => 'id',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $config = $client->refresh()->api_config;
        $this->assertSame('https://api.example.com/entries', $config['url']);
        $this->assertSame('secret', $config['token']);
        $this->assertSame('{"comment": {description}}', $config['body']);
    }

    #[Test]
    public function it_requires_a_body_when_an_api_url_is_given(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->fillForm(['has_api' => true, 'api_config.url' => 'https://api.example.com/entries', 'api_config.body' => ''])
            ->call('save')
            ->assertHasFormErrors(['api_config.body' => 'required']);
    }

    #[Test]
    public function it_shows_only_the_fields_of_the_selected_api_auth(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->fillForm(['has_api' => true, 'api_config.auth' => 'basic'])
            ->assertFormFieldVisible('api_config.username')
            ->assertFormFieldVisible('api_config.password')
            ->assertFormFieldHidden('api_config.token')
            ->assertFormFieldHidden('api_config.login_url')
            ->fillForm(['api_config.auth' => 'login'])
            ->assertFormFieldVisible('api_config.login_url')
            ->assertFormFieldVisible('api_config.token_field');
    }

    #[Test]
    public function it_toggles_the_api_section_off_by_default(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->assertFormSet(['has_api' => false])
            ->assertFormFieldHidden('api_config.url')
            ->fillForm(['has_api' => true])
            ->assertFormFieldVisible('api_config.url');
    }

    #[Test]
    public function it_toggles_the_api_section_on_if_an_api_url_is_set(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['api_config' => ['url' => 'https://api.example.com', 'body' => '{}']]);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->assertFormSet(['has_api' => true])
            ->assertFormFieldVisible('api_config.url');
    }

    #[Test]
    public function it_removes_the_api_config_when_the_url_is_cleared(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['api_config' => ['url' => 'https://api.example.com', 'body' => '{}']]);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->fillForm(['api_config.url' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($client->refresh()->api_config);
    }

    #[Test]
    public function it_rejects_non_https_api_urls(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->fillForm([
                'has_api' => true,
                'api_config.url' => 'http://api.example.com/entries',
                'api_config.auth' => 'login',
                'api_config.login_url' => 'http://api.example.com/login',
                'api_config.username' => 'user',
                'api_config.password' => 'secret',
                'api_config.body' => '{}',
            ])
            ->call('save')
            ->assertHasFormErrors(['api_config.url' => 'starts_with', 'api_config.login_url' => 'starts_with']);
    }

    #[Test]
    public function it_does_not_expose_stored_api_secrets_in_the_form(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['api_config' => [
            'url' => 'https://api.example.com',
            'auth' => 'login',
            'login_url' => 'https://api.example.com/login',
            'username' => 'user',
            'password' => 'stored-password',
            'token' => 'stored-token',
            'body' => '{}',
        ]]);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->assertFormSet(['api_config.token' => null, 'api_config.password' => null])
            ->assertDontSee('stored-password')
            ->assertDontSee('stored-token');
    }

    #[Test]
    public function it_keeps_stored_api_secrets_when_left_blank(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['api_config' => [
            'url' => 'https://api.example.com',
            'auth' => 'token',
            'token' => 'stored-token',
            'body' => '{}',
        ]]);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->fillForm(['api_config.body' => '{"a": {hours}}'])
            ->call('save')
            ->assertHasNoFormErrors();

        $config = $client->refresh()->api_config;
        $this->assertSame('stored-token', $config['token']);
        $this->assertSame('{"a": {hours}}', $config['body']);
    }

    #[Test]
    public function it_updates_api_secrets_when_a_new_value_is_given(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['api_config' => [
            'url' => 'https://api.example.com',
            'auth' => 'basic',
            'username' => 'user',
            'password' => 'stored-password',
            'body' => '{}',
        ]]);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->fillForm(['api_config.password' => 'new-password'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('new-password', $client->refresh()->api_config['password']);
    }

    #[Test]
    public function it_does_not_copy_the_api_config_when_replicating(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['api_config' => [
            'url' => 'https://api.example.com',
            'auth' => 'token',
            'token' => 'stored-token',
            'body' => '{}',
        ]]);

        Livewire::test(ListClients::class)
            ->callAction(TestAction::make(ReplicateAction::class)->table($client))
            ->assertHasNoFormErrors();

        $replica = Client::where('id', '!=', $client->id)->sole();
        $this->assertNull($replica->api_config);
    }

    #[Test]
    public function it_requires_a_name_when_updating_a_client(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->fillForm(['name' => ''])
            ->call('save')
            ->assertHasFormErrors(['name' => 'required']);
    }

    #[Test]
    public function it_deletes_a_client_from_the_edit_page(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->callAction(DeleteAction::class);

        $this->assertModelMissing($client);
    }

    #[Test]
    public function it_deletes_a_client_from_the_table(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();

        Livewire::test(ListClients::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($client));

        $this->assertModelMissing($client);
    }

    #[Test]
    public function it_disables_the_contact_action_for_clients_without_an_email(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['email' => null]);

        Livewire::test(ListClients::class)
            ->loadTable()
            ->assertActionDisabled(TestAction::make('kontaktieren')->table($client));
    }

    #[Test]
    public function it_enables_the_contact_action_for_clients_with_an_email(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['email' => 'client@example.test']);

        Livewire::test(ListClients::class)
            ->loadTable()
            ->assertActionEnabled(TestAction::make('kontaktieren')->table($client));
    }

    #[Test]
    public function it_sends_a_contact_email_from_the_edit_page(): void
    {
        Mail::fake();
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['email' => 'client@example.test']);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->assertActionVisible('kontaktieren')
            ->callAction('kontaktieren', data: ['subject' => 'Hello', 'content' => '<p>Body</p>'])
            ->assertHasNoFormErrors();

        Mail::assertSent(ContactClient::class, fn(ContactClient $mail) => $mail->hasTo('client@example.test'));
    }

    #[Test]
    public function it_hides_the_contact_header_action_for_clients_without_an_email(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['email' => null]);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->assertActionHidden('kontaktieren');
    }

    #[Test]
    public function it_sends_a_contact_email_to_the_client(): void
    {
        Mail::fake();
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['email' => 'client@example.test']);

        Livewire::test(ListClients::class)
            ->callAction(TestAction::make('kontaktieren')->table($client), data: [
                'subject' => 'Hello there',
                'content' => 'This is a test message.',
            ])
            ->assertHasNoFormErrors();

        Mail::assertSent(ContactClient::class, function (ContactClient $mail) use ($client) {
            return $mail->hasTo($client->email)
                && $mail->hasSubject('Hello there')
                && str_contains($mail->body, 'This is a test message.');
        });
    }

    #[Test]
    public function it_requires_a_subject_and_content_to_contact_a_client(): void
    {
        Mail::fake();
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['email' => 'client@example.test']);

        Livewire::test(ListClients::class)
            ->callAction(TestAction::make('kontaktieren')->table($client), data: [
                'subject' => '',
                'content' => '',
            ])
            ->assertHasFormErrors(['subject' => 'required', 'content']);

        Mail::assertNothingSent();
    }
}
