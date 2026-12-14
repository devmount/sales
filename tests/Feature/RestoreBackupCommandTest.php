<?php

namespace Tests\Feature;

use App\Listeners\AddAppVersionToBackup;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ZipArchive;

/**
 * Restores files only backups, which run the real restore without touching the test database
 */
class RestoreBackupCommandTest extends TestCase
{
    /**
     * Create an AES encrypted files only backup archive on the faked backups disk and return its path
     */
    private function putArchive(string $version = '2.13.0'): string
    {
        $path = config('backup.backup.name') . '/' . uniqid() . '.zip';
        File::ensureDirectoryExists(dirname(Storage::disk('backups')->path($path)));
        $zip = new ZipArchive();
        $zip->open(Storage::disk('backups')->path($path), ZipArchive::CREATE);
        $zip->addFromString('private/documents/new.pdf', 'new document');
        $zip->setEncryptionName('private/documents/new.pdf', ZipArchive::EM_AES_256, 'secret');
        $zip->addFromString(AddAppVersionToBackup::FILENAME, $version);
        $zip->close();
        return $path;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('backups');
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->put('documents/current.pdf', 'current document');
        // The safety backup must contain the faked disks instead of the real storage
        config([
            'app.version' => '2.13.0',
            'backup.backup.password' => 'secret',
            'backup.backup.source.files.include' => [Storage::disk('local')->path(''), Storage::disk('public')->path('')],
        ]);
    }

    #[Test]
    public function it_restores_a_backup_and_names_the_safety_backup(): void
    {
        $this->artisan('backup:restore', ['path' => $this->putArchive(), '--force' => true])
            ->expectsOutputToContain('before-restore-')
            ->assertSuccessful();

        Storage::disk('local')->assertMissing('documents/current.pdf');
        $this->assertSame('new document', Storage::disk('local')->get('documents/new.pdf'));
        // The restored archive and the safety backup
        $this->assertCount(2, Storage::disk('backups')->files(config('backup.backup.name')));
    }

    #[Test]
    public function it_changes_nothing_without_confirmation(): void
    {
        $path = $this->putArchive();

        $this->artisan('backup:restore', ['path' => $path])
            ->expectsConfirmation("Replace the current data with backup $path?", 'no')
            ->assertFailed();

        Storage::disk('local')->assertExists('documents/current.pdf');
    }

    #[Test]
    public function it_fails_for_a_missing_backup(): void
    {
        $this->artisan('backup:restore', ['path' => 'Sales/missing.zip', '--force' => true])
            ->expectsOutputToContain('Sales/missing.zip not found')
            ->assertFailed();
    }

    #[Test]
    public function it_shows_why_a_restore_was_rejected(): void
    {
        $this->artisan('backup:restore', ['path' => $this->putArchive('99.0.0'), '--force' => true])
            ->expectsOutputToContain(__('backupRestoreVersionNewer', ['backup' => '99.0.0', 'app' => '2.13.0']))
            ->assertFailed();

        Storage::disk('local')->assertExists('documents/current.pdf');
    }

    #[Test]
    public function it_asks_for_the_password_if_requested(): void
    {
        $this->artisan('backup:restore', ['path' => $this->putArchive(), '--password' => true, '--force' => true])
            ->expectsQuestion('Archive password', 'wrong')
            ->expectsOutputToContain(__('backupRestoreWrongPassword'))
            ->assertFailed();

        Storage::disk('local')->assertExists('documents/current.pdf');
    }
}
