<?php

namespace App\Services;

use App\Enums\BackupType;
use App\Listeners\AddAppVersionToBackup;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use SplFileObject;
use Throwable;
use ZipArchive;

/**
 * Restores the database and files of a backup archive created by spatie/laravel-backup
 */
class BackupRestoreService
{
    // Storage disks and their directory in the backup archive
    private const FILE_DISKS = ['local' => 'private', 'public' => 'public'];

    // Files on these disks are kept when restoring files
    private const KEPT_FILES = ['livewire-tmp', '.gitignore'];

    /**
     * App version a backup archive on the backups disk was created with, readable without password
     */
    public static function archiveVersion(string $path): string
    {
        $zip = self::open($path);
        $version = $zip->getFromName(AddAppVersionToBackup::FILENAME);
        $zip->close();
        if ($version === false) {
            throw new RuntimeException(__('backupRestoreVersionMissing'));
        }
        return trim($version);
    }

    /**
     * Whether a backup archive was created with a newer app version than the installed one
     */
    public static function isFromNewerVersion(string $path): bool
    {
        return version_compare(self::archiveVersion($path), config('app.version'), '>');
    }

    /**
     * Replace the database and/or files with the content of a backup archive on the backups disk
     * Returns the name of the safety backup created before, which holds the previous state
     */
    public static function restore(string $path, ?string $password, bool $allowNewerVersion = false): string
    {
        // Validate everything before anything is changed
        if (self::isFromNewerVersion($path) && !$allowNewerVersion) {
            throw new RuntimeException(__('backupRestoreVersionNewer', [
                'backup' => self::archiveVersion($path),
                'app' => config('app.version'),
            ]));
        }
        set_time_limit(0);
        $directory = self::extract($path, $password ?: config('backup.backup.password'));

        try {
            // Only the parts contained in the archive are replaced, so a database only backup keeps the current files
            $dump = self::dumpFile($directory);
            $type = BackupType::fromParts($dump !== null, self::hasFiles($directory));
            if (!$type) {
                throw new RuntimeException(__('backupRestoreEmpty'));
            }

            $safetyBackup = 'before-restore-' . now()->format('Y-m-d-H-i-s') . '.zip';
            // The safety backup only needs to hold what is replaced
            $safetyOptions = [
                '--filename' => $safetyBackup,
                '--only-db' => !$type->hasFiles(),
                '--only-files' => !$type->hasDb(),
            ];
            if (Artisan::call('backup:run', $safetyOptions) !== 0) {
                throw new RuntimeException(__('backupRestoreSafetyFailed'));
            }

            try {
                Artisan::call('down');
                if ($type->hasDb()) {
                    self::importDump($dump);
                    Artisan::call('migrate', ['--force' => true]);
                }
                if ($type->hasFiles()) {
                    self::restoreFiles($directory);
                }
            } catch (Throwable $e) {
                throw new RuntimeException(
                    __('backupRestoreFailed', ['error' => $e->getMessage(), 'backup' => $safetyBackup]),
                    previous: $e,
                );
            } finally {
                Artisan::call('up');
            }
        } finally {
            File::deleteDirectory($directory);
        }

        return $safetyBackup;
    }

    /**
     * Open a backup archive on the backups disk
     */
    private static function open(string $path): ZipArchive
    {
        $zip = new ZipArchive();
        if ($zip->open(Storage::disk('backups')->path($path), ZipArchive::RDONLY) !== true) {
            throw new RuntimeException(__('backupRestoreUnreadable'));
        }
        return $zip;
    }

    /**
     * Extract database dumps and files of a backup archive into a new temporary directory and return its path
     */
    private static function extract(string $path, ?string $password): string
    {
        $zip = self::open($path);
        if (filled($password)) {
            $zip->setPassword($password);
        }
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match('#^(db-dumps|' . implode('|', self::FILE_DISKS) . ')/.+[^/]$#', $name)) {
                $entries[] = $name;
            }
        }
        if (empty($entries)) {
            $zip->close();
            throw new RuntimeException(__('backupRestoreEmpty'));
        }
        $directory = storage_path('app/backup-temp/restore-' . uniqid());
        File::ensureDirectoryExists($directory);
        // Extracting fails for encrypted entries if the password is missing or wrong
        $extracted = $zip->extractTo($directory, $entries);
        $zip->close();
        if (!$extracted) {
            File::deleteDirectory($directory);
            throw new RuntimeException(__('backupRestoreWrongPassword'));
        }
        return $directory;
    }

    /**
     * The single SQL dump of an extracted backup, which must not need the mysql client (no DELIMITER blocks)
     * Null for a files only backup without dump
     */
    private static function dumpFile(string $directory): ?string
    {
        $dumps = File::glob("$directory/db-dumps/*.sql");
        if (empty($dumps)) {
            return null;
        }
        if (count($dumps) > 1) {
            throw new RuntimeException(__('backupRestoreInvalidDump'));
        }
        foreach (new SplFileObject($dumps[0]) as $line) {
            if (str_starts_with($line, 'DELIMITER ')) {
                throw new RuntimeException(__('backupRestoreInvalidDump'));
            }
        }
        return $dumps[0];
    }

    /**
     * Whether an extracted backup contains files of the storage disks, false for a database only backup
     */
    private static function hasFiles(string $directory): bool
    {
        foreach (self::FILE_DISKS as $folder) {
            if (File::isDirectory("$directory/$folder")) {
                return true;
            }
        }
        return false;
    }

    /**
     * Replace the database with an SQL dump, executed statement by statement to keep memory and packets small
     * Splitting at lines ending with ";" is safe, as MysqlDumper and mysqldump escape line breaks inside values
     */
    private static function importDump(string $file): void
    {
        Schema::dropAllTables();
        $statement = '';
        foreach (new SplFileObject($file) as $line) {
            $statement .= $line;
            if (str_ends_with(rtrim($line), ';')) {
                DB::unprepared($statement);
                $statement = '';
            }
        }
        if (trim($statement) !== '') {
            DB::unprepared($statement);
        }
        if (empty(Schema::getTables())) {
            throw new RuntimeException(__('backupRestoreInvalidDump'));
        }
    }

    /**
     * Replace the files of the storage disks with the extracted files, keeping temporary uploads and gitignore files
     * Disks without a folder in the backup are kept unchanged
     */
    private static function restoreFiles(string $directory): void
    {
        foreach (self::FILE_DISKS as $disk => $folder) {
            if (!File::isDirectory("$directory/$folder")) {
                continue;
            }
            $storage = Storage::disk($disk);
            foreach ($storage->files() as $file) {
                if (!in_array($file, self::KEPT_FILES)) {
                    $storage->delete($file);
                }
            }
            foreach ($storage->directories() as $subdirectory) {
                if (!in_array($subdirectory, self::KEPT_FILES)) {
                    $storage->deleteDirectory($subdirectory);
                }
            }
            foreach (File::allFiles("$directory/$folder", true) as $file) {
                $stream = fopen($file->getPathname(), 'r');
                $storage->writeStream($file->getRelativePathname(), $stream);
                fclose($stream);
            }
        }
    }
}
