<?php

// Runs Laravel's scheduler like `php artisan schedule:run`, for hosters whose cron jobs only accept a PHP script path
// Keep this file outside of public/, so it can't be called via the web

define('LARAVEL_START', microtime(true));

require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';

$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

$status = $kernel->handle(
    $input = new Symfony\Component\Console\Input\ArrayInput(['command' => 'schedule:run']),
    new Symfony\Component\Console\Output\ConsoleOutput(),
);

$kernel->terminate($input, $status);

exit($status);
