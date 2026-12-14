<?php

use App\Enums\BackupType;

it('derives the type from the contained parts', function (bool $hasDb, bool $hasFiles, ?BackupType $type) {
    expect(BackupType::fromParts($hasDb, $hasFiles))->toBe($type);
})->with([
    'db and files' => [true, true, BackupType::DbAndFiles],
    'only db' => [true, false, BackupType::OnlyDb],
    'only files' => [false, true, BackupType::OnlyFiles],
    'nothing' => [false, false, null],
]);

it('knows which parts it contains', function () {
    foreach (BackupType::cases() as $type) {
        expect(BackupType::fromParts($type->hasDb(), $type->hasFiles()))->toBe($type);
    }
});

it('has translated labels and restored contents', function (string $locale) {
    app()->setLocale($locale);

    foreach (BackupType::cases() as $type) {
        expect($type->getLabel())->not->toStartWith('backup')
            ->and($type->getRestoredContent())->not->toStartWith('backup');
    }
})->with(['en', 'de']);
