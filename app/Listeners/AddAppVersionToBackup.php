<?php

namespace App\Listeners;

use RuntimeException;
use Spatie\Backup\Events\BackupZipWasCreated;
use ZipArchive;

/**
 * Add the app version to every backup archive, so a restore can detect backups from a newer version
 */
class AddAppVersionToBackup
{
    public const FILENAME = 'app-version.txt';

    public function handle(BackupZipWasCreated $event): void
    {
        $zip = new ZipArchive();
        if ($zip->open($event->pathToZip) !== true) {
            throw new RuntimeException("Could not open backup archive {$event->pathToZip}.");
        }
        $zip->addFromString(self::FILENAME, config('app.version'));
        $zip->close();
    }
}
