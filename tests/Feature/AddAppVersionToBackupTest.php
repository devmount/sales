<?php

namespace Tests\Feature;

use App\Listeners\AddAppVersionToBackup;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Backup\Events\BackupZipWasCreated;
use Tests\TestCase;
use ZipArchive;

class AddAppVersionToBackupTest extends TestCase
{
    #[Test]
    public function it_adds_the_app_version_to_a_backup_archive(): void
    {
        config(['app.version' => '1.2.3']);
        $path = sys_get_temp_dir() . '/' . uniqid('backup-') . '.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('db-dumps/mysql-sales.sql', 'dump');
        $zip->close();

        (new AddAppVersionToBackup())->handle(new BackupZipWasCreated($path));

        $zip->open($path);
        $this->assertSame('1.2.3', $zip->getFromName(AddAppVersionToBackup::FILENAME));
        $this->assertSame('dump', $zip->getFromName('db-dumps/mysql-sales.sql'));
        $zip->close();
        unlink($path);
    }

    #[Test]
    public function it_is_registered_for_created_backup_archives(): void
    {
        Event::fake();

        Event::assertListening(BackupZipWasCreated::class, AddAppVersionToBackup::class);
    }
}
