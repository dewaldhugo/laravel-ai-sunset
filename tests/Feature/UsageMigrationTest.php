<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->published = [];
});

afterEach(function (): void {
    foreach (File::glob(database_path('migrations/*_create_sunset_model_usage_table.php')) as $file) {
        File::delete($file);
    }
});

it('publishes the migration with the tag the docs name', function (): void {
    Artisan::call('vendor:publish', ['--tag' => 'sunset-migrations', '--force' => true]);

    $files = File::glob(database_path('migrations/*_create_sunset_model_usage_table.php'));

    expect($files)->toHaveCount(1)
        ->and(File::get($files[0]))->toContain("'sunset_model_usage'")->toContain('key_hash')->toContain('not_found_failures');
});

it('creates and removes the table, with a unique key hash and the columns the code writes', function (): void {
    $this->migrateUsageTable();

    expect(Schema::hasTable('sunset_model_usage'))->toBeTrue()
        ->and(Schema::getColumnListing('sunset_model_usage'))->toBe([
            'id', 'key_hash', 'day', 'provider', 'model', 'resolved_model', 'agent',
            'requests', 'failures', 'not_found_failures', 'created_at', 'updated_at',
        ]);

    $indexes = collect(Schema::getIndexes('sunset_model_usage'));

    expect($indexes->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['key_hash']))->toBeTrue()
        ->and($indexes->contains(fn (array $index): bool => $index['columns'] === ['day']))->toBeTrue();

    $this->dropUsageTable();

    expect(Schema::hasTable('sunset_model_usage'))->toBeFalse();
});

it('does not run the migration by itself', function (): void {
    expect(Schema::hasTable('sunset_model_usage'))->toBeFalse();
});
