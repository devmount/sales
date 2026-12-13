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

    /**
     * Point the dump binary of the backed up database connection to a directory with or without a fake binary
     */
    private function withDumpBinary(bool $available): void
    {
        $directory = sys_get_temp_dir() . '/' . uniqid('dump-binary-') . '/';
        if ($available) {
            mkdir($directory);
            touch($directory . 'mysqldump');
            chmod($directory . 'mysqldump', 0755);
        }
        $connection = config('backup.backup.source.databases')[0];
        config([
            "database.connections.$connection.driver" => 'mysql',
            "database.connections.$connection.dump.dump_binary_path" => $directory,
        ]);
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
        $this->withDumpBinary(true);
        $this->actingAs(User::factory()->create());
        $type = ['onlyDb' => 'only-db', 'onlyFiles' => 'only-files', 'dbAndFiles' => 'db-and-files'][$button];

        Livewire::test(Backups::class)
            ->callAction('create', arguments: ['type' => $type])
            ->assertNotified(__('backupCreated'));

        Queue::assertPushed(
            CreateBackup::class,
            fn(CreateBackup $job) => $job->onlyDb === $onlyDb && $job->onlyFiles === $onlyFiles,
        );
    }

    #[Test]
    public function it_notifies_about_a_failing_backup(): void
    {
        Artisan::shouldReceive('call')->once()->andReturn(1);
        $this->withDumpBinary(true);
        $this->actingAs(User::factory()->create());

        Livewire::test(Backups::class)
            ->callAction('create', arguments: ['type' => 'db-and-files'])
            ->assertNotified(__('backupFailed'));
    }

    #[Test]
    public function it_does_not_queue_a_database_backup_if_the_dump_binary_is_missing(): void
    {
        Queue::fake();
        $this->withDumpBinary(false);
        $this->actingAs(User::factory()->create());

        Livewire::test(Backups::class)
            ->callAction('create', arguments: ['type' => 'only-db'])
            ->assertNotified(__('backupDumpBinaryMissing', ['binary' => 'mysqldump']));

        Queue::assertNothingPushed();
    }

    #[Test]
    public function it_still_queues_a_files_only_backup_if_the_dump_binary_is_missing(): void
    {
        Queue::fake();
        $this->withDumpBinary(false);
        $this->actingAs(User::factory()->create());

        Livewire::test(Backups::class)->callAction('create', arguments: ['type' => 'only-files']);

        Queue::assertPushed(CreateBackup::class);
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
    public function it_is_healthy_with_a_recent_encrypted_backup_and_an_available_dump_binary(): void
    {
        $this->actingAs(User::factory()->create());
        $this->withDumpBinary(true);
        $this->putBackup(1);

        $this->assertSame([], Livewire::test(Backups::class)->instance()->healthIssues());
    }

    #[Test]
    public function it_is_unhealthy_without_an_archive_password(): void
    {
        $this->actingAs(User::factory()->create());
        $this->withDumpBinary(true);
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
        $this->withDumpBinary(true);
        $this->putBackup(40);

        $this->assertCount(1, Livewire::test(Backups::class)->instance()->healthIssues());
    }

    /**
     * Put a password protected backup archive with the given app version on the faked backups disk
     */
    private function putRestorableBackup(string $version = '2.13.0', int $daysAgo = 0): string
    {
        $path = $this->putBackup($daysAgo);
        $zip = new ZipArchive();
        $zip->open(Storage::disk('backups')->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('db-dumps/mysql-sales.sql', 'CREATE TABLE `notes` (`id` int);');
        $zip->setEncryptionName('db-dumps/mysql-sales.sql', ZipArchive::EM_AES_256, 'secret');
        $zip->addFromString(AddAppVersionToBackup::FILENAME, $version);
        $zip->close();
        return $path;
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
