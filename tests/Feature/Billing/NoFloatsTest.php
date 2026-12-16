<?php

test('no float conversions exist in application money paths', function () {
    $violations = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));
    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $contents = file_get_contents($file->getPathname());
        foreach (['(float)', 'floatval(', 'doubleval('] as $needle) {
            if (str_contains($contents, $needle)) {
                $violations[] = $file->getPathname()." contains {$needle}";
            }
        }
    }

    expect($violations)->toBe([]);
});
