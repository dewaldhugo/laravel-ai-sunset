<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

afterEach(function (): void {
    foreach (File::glob(database_path('migrations/*_create_sunset_*_table.php')) as $file) {
        File::delete($file);
    }
});

it('publishes the capture migration together with the usage migration, under one tag', function (): void {
    Artisan::call('vendor:publish', ['--tag' => 'sunset-migrations', '--force' => true]);

    $captures = File::glob(database_path('migrations/*_create_sunset_captures_table.php'));
    $usage = File::glob(database_path('migrations/*_create_sunset_model_usage_table.php'));

    expect($captures)->toHaveCount(1)->and($usage)->toHaveCount(1)
        ->and(File::get($captures[0]))->toContain("'sunset_captures'", "'sunset_capture_skips'", 'subject_hash', 'longText');
});

it('does not run the capture migration by itself', function (): void {
    expect(Schema::hasTable('sunset_captures'))->toBeFalse()->and(Schema::hasTable('sunset_capture_skips'))->toBeFalse();
});

it('creates both tables, with the columns the code writes', function (): void {
    $this->migrateCaptureTables();

    expect(Schema::getColumnListing('sunset_captures'))->toBe([
        'id', 'invocation_id', 'parent_invocation_id', 'agent', 'provider', 'model', 'resolved_model', 'captured_at', 'subject_hash',
        'latency_ms', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'tool_call_count', 'has_structured_output', 'truncated',
        'redaction_count', 'instructions_source', 'schema_version', 'instructions', 'messages', 'tools', 'tool_calls', 'output_schema', 'response',
    ])->and(Schema::getColumnListing('sunset_capture_skips'))->toBe(['id', 'key_hash', 'day', 'agent', 'reason', 'skipped', 'created_at', 'updated_at']);
});

it('has the indexes that prune, forget and the overview need', function (): void {
    $this->migrateCaptureTables();

    $columnsOf = fn (string $table): array => collect(Schema::getIndexes($table))->map(fn (array $index): array => ['columns' => $index['columns'], 'unique' => $index['unique'], 'primary' => $index['primary']])->all();

    $captures = collect($columnsOf('sunset_captures'));
    $skips = collect($columnsOf('sunset_capture_skips'));

    expect($captures->contains(fn (array $i): bool => $i['primary'] && $i['columns'] === ['id']))->toBeTrue()
        ->and($captures->contains(fn (array $i): bool => $i['columns'] === ['captured_at']))->toBeTrue()
        ->and($captures->contains(fn (array $i): bool => $i['columns'] === ['subject_hash']))->toBeTrue()
        ->and($captures->contains(fn (array $i): bool => $i['columns'] === ['invocation_id']))->toBeTrue()
        ->and($captures->contains(fn (array $i): bool => $i['columns'] === ['agent', 'captured_at']))->toBeTrue()
        ->and($skips->contains(fn (array $i): bool => $i['unique'] && $i['columns'] === ['key_hash']))->toBeTrue()
        ->and($skips->contains(fn (array $i): bool => $i['columns'] === ['day']))->toBeTrue();
});

it('holds the content columns as large text that may be empty', function (): void {
    $this->migrateCaptureTables();

    $types = collect(Schema::getColumns('sunset_captures'))->keyBy('name');

    foreach (['instructions', 'messages', 'tools', 'tool_calls', 'output_schema', 'response'] as $column) {
        expect($types[$column]['nullable'])->toBeTrue("{$column} may be empty")->and($types[$column]['type_name'])->toBeIn(['text', 'longtext', 'mediumtext']);
    }
});

it('removes both tables again', function (): void {
    $this->migrateCaptureTables();
    $this->dropCaptureTables();

    expect(Schema::hasTable('sunset_captures'))->toBeFalse()->and(Schema::hasTable('sunset_capture_skips'))->toBeFalse();
});
