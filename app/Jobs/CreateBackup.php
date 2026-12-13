<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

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
    ) {}

    public function handle(): void
    {
        $exitCode = Artisan::call('backup:run', [
            '--only-db' => $this->onlyDb,
            '--only-files' => $this->onlyFiles,
            '--timeout' => $this->timeout,
        ]);
        if ($exitCode !== 0) {
            throw new RuntimeException("The backup command failed with exit code $exitCode.");
        }
    }
}
