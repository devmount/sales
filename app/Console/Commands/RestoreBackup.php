<?php

namespace App\Console\Commands;

use App\Services\BackupRestoreService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Restore a backup from the command line, e.g. if the app is unusable after a failed restore in the browser
 */
class RestoreBackup extends Command
{
    protected $signature = 'backup:restore
        {path : Path of the archive on the backups disk, as shown on the backups page}
        {--password : Ask for the archive password instead of using the configured one}
        {--allow-newer : Allow restoring a backup created with a newer app version}
        {--force : Restore without confirmation}';

    protected $description = 'Replace database and/or files with the content of a backup, after creating a safety backup';

    public function handle(): int
    {
        $path = $this->argument('path');
        if (!Storage::disk('backups')->exists($path)) {
            $this->error("Backup $path not found on the backups disk.");
            return self::FAILURE;
        }
        // Asked for instead of passed as option value, so it doesn't end up in the shell history
        $password = $this->option('password') ? $this->secret('Archive password') : null;
        if (!$this->option('force') && !$this->confirm("Replace the current data with backup $path?")) {
            return self::FAILURE;
        }

        try {
            $safetyBackup = BackupRestoreService::restore($path, $password, $this->option('allow-newer'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $this->info("Backup restored, the previous state is saved in $safetyBackup.");
        return self::SUCCESS;
    }
}
