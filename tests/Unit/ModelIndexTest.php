<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Catalog\ModelIdNormalizer;
use DewaldHugo\Sunset\Catalog\ModelIndex;
use DewaldHugo\Sunset\Catalog\ModelRecord;
use DewaldHugo\Sunset\Enums\MatchKind;
use DewaldHugo\Sunset\Enums\ResolutionOutcome;

/**
 * @param  list<ModelRecord>  $records
 */
function indexOf(array $records): ModelIndex
{
    return new ModelIndex(new ModelIdNormalizer, $records);
}

function rec(string $provider, string $id, ?string $retires = null, array $aliases = [], ?float $input = 1.0): ModelRecord
{
    return new ModelRecord(
        provider: $provider,
        modelId: $id,
        aliases: $aliases,
        deprecationDate: $retires === null ? null : ModelRecord::parseDate($retires),
        inputPerMillion: $input,
        source: 'test',
    );
}

it('finds an exact id', function (): void {
    $resolution = indexOf([rec('openai', 'gpt-4o', '2027-01-14')])->resolve('openai', 'gpt-4o');

    expect($resolution->isFound())->toBeTrue()
        ->and($resolution->record?->modelId)->toBe('gpt-4o')
        ->and($resolution->match)->toBe(MatchKind::Exact);
});

it('ignores case and a provider prefix', function (): void {
    $index = indexOf([rec('gemini', 'gemini-2.5-pro')]);

    expect($index->resolve('gemini', 'GEMINI/Gemini-2.5-Pro')->isFound())->toBeTrue();
});

it('does not match across providers', function (): void {
    $resolution = indexOf([rec('openai', 'gpt-4o')])->resolve('anthropic', 'gpt-4o');

    expect($resolution->outcome)->toBe(ResolutionOutcome::NotFound);
});

it('finds a model by alias', function (): void {
    $resolution = indexOf([rec('openai', 'my-fine-tune-v2', aliases: ['my-fine-tune'])])->resolve('openai', 'my-fine-tune');

    expect($resolution->record?->modelId)->toBe('my-fine-tune-v2')->and($resolution->match)->toBe(MatchKind::Exact);
});

it('maps an undated alias to the only dated snapshot', function (): void {
    $resolution = indexOf([rec('anthropic', 'claude-haiku-4-5-20251001', '2027-10-15')])->resolve('anthropic', 'claude-haiku-4-5');

    expect($resolution->isFound())->toBeTrue()
        ->and($resolution->record?->modelId)->toBe('claude-haiku-4-5-20251001')
        ->and($resolution->match)->toBe(MatchKind::Normalized);
});

it('reports an undated alias as ambiguous when snapshots differ', function (): void {
    $index = indexOf([
        rec('openai', 'gpt-4o-2024-05-13', '2026-06-01'),
        rec('openai', 'gpt-4o-2024-08-06', '2027-02-01'),
    ]);

    $resolution = $index->resolve('openai', 'gpt-4o');

    expect($resolution->outcome)->toBe(ResolutionOutcome::Ambiguous)
        ->and($resolution->record)->toBeNull()
        ->and($resolution->candidates)->toBe(['gpt-4o-2024-05-13', 'gpt-4o-2024-08-06']);
});

it('accepts an undated alias when all snapshots carry the same facts', function (): void {
    $index = indexOf([
        rec('openai', 'gpt-4o-2024-05-13', '2027-01-01'),
        rec('openai', 'gpt-4o-2024-08-06', '2027-01-01'),
    ]);

    expect($index->resolve('openai', 'gpt-4o')->isFound())->toBeTrue();
});

it('prefers an exact undated record over dated snapshots', function (): void {
    $index = indexOf([
        rec('openai', 'gpt-4o', '2027-01-14'),
        rec('openai', 'gpt-4o-2024-08-06', '2027-02-01'),
    ]);

    $resolution = $index->resolve('openai', 'gpt-4o');

    expect($resolution->record?->deprecationDate?->format('Y-m-d'))->toBe('2027-01-14')->and($resolution->match)->toBe(MatchKind::Exact);
});

it('does not match a dated id to a different snapshot', function (): void {
    $index = indexOf([rec('openai', 'gpt-4o-2024-08-06', '2027-02-01')]);

    expect($index->resolve('openai', 'gpt-4o-2024-05-13')->outcome)->toBe(ResolutionOutcome::NotFound);
});

it('does not match a dated id to an undated record', function (): void {
    $index = indexOf([rec('openai', 'gpt-4o', '2027-01-14')]);

    expect($index->resolve('openai', 'gpt-4o-2024-08-06')->outcome)->toBe(ResolutionOutcome::NotFound);
});

it('does not resolve a latest alias that the catalog does not list', function (): void {
    $index = indexOf([rec('anthropic', 'claude-3-5-haiku-20241022', '2026-12-01')]);

    expect($index->resolve('anthropic', 'claude-3-5-haiku-latest')->outcome)->toBe(ResolutionOutcome::NotFound);
});

it('resolves a latest alias that the catalog lists explicitly', function (): void {
    $index = indexOf([rec('anthropic', 'claude-3-5-haiku-latest', '2026-12-01')]);

    expect($index->resolve('anthropic', 'claude-3-5-haiku-latest')->isFound())->toBeTrue();
});

it('resolves a bedrock id with a region prefix to the record without one', function (): void {
    $index = indexOf([rec('bedrock', 'anthropic.claude-3-5-sonnet-20241022-v2:0', '2026-11-13')]);

    $resolution = $index->resolve('bedrock', 'eu.anthropic.claude-3-5-sonnet-20241022-v2:0');

    expect($resolution->isFound())->toBeTrue()->and($resolution->match)->toBe(MatchKind::Normalized);
});

it('prefers the record that has the region prefix when both exist', function (): void {
    $index = indexOf([
        rec('bedrock', 'anthropic.claude-3-haiku-20240307-v1:0', '2027-01-01'),
        rec('bedrock', 'us.anthropic.claude-3-haiku-20240307-v1:0', '2026-06-01'),
    ]);

    $resolution = $index->resolve('bedrock', 'us.anthropic.claude-3-haiku-20240307-v1:0');

    expect($resolution->record?->deprecationDate?->format('Y-m-d'))->toBe('2026-06-01')->and($resolution->match)->toBe(MatchKind::Exact);
});

it('collapses duplicate records that carry the same facts', function (): void {
    $index = indexOf([
        rec('together_ai', 'Vendor/Model', '2027-01-01'),
        rec('together_ai', 'vendor/model', '2027-01-01'),
    ]);

    expect($index->resolve('together_ai', 'vendor/model')->isFound())->toBeTrue();
});

it('reports records that differ only by case as ambiguous when their facts differ', function (): void {
    $index = indexOf([
        rec('together_ai', 'Vendor/Model', '2027-01-01'),
        rec('together_ai', 'vendor/model', '2027-06-01'),
    ]);

    expect($index->resolve('together_ai', 'VENDOR/MODEL')->outcome)->toBe(ResolutionOutcome::Ambiguous);
});

it('returns the record whose id matches the case of the request when facts are equal', function (): void {
    $index = indexOf([
        rec('together_ai', 'vendor/model', '2027-01-01'),
        rec('together_ai', 'Vendor/Model', '2027-01-01'),
    ]);

    expect($index->resolve('together_ai', 'Vendor/Model')->record?->modelId)->toBe('Vendor/Model');
});

it('returns not found for an empty index', function (): void {
    expect(indexOf([])->resolve('openai', 'gpt-4o')->outcome)->toBe(ResolutionOutcome::NotFound);
});

it('lets records be added after construction', function (): void {
    $index = indexOf([]);
    $index->add(rec('openai', 'gpt-4o'));

    expect($index->resolve('openai', 'gpt-4o')->isFound())->toBeTrue();
});
