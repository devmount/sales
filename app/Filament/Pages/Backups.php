<?php

namespace App\Filament\Pages;

use Filament\Notifications\Notification;
use ShuvroRoy\FilamentSpatieLaravelBackup\Enums\BackupType;
use ShuvroRoy\FilamentSpatieLaravelBackup\Pages\Backups as BaseBackups;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Backup page of the plugin, checking for the database dump binary before queueing a backup that would fail anyway
 * Uses an own view to adjust the table actions and button colors
 */
class Backups extends BaseBackups
{
    protected string $view = 'filament.pages.backups';

    public function create(string $type = BackupType::DATABASE_AND_FILES->value): void
    {
        if ($type !== BackupType::ONLY_FILES->value && ($binary = self::missingDumpBinary())) {
            $this->dispatch('close-modal', id: 'backup-option');
            Notification::make()
                ->title(__('backupDumpBinaryMissing', ['binary' => $binary]))
                ->danger()
                ->persistent()
                ->send();
            return;
        }

        parent::create($type);
    }

    /**
     * Name of the dump binary of a backed up database connection that can't be found, null if all are available
     */
    public static function missingDumpBinary(): ?string
    {
        foreach (config('backup.backup.source.databases') as $name) {
            $connection = config("database.connections.$name");
            // Same binaries spatie/db-dumper uses, other drivers aren't checked
            $binary = match ($connection['driver'] ?? null) {
                'mysql' => 'mysqldump',
                'mariadb' => 'mariadb-dump',
                default => null,
            };
            if (!$binary) {
                continue;
            }
            $path = $connection['dump']['dump_binary_path'] ?? null;
            $found = $path
                ? is_executable(rtrim($path, '/') . '/' . $binary)
                : (new ExecutableFinder())->find($binary) !== null;
            if (!$found) {
                return $binary;
            }
        }
        return null;
    }
}
