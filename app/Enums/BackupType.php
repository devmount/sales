<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Content of a backup archive: the database dump, the files of the storage disks or both
 */
enum BackupType: string implements HasLabel
{
    case OnlyDb = 'only-db';
    case OnlyFiles = 'only-files';
    case DbAndFiles = 'db-and-files';

    /**
     * Type of a backup with the given parts, null if it has neither
     */
    public static function fromParts(bool $hasDb, bool $hasFiles): ?self
    {
        return match (true) {
            $hasDb && $hasFiles => self::DbAndFiles,
            $hasDb => self::OnlyDb,
            $hasFiles => self::OnlyFiles,
            default => null,
        };
    }

    public function hasDb(): bool
    {
        return $this !== self::OnlyFiles;
    }

    public function hasFiles(): bool
    {
        return $this !== self::OnlyDb;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::OnlyDb => __('backupOnlyDb'),
            self::OnlyFiles => __('backupOnlyFiles'),
            self::DbAndFiles => __('backupDbAndFiles'),
        };
    }

    /**
     * What restoring a backup of this type replaces, as part of a sentence
     */
    public function getRestoredContent(): string
    {
        return match ($this) {
            self::OnlyDb => __('backupRestoreContentDb'),
            self::OnlyFiles => __('backupRestoreContentFiles'),
            self::DbAndFiles => __('backupRestoreContentDbAndFiles'),
        };
    }
}
