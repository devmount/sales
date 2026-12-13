<?php

namespace Tests\Feature;

use App\Filament\Pages\Backups;
use App\Livewire\BackupListRecords;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use ShuvroRoy\FilamentSpatieLaravelBackup\Enums\BackupType;
use ShuvroRoy\FilamentSpatieLaravelBackup\Jobs\CreateBackupJob;
use Tests\TestCase;

class BackupsPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Point the dump binary of the backed up database connection to a directory without binaries
     */
    private function withMissingDumpBinary(): void
    {
        $connection = config('backup.backup.source.databases')[0];
        config(["database.connections.$connection.dump.dump_binary_path" => '/nonexistent/']);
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
    public function it_queues_a_backup(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        Livewire::test(Backups::class)->call('create', BackupType::DATABASE_AND_FILES->value);

        Queue::assertPushed(CreateBackupJob::class);
    }

    #[Test]
    public function it_does_not_queue_a_database_backup_if_the_dump_binary_is_missing(): void
    {
        Queue::fake();
        $this->withMissingDumpBinary();
        $this->actingAs(User::factory()->create());

        Livewire::test(Backups::class)
            ->call('create', BackupType::ONLY_DATABASE->value)
            ->assertNotified(__('backupDumpBinaryMissing', ['binary' => Backups::missingDumpBinary()]));

        Queue::assertNothingPushed();
    }

    #[Test]
    public function it_still_queues_a_files_only_backup_if_the_dump_binary_is_missing(): void
    {
        Queue::fake();
        $this->withMissingDumpBinary();
        $this->actingAs(User::factory()->create());

        Livewire::test(Backups::class)->call('create', BackupType::ONLY_FILES->value);

        Queue::assertPushed(CreateBackupJob::class);
    }

    #[Test]
    public function it_shows_icon_only_download_and_delete_actions(): void
    {
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(BackupListRecords::class)->instance();

        // Guard against the plugin's equally named Livewire component being rendered instead
        $this->assertInstanceOf(BackupListRecords::class, $component);
        foreach ($component->getTable()->getRecordActions() as $action) {
            $this->assertTrue($action->isIconButton(), "{$action->getName()} is not an icon button");
        }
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
