<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

arch()->preset()->php();
arch()->preset()->security();
arch()->preset()->laravel();
arch()->expect('App')
    ->classes()->not->toBeFinal()
    ->classes()->not->toHavePrivateMethods()
    ->toUseStrictTypes();

test('every project php file declares strict types', function () {
    $missing = collect(['app', 'bootstrap', 'config', 'database', 'lang', 'public', 'routes', 'scripts', 'tests'])
        ->flatMap(fn (string $dir) => File::allFiles(base_path($dir)))
        ->filter(fn ($file) => $file->getExtension() === 'php')
        ->reject(fn ($file) => str_contains($file->getPathname(), '/bootstrap/cache/'))
        ->reject(fn ($file) => str_contains($file->getContents(), 'declare(strict_types=1);'))
        ->map(fn ($file) => str_replace(base_path().'/', '', $file->getPathname()));

    expect($missing)->toBeEmpty();
});
