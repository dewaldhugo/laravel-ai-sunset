<?php

declare(strict_types=1);

/**
 * Lists the repository's own files, leaving out vendor code and tool output.
 *
 * @return list<string>
 */
function repositoryFiles(): array
{
    $root = dirname(__DIR__);
    $skipped = ['vendor', '.git', 'build', 'node_modules', '.phpunit.cache'];
    $files = [];

    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $file): bool => ! in_array($file->getFilename(), $skipped, true),
    ));

    foreach ($iterator as $file) {
        if ($file->isFile() && ! in_array($file->getExtension(), ['png', 'jpg', 'gif', 'lock'], true)) {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}

it('uses no em dash in any file', function (): void {
    $emDash = "\u{2014}";
    $offenders = array_filter(
        repositoryFiles(),
        static fn (string $path): bool => str_contains((string) file_get_contents($path), $emDash),
    );

    expect(array_values($offenders))->toBe([]);
});

it('finds files to check', function (): void {
    expect(count(repositoryFiles()))->toBeGreaterThan(20);
});
