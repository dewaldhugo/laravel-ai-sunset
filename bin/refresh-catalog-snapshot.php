#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Rewrites the bundled catalog snapshot (resources/catalog/litellm-snapshot.json).
 *
 * This is a maintainer script. It is for the package repository, not for apps.
 * Apps refresh their own cache with `php artisan sunset:catalog:refresh`.
 *
 * Usage:
 *   php bin/refresh-catalog-snapshot.php            Download the current LiteLLM list.
 *   php bin/refresh-catalog-snapshot.php --from=FILE Use a local copy of the list instead.
 */

use DewaldHugo\Sunset\Catalog\LiteLlmMapper;

require __DIR__.'/../vendor/autoload.php';

$url = 'https://raw.githubusercontent.com/BerriAI/litellm/main/model_prices_and_context_window.json';
$target = __DIR__.'/../resources/catalog/litellm-snapshot.json';

$from = null;

foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--from=')) {
        $from = substr($argument, strlen('--from='));
    } else {
        fwrite(STDERR, "Unknown option: {$argument}\n");
        exit(2);
    }
}

$body = $from !== null ? @file_get_contents($from) : @file_get_contents($url, false, stream_context_create([
    'http' => ['timeout' => 60, 'user_agent' => 'laravel-ai-sunset'],
]));

if ($body === false) {
    fwrite(STDERR, 'Could not read the LiteLLM list from '.($from ?? $url).".\n");
    exit(1);
}

$raw = json_decode($body, true);

if (! is_array($raw)) {
    fwrite(STDERR, "The LiteLLM list is not valid JSON.\n");
    exit(1);
}

$mapper = new LiteLlmMapper;
$trimmed = $mapper->trim($raw);

if (count($trimmed) < 100) {
    fwrite(STDERR, 'Only '.count($trimmed)." text models were found. This looks wrong, so the snapshot was not changed.\n");
    exit(1);
}

$snapshot = $mapper->encodeSnapshot($trimmed, [
    'source' => LiteLlmMapper::SOURCE_URL,
    'generated_at' => gmdate('Y-m-d'),
    'models' => count($trimmed),
    'note' => 'Text models only, with the fields Sunset uses. Prices are dollars per token. Made by bin/refresh-catalog-snapshot.php.',
]);

file_put_contents($target, $snapshot);

printf("Wrote %d models (%.2f MB) to %s\n", count($trimmed), strlen($snapshot) / 1048576, realpath($target));
