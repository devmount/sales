<?php

namespace Tests\Feature;

use App\Filament\Pages\Backups;
use App\Jobs\CreateBackup;
use App\Listeners\AddAppVersionToBackup;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Spatie\Backup\Config\Config;
use Tests\TestCase;
use ZipArchive;

class BackupsPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Put a backup archive created the given number of days ago on the faked backups disk and return its path
     */
    private function putBackup(int $daysAgo = 0): string
    {
        $path = config('backup.backup.name') . '/' . now()->subDays($daysAgo)->format('Y-m-d-H-i-s') . '.zip';
        Storage::disk('backups')->put($path, 'backup');
        return $path;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('backups');
        config(['backup.backup.password' => 'secret']);
    }

    #[Test]
    public function it_redirects_guests_away_from_the_backups_page(): void
    {
        $this->get(Backups::getUrl())->assertRedirect();
    }

    #[Test]
    public function it_renders_the_backups_page_for_authenticated_users(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(Backups::getUrl())->assertSuccessful();
    }

    #[Test]
    public function it_lists_existing_backups(): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->putBackup();

        Livewire::test(Backups::class)
            ->loadTable()
            ->assertSee($path);
    }

    #[Test]
    public function it_paginates_the_backups(): void
    {
        $this->actingAs(User::factory()->create());
        $paths = array_map(fn(int $daysAgo) => $this->putBackup($daysAgo), range(0, 10));
        $perPage = Livewire::test(Backups::class)->instance()->getTableRecordsPerPage();
        $this->assertLessThan(count($paths), $perPage);

        // Newest backups come first
        Livewire::test(Backups::class)
            ->loadTable()
            ->assertSee(array_slice($paths, 0, $perPage))
            ->assertDontSee(array_slice($paths, $perPage));
    }

    public static function sortings(): array
    {
        // Backups of two days ago (300 bytes), one day ago (100 bytes) and a safety backup of three days ago (200 bytes)
        return [
            'path' => ['path', ['twoDays', 'oneDay', 'safety']],
            'date' => ['date', ['safety', 'twoDays', 'oneDay']],
            'size' => ['size', ['oneDay', 'safety', 'twoDays']],
        ];
    }

    #[Test]
    #[DataProvider('sortings')]
    public function it_sorts_the_backups(string $column, array $ascending): void
    {
        $this->actingAs(User::factory()->create());
        $paths = [
            'twoDays' => $this->putBackup(2),
            'oneDay' => $this->putBackup(1),
            'safety' => config('backup.backup.name') . '/before-restore-' . now()->format('Y-m-d-H-i-s') . '.zip',
        ];
        Storage::disk('backups')->put($paths['twoDays'], str_repeat('x', 300));
        Storage::disk('backups')->put($paths['oneDay'], str_repeat('x', 100));
        Storage::disk('backups')->put($paths['safety'], str_repeat('x', 200));
        // The date of safety backups comes from the file, as their name doesn't match spatie's format
        touch(Storage::disk('backups')->path($paths['safety']), now()->subDays(3)->getTimestamp());
        $expected = array_map(fn(string $key) => $paths[$key], $ascending);

        $test = Livewire::test(Backups::class)->loadTable()->sortTable($column);
        $this->assertSame($expected, $test->instance()->getTableRecords()->keys()->all());
        $test->sortTable($column, 'desc');
        $this->assertSame(array_reverse($expected), $test->instance()->getTableRecords()->keys()->all());
    }

    public static function filters(): array
    {
        return [
            'only db' => ['type', 'only-db', ['db']],
            'only files' => ['type', 'only-files', ['files']],
            'db and files' => ['type', 'db-and-files', []],
            'encrypted' => ['encrypted', '1', ['db']],
            'unencrypted' => ['encrypted', '0', ['files']],
        ];
    }

    #[Test]
    #[DataProvider('filters')]
    public function it_filters_the_backups(string $filter, string $value, array $expected): void
    {
        $this->actingAs(User::factory()->create());
        $paths = ['db' => $this->putBackup(1), 'files' => $this->putBackup(2), 'unreadable' => $this->putBackup(3)];
        $zip = new ZipArchive();
        $zip->open(Storage::disk('backups')->path($paths['db']), ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('db-dumps/mysql-sales.sql', 'content');
        $zip->setEncryptionName('db-dumps/mysql-sales.sql', ZipArchive::EM_AES_256, 'secret');
        $zip->close();
        $zip->open(Storage::disk('backups')->path($paths['files']), ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('private/documents/invoice.pdf', 'content');
        $zip->close();
        $keys = fn($test) => $test->instance()->getTableRecords()->keys()->all();

        $test = Livewire::test(Backups::class)->loadTable();
        $this->assertSame(array_values($paths), $keys($test));
        $test->filterTable($filter, $value);
        $this->assertSame(array_map(fn(string $key) => $paths[$key], $expected), $keys($test));
    }

    public static function backupContents(): array
    {
        return [
            'only db' => [['db-dumps/mysql-sales.sql'], 'backupOnlyDb'],
            'only files' => [['private/documents/invoice.pdf', 'public/.gitignore'], 'backupOnlyFiles'],
            'db and files' => [['db-dumps/mysql-sales.sql', 'private/documents/invoice.pdf'], 'backupDbAndFiles'],
        ];
    }

    #[Test]
    #[DataProvider('backupContents')]
    public function it_shows_the_content_of_a_backup(array $entries, string $label): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->putBackup();
        $zip = new ZipArchive();
        $zip->open(Storage::disk('backups')->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $entry) {
            $zip->addFromString($entry, 'content');
        }
        // Every backup contains the version file, which must not count as a file
        $zip->addFromString(AddAppVersionToBackup::FILENAME, '2.13.0');
        $zip->close();

        // The other labels must not appear, e.g. through the buttons of the create modal
        $otherLabels = array_diff(['backupOnlyDb', 'backupOnlyFiles', 'backupDbAndFiles'], [$label]);
        Livewire::test(Backups::class)
            ->loadTable()
            ->assertSee(__($label))
            ->assertDontSee(array_map(fn(string $key) => __($key), $otherLabels));
    }

    #[Test]
    public function it_grays_out_the_icon_of_a_part_not_contained_in_a_backup(): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->putBackup();
        $zip = new ZipArchive();
        $zip->open(Storage::disk('backups')->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('private/documents/invoice.pdf', 'content');
        $zip->close();

        $page = Livewire::test(Backups::class)->loadTable()->instance();
        $column = $page->getTable()->getColumn('type')->record($page->getTableRecords()->first());

        $this->assertSame(['db', 'files'], $column->getState());
        // Styled in app.css
        $this->assertSame('faded', $column->getColor('db'));
        $this->assertNull($column->getTooltip('db'));
        $this->assertSame('gray', $column->getColor('files'));
        $this->assertSame(__('backupOnlyFiles'), $column->getTooltip('files'));
    }

    public static function encryptionStates(): array
    {
        return [
            'encrypted' => [true, 'backupEncrypted', 'backupUnencrypted'],
            'unencrypted' => [false, 'backupUnencrypted', 'backupEncrypted'],
        ];
    }

    #[Test]
    #[DataProvider('encryptionStates')]
    public function it_shows_whether_a_backup_is_encrypted(bool $encrypted, string $label, string $otherLabel): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->putBackup();
        $zip = new ZipArchive();
        $zip->open(Storage::disk('backups')->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE);
        // The unencrypted version file and directories come first and must be ignored
        $zip->addFromString(AddAppVersionToBackup::FILENAME, '2.13.0');
        $zip->addEmptyDir('private');
        $zip->addFromString('db-dumps/mysql-sales.sql', 'content');
        if ($encrypted) {
            $zip->setEncryptionName('db-dumps/mysql-sales.sql', ZipArchive::EM_AES_256, 'secret');
        }
        $zip->close();

        $this->assertSame($encrypted, Backups::isEncrypted('backups', $path));
        Livewire::test(Backups::class)
            ->loadTable()
            ->assertSee(__($label))
            ->assertDontSee(__($otherLabel));
    }

    #[Test]
    public function it_shows_no_encryption_state_for_an_unreadable_backup(): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->putBackup();

        $this->assertNull(Backups::isEncrypted('backups', $path));
        Livewire::test(Backups::class)
            ->loadTable()
            ->assertDontSee([__('backupEncrypted'), __('backupUnencrypted')]);
    }

    public static function backupTypes(): array
    {
        return [
            'only db' => ['onlyDb', true, false],
            'only files' => ['onlyFiles', false, true],
            'db and files' => ['dbAndFiles', false, false],
        ];
    }

    #[Test]
    #[DataProvider('backupTypes')]
    public function it_queues_a_backup_of_the_chosen_type(string $button, bool $onlyDb, bool $onlyFiles): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());
        $type = ['onlyDb' => 'only-db', 'onlyFiles' => 'only-files', 'dbAndFiles' => 'db-and-files'][$button];

        Livewire::test(Backups::class)
            ->callAction('create', arguments: ['type' => $type])
            ->assertNotified(__('backupCreated'));

        Queue::assertPushed(
            CreateBackup::class,
            fn(CreateBackup $job) => $job->onlyDb === $onlyDb && $job->onlyFiles === $onlyFiles && $job->encrypt,
        );
    }

    #[Test]
    public function it_queues_an_unencrypted_backup_if_encryption_is_disabled(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        Livewire::test(Backups::class)
            ->callAction('create', data: ['encrypt' => false], arguments: ['type' => 'only-db']);

        Queue::assertPushed(CreateBackup::class, fn(CreateBackup $job) => !$job->encrypt);
    }

    #[Test]
    public function it_shows_the_encryption_toggle_only_with_a_password(): void
    {
        $this->actingAs(User::factory()->create());
        Livewire::test(Backups::class)
            ->mountAction('create')
            ->assertFormFieldVisible('encrypt');

        config(['backup.backup.password' => null]);
        Livewire::test(Backups::class)
            ->mountAction('create')
            ->assertFormFieldHidden('encrypt');
    }

    #[Test]
    public function it_creates_an_encrypted_or_unencrypted_backup_and_keeps_the_password(): void
    {
        // Resolve spatie's config first, as a previous backup in the same request or worker would
        app(Config::class);

        (new CreateBackup(onlyDb: true, encrypt: false))->handle();
        $this->assertSame('secret', config('backup.backup.password'));
        // Archive names have a precision of seconds
        $this->travel(1)->seconds();
        (new CreateBackup(onlyDb: true))->handle();

        $backups = Storage::disk('backups')->allFiles(config('backup.backup.name'));
        sort($backups);
        $this->assertCount(2, $backups);
        $this->assertFalse(Backups::isEncrypted('backups', $backups[0]));
        $this->assertTrue(Backups::isEncrypted('backups', $backups[1]));
    }

    #[Test]
    public function it_notifies_about_a_failing_backup(): void
    {
        Artisan::shouldReceive('call')->once()->andReturn(1);
        $this->actingAs(User::factory()->create());

        Livewire::test(Backups::class)
            ->callAction('create', arguments: ['type' => 'db-and-files'])
            ->assertNotified(__('backupFailed'));
    }

    #[Test]
    public function it_downloads_a_backup(): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->putBackup();

        Livewire::test(Backups::class)
            ->loadTable()
            ->callAction(TestAction::make('download')->table($path))
            ->assertFileDownloaded(basename($path));
    }

    #[Test]
    public function it_deletes_a_backup(): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->putBackup();

        Livewire::test(Backups::class)
            ->loadTable()
            ->callAction(TestAction::make('delete')->table($path))
            ->assertNotified(__('backupDeleted'))
            ->assertDontSee($path);

        Storage::disk('backups')->assertMissing($path);
    }

    #[Test]
    public function it_is_healthy_with_a_recent_encrypted_backup(): void
    {
        $this->actingAs(User::factory()->create());
        $this->putBackup(1);

        $this->assertSame([], Livewire::test(Backups::class)->instance()->healthIssues());
    }

    #[Test]
    public function it_is_unhealthy_without_an_archive_password(): void
    {
        $this->actingAs(User::factory()->create());
        $this->putBackup(1);
        config(['backup.backup.password' => null]);

        $this->assertSame(
            [__('backupPasswordMissing')],
            Livewire::test(Backups::class)->instance()->healthIssues(),
        );
    }

    #[Test]
    public function it_is_unhealthy_if_the_newest_backup_is_too_old(): void
    {
        $this->actingAs(User::factory()->create());
        $this->putBackup(40);

        $this->assertCount(1, Livewire::test(Backups::class)->instance()->healthIssues());
    }

    /**
     * Put a password protected backup archive with the given app version on the faked backups disk
     */
    private function putRestorableBackup(string $version = '2.13.0', int $daysAgo = 0, bool $encrypted = true): string
    {
        $path = $this->putBackup($daysAgo);
        $zip = new ZipArchive();
        $zip->open(Storage::disk('backups')->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('db-dumps/mysql-sales.sql', 'CREATE TABLE `notes` (`id` int);');
        if ($encrypted) {
            $zip->setEncryptionName('db-dumps/mysql-sales.sql', ZipArchive::EM_AES_256, 'secret');
        }
        $zip->addFromString(AddAppVersionToBackup::FILENAME, $version);
        $zip->close();
        return $path;
    }

    #[Test]
    public function it_names_only_the_replaced_content_in_the_restore_modal(): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->putRestorableBackup();
        $content = __('backupRestoreContentDb');

        $test = Livewire::test(Backups::class)->loadTable()->mountAction(TestAction::make('restore')->table($path));

        $this->assertSame(
            __('backupRestoreDescription', ['content' => $content]),
            $test->instance()->getMountedAction()->getModalDescription(),
        );
        $test->assertFormFieldExists(
            'confirmRestore',
            fn($field) => $field->getLabel() === __('backupRestoreConfirm', ['content' => $content]),
        );
    }

    #[Test]
    public function it_asks_for_a_restore_password_only_for_encrypted_backups(): void
    {
        $this->actingAs(User::factory()->create());
        $encrypted = $this->putRestorableBackup();
        $unencrypted = $this->putRestorableBackup(daysAgo: 1, encrypted: false);

        Livewire::test(Backups::class)
            ->loadTable()
            ->mountAction(TestAction::make('restore')->table($encrypted))
            ->assertFormFieldVisible('password');
        Livewire::test(Backups::class)
            ->loadTable()
            ->mountAction(TestAction::make('restore')->table($unencrypted))
            ->assertFormFieldHidden('password');
    }

    #[Test]
    public function it_requires_a_confirmation_to_restore_a_backup(): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->putRestorableBackup();

        Livewire::test(Backups::class)
            ->loadTable()
            ->callAction(TestAction::make('restore')->table($path), data: ['confirmRestore' => false])
            ->assertHasActionErrors(['confirmRestore' => 'accepted']);
    }

    #[Test]
    public function it_enables_the_restore_button_only_with_all_required_toggles(): void
    {
        $this->actingAs(User::factory()->create());
        $current = $this->putRestorableBackup();
        $newer = $this->putRestorableBackup('99.0.0', daysAgo: 1);
        $isSubmitDisabled = fn($test) => $test->instance()->getMountedAction()->getModalSubmitAction()->isDisabled();

        $test = Livewire::test(Backups::class)->loadTable()->mountAction(TestAction::make('restore')->table($current));
        $this->assertTrue($isSubmitDisabled($test));
        $test->set('mountedActions.0.data.confirmRestore', true);
        $this->assertFalse($isSubmitDisabled($test));

        $test = Livewire::test(Backups::class)->loadTable()->mountAction(TestAction::make('restore')->table($newer));
        $test->set('mountedActions.0.data.confirmRestore', true);
        $this->assertTrue($isSubmitDisabled($test));
        $test->set('mountedActions.0.data.acceptRisks', true);
        $this->assertFalse($isSubmitDisabled($test));
    }

    #[Test]
    public function it_requires_accepting_the_risks_only_for_a_backup_from_a_newer_version(): void
    {
        $this->actingAs(User::factory()->create());
        $current = $this->putRestorableBackup();
        $newer = $this->putRestorableBackup('99.0.0', daysAgo: 1);

        Livewire::test(Backups::class)
            ->loadTable()
            ->mountAction(TestAction::make('restore')->table($current))
            ->assertSchemaComponentHidden('acceptRisks', 'mountedActionSchema0');

        Livewire::test(Backups::class)
            ->loadTable()
            ->callAction(TestAction::make('restore')->table($newer), data: ['confirmRestore' => true])
            ->assertHasActionErrors(['acceptRisks' => 'accepted']);
    }

    #[Test]
    public function it_shows_the_error_if_a_restore_fails(): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->putRestorableBackup();

        Livewire::test(Backups::class)
            ->loadTable()
            ->callAction(
                TestAction::make('restore')->table($path),
                data: ['password' => 'wrong', 'confirmRestore' => true],
            )
            ->assertHasNoActionErrors()
            ->assertNotified(__('backupRestoreWrongPassword'));
    }

    #[Test]
    public function it_uploads_a_backup_to_the_list(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(Backups::class)
            ->callAction('upload', data: [
                'archive' => UploadedFile::fake()->create('2026-01-01-03-00-00.zip', 10, 'application/zip'),
            ])
            ->assertHasNoActionErrors()
            ->assertNotified(__('backupUploaded'));

        Storage::disk('backups')->assertExists(config('backup.backup.name') . '/2026-01-01-03-00-00.zip');
    }

    #[Test]
    public function it_runs_the_backup_command_with_the_chosen_type(): void
    {
        Artisan::shouldReceive('call')
            ->once()
            ->with('backup:run', ['--only-db' => true, '--only-files' => false, '--timeout' => 300])
            ->andReturn(0);

        (new CreateBackup(onlyDb: true))->handle();
    }

    #[Test]
    public function it_fails_the_job_if_the_backup_command_fails(): void
    {
        Artisan::shouldReceive('call')->once()->andReturn(1);

        $this->expectException(RuntimeException::class);

        (new CreateBackup())->handle();
    }

    #[Test]
    public function it_keeps_backup_archives_out_of_the_backed_up_directories(): void
    {
        $backupRoot = config('filesystems.disks.backups.root');

        $this->assertSame(['backups'], config('backup.backup.destination.disks'));
        foreach (config('backup.backup.source.files.include') as $source) {
            $this->assertFalse(str_starts_with($backupRoot, $source), "$source contains the backup directory");
        }
    }
}
