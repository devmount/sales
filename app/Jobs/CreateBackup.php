<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Spatie\Backup\Config\Config;

/**
 * Create a backup in the background, failures are mailed by spatie/laravel-backup and end up in the failed jobs
 */
class CreateBackup implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;
    public int $tries = 1;

    public function __construct(
        public bool $onlyDb = false,
        public bool $onlyFiles = false,
        public bool $encrypt = true,
    ) {}

    public function handle(): void
    {
        // Spatie encrypts with the password of its Config object, which is built once per request or job
        $password = config('backup.backup.password');
        if (!$this->encrypt) {
            config(['backup.backup.password' => null]);
            app()->forgetInstance(Config::class);
        }
        try {
            $exitCode = Artisan::call('backup:run', [
                '--only-db' => $this->onlyDb,
                '--only-files' => $this->onlyFiles,
                '--timeout' => $this->timeout,
            ]);
        } finally {
            if (!$this->encrypt) {
                config(['backup.backup.password' => $password]);
                app()->forgetInstance(Config::class);
            }
        }
        if ($exitCode !== 0) {
            throw new RuntimeException("The backup command failed with exit code $exitCode.");
        }
    }
}
