<?php

namespace Tests\Feature;

use App\Listeners\AddAppVersionToBackup;
use App\Services\BackupRestoreService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * Artisan, DB and Schema are mocked, so restoring never touches the test database
 */
class BackupRestoreServiceTest extends TestCase
{
    private const DUMP = <<<'SQL'
        -- MariaDB dump
        /*!40101 SET NAMES utf8mb4 */;
        DROP TABLE IF EXISTS `notes`;
        CREATE TABLE `notes` (
          `id` int NOT NULL,
          `text` text
        );
        INSERT INTO `notes` VALUES (1,'a; b'),(2,'line\nbreak;');
        SQL;

    // Artisan commands called during a restore, in order
    private array $commands = [];

    // SQL statements executed during a restore, in order
    private array $statements = [];

    // Options of the safety backup created during a restore
    private array $safetyBackupOptions = [];

    /**
     * Create an AES encrypted backup archive on the faked backups disk and return its path
     */
    private function putArchive(array $entries, ?string $version = '2.13.0', string $password = 'secret'): string
    {
        $path = 'sales-backup/' . uniqid() . '.zip';
        File::ensureDirectoryExists(dirname(Storage::disk('backups')->path($path)));
        $zip = new ZipArchive();
        $zip->open(Storage::disk('backups')->path($path), ZipArchive::CREATE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
            $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
        }
        if ($version !== null) {
            $zip->addFromString(AddAppVersionToBackup::FILENAME, $version);
        }
        $zip->close();
        return $path;
    }

    private function putValidArchive(?string $version = '2.13.0'): string
    {
        return $this->putArchive([
            'db-dumps/mysql-sales.sql' => self::DUMP,
            'private/documents/new.pdf' => 'new document',
            'public/.gitignore' => "*\n",
        ], $version);
    }

    /**
     * Record Artisan commands and SQL statements instead of running them
     */
    private function mockRestore(int $backupExitCode = 0, ?string $importError = null): void
    {
        Artisan::shouldReceive('call')->andReturnUsing(function (string $command, array $options = []) use ($backupExitCode) {
            $this->commands[] = $command;
            if ($command === 'backup:run') {
                $this->safetyBackupOptions = $options;
            }
            return $command === 'backup:run' ? $backupExitCode : 0;
        });
        Schema::shouldReceive('dropAllTables')->andReturnUsing(fn() => $this->commands[] = 'dropAllTables');
        Schema::shouldReceive('getTables')->andReturn([['name' => 'notes']]);
        DB::shouldReceive('unprepared')->andReturnUsing(function (string $sql) use ($importError) {
            if ($importError) {
                throw new RuntimeException($importError);
            }
            $this->statements[] = $sql;
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('backups');
        Storage::fake('local');
        Storage::fake('public');
        config(['app.version' => '2.13.0', 'backup.backup.password' => 'secret']);
    }

    #[Test]
    public function it_reads_the_version_of_an_archive_without_password(): void
    {
        $path = $this->putValidArchive('2.14.0');

        $this->assertSame('2.14.0', BackupRestoreService::archiveVersion($path));
        $this->assertTrue(BackupRestoreService::isFromNewerVersion($path));
        $this->assertFalse(BackupRestoreService::isFromNewerVersion($this->putValidArchive('2.12.0')));
    }

    #[Test]
    public function it_restores_database_and_files(): void
    {
        $this->mockRestore();
        Storage::disk('local')->put('old.pdf', 'old document');
        Storage::disk('local')->put('livewire-tmp/upload.zip', 'upload');

        $safetyBackup = BackupRestoreService::restore($this->putValidArchive(), null);

        $this->assertStringStartsWith('before-restore-', $safetyBackup);
        $this->assertSame(['backup:run', 'down', 'dropAllTables', 'migrate', 'up'], $this->commands);
        $this->assertSame(
            ['--filename' => $safetyBackup, '--only-db' => false, '--only-files' => false],
            $this->safetyBackupOptions,
        );
        // Statements are split at line ends only, so semicolons and escaped line breaks inside values are kept
        $this->assertCount(4, $this->statements);
        $this->assertStringContainsString("(1,'a; b'),(2,'line\\nbreak;');", $this->statements[3]);
        Storage::disk('local')->assertMissing('old.pdf');
        Storage::disk('local')->assertExists('livewire-tmp/upload.zip');
        $this->assertSame('new document', Storage::disk('local')->get('documents/new.pdf'));
        Storage::disk('public')->assertExists('.gitignore');
        $this->assertEmpty(File::glob(storage_path('app/backup-temp/restore-*')));
    }

    #[Test]
    public function it_keeps_the_files_when_restoring_a_database_only_backup(): void
    {
        $this->mockRestore();
        Storage::disk('local')->put('documents/current.pdf', 'current document');

        BackupRestoreService::restore($this->putArchive(['db-dumps/mysql-sales.sql' => self::DUMP]), null);

        $this->assertSame(['backup:run', 'down', 'dropAllTables', 'migrate', 'up'], $this->commands);
        $this->assertTrue($this->safetyBackupOptions['--only-db']);
        $this->assertFalse($this->safetyBackupOptions['--only-files']);
        Storage::disk('local')->assertExists('documents/current.pdf');
    }

    #[Test]
    public function it_keeps_the_database_when_restoring_a_files_only_backup(): void
    {
        $this->mockRestore();
        Storage::disk('local')->put('documents/current.pdf', 'current document');

        BackupRestoreService::restore($this->putArchive(['private/documents/new.pdf' => 'new document']), null);

        $this->assertSame(['backup:run', 'down', 'up'], $this->commands);
        $this->assertFalse($this->safetyBackupOptions['--only-db']);
        $this->assertTrue($this->safetyBackupOptions['--only-files']);
        $this->assertSame([], $this->statements);
        Storage::disk('local')->assertMissing('documents/current.pdf');
        $this->assertSame('new document', Storage::disk('local')->get('documents/new.pdf'));
    }

    #[Test]
    public function it_keeps_a_disk_without_folder_in_the_backup(): void
    {
        $this->mockRestore();
        Storage::disk('public')->put('signature.png', 'current signature');

        BackupRestoreService::restore($this->putArchive(['private/documents/new.pdf' => 'new document']), null);

        Storage::disk('public')->assertExists('signature.png');
        $this->assertSame('new document', Storage::disk('local')->get('documents/new.pdf'));
    }

    #[Test]
    public function it_rejects_a_backup_without_dump_and_files_without_changing_anything(): void
    {
        $this->mockRestore();

        try {
            BackupRestoreService::restore($this->putArchive(['other.txt' => 'other']), null);
            $this->fail('No exception thrown');
        } catch (RuntimeException $e) {
            $this->assertSame(__('backupRestoreEmpty'), $e->getMessage());
        }
        $this->assertSame([], $this->commands);
    }

    #[Test]
    public function it_rejects_a_backup_from_a_newer_version(): void
    {
        $this->mockRestore();

        try {
            BackupRestoreService::restore($this->putValidArchive('2.14.0'), null);
            $this->fail('No exception thrown');
        } catch (RuntimeException $e) {
            $this->assertSame(__('backupRestoreVersionNewer', ['backup' => '2.14.0', 'app' => '2.13.0']), $e->getMessage());
        }
        $this->assertSame([], $this->commands);
    }

    #[Test]
    public function it_restores_a_backup_from_a_newer_version_if_allowed(): void
    {
        $this->mockRestore();

        BackupRestoreService::restore($this->putValidArchive('2.14.0'), null, allowNewerVersion: true);

        $this->assertContains('dropAllTables', $this->commands);
    }

    #[Test]
    public function it_rejects_a_backup_without_version(): void
    {
        $this->mockRestore();

        $this->expectExceptionMessage(__('backupRestoreVersionMissing'));

        BackupRestoreService::restore($this->putValidArchive(null), null);
    }

    #[Test]
    public function it_rejects_a_wrong_password_without_changing_anything(): void
    {
        $this->mockRestore();

        try {
            BackupRestoreService::restore($this->putValidArchive(), 'wrong');
            $this->fail('No exception thrown');
        } catch (RuntimeException $e) {
            $this->assertSame(__('backupRestoreWrongPassword'), $e->getMessage());
        }
        $this->assertSame([], $this->commands);
        $this->assertEmpty(File::glob(storage_path('app/backup-temp/restore-*')));
    }

    #[Test]
    public function it_rejects_a_dump_with_delimiter_blocks_without_changing_anything(): void
    {
        $this->mockRestore();
        $path = $this->putArchive(['db-dumps/mysql-sales.sql' => "DELIMITER ;;\nCREATE TRIGGER x;;\nDELIMITER ;\n"]);

        try {
            BackupRestoreService::restore($path, null);
            $this->fail('No exception thrown');
        } catch (RuntimeException $e) {
            $this->assertSame(__('backupRestoreInvalidDump'), $e->getMessage());
        }
        $this->assertSame([], $this->commands);
    }

    #[Test]
    public function it_changes_nothing_if_the_safety_backup_fails(): void
    {
        $this->mockRestore(backupExitCode: 1);

        $this->expectExceptionMessage(__('backupRestoreSafetyFailed'));

        try {
            BackupRestoreService::restore($this->putValidArchive(), null);
        } finally {
            $this->assertSame(['backup:run'], $this->commands);
        }
    }

    #[Test]
    public function it_names_the_safety_backup_and_leaves_maintenance_mode_if_the_import_fails(): void
    {
        $this->mockRestore(importError: 'syntax error');

        try {
            BackupRestoreService::restore($this->putValidArchive(), null);
            $this->fail('No exception thrown');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('syntax error', $e->getMessage());
            $this->assertStringContainsString('before-restore-', $e->getMessage());
        }
        $this->assertSame('up', end($this->commands));
    }
}
