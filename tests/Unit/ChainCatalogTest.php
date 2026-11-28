<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Catalog\ChainCatalog;
use DewaldHugo\Sunset\Catalog\ModelRecord;
use DewaldHugo\Sunset\Catalog\ModelResolution;
use DewaldHugo\Sunset\Contracts\CatalogSource;
use DewaldHugo\Sunset\Enums\MatchKind;
use DewaldHugo\Sunset\Enums\ResolutionOutcome;

function fakeSource(string $name, ModelResolution $answer): CatalogSource
{
    return new class($name, $answer) implements CatalogSource
    {
        public int $calls = 0;

        public function __construct(private string $name, private ModelResolution $answer) {}

        public function name(): string
        {
            return $this->name;
        }

        public function resolve(string $provider, string $modelId): ModelResolution
        {
            $this->calls++;

            return $this->answer;
        }
    };
}

function found(string $source): ModelResolution
{
    return ModelResolution::found(new ModelRecord('openai', 'gpt-x', source: $source), MatchKind::Exact);
}

it('uses the first source that finds the model', function (): void {
    $first = fakeSource('first', found('first'));
    $second = fakeSource('second', found('second'));

    $resolution = (new ChainCatalog([$first, $second]))->resolve('openai', 'gpt-x');

    expect($resolution->record?->source)->toBe('first')->and($second->calls)->toBe(0);
});

it('passes a miss to the next source', function (): void {
    $chain = new ChainCatalog([fakeSource('first', ModelResolution::notFound()), fakeSource('second', found('second'))]);

    expect($chain->resolve('openai', 'gpt-x')->record?->source)->toBe('second');
});

it('stops at an ambiguous answer', function (): void {
    $second = fakeSource('second', found('second'));
    $chain = new ChainCatalog([fakeSource('first', ModelResolution::ambiguous(['a', 'b'])), $second]);

    $resolution = $chain->resolve('openai', 'gpt-x');

    expect($resolution->outcome)->toBe(ResolutionOutcome::Ambiguous)
        ->and($resolution->candidates)->toBe(['a', 'b'])
        ->and($second->calls)->toBe(0);
});

it('returns not found when no source knows the model', function (): void {
    $chain = new ChainCatalog([fakeSource('a', ModelResolution::notFound()), fakeSource('b', ModelResolution::notFound())]);

    expect($chain->resolve('openai', 'gpt-x')->outcome)->toBe(ResolutionOutcome::NotFound);
});

it('returns not found for an empty chain', function (): void {
    expect((new ChainCatalog([]))->resolve('openai', 'gpt-x')->outcome)->toBe(ResolutionOutcome::NotFound);
});

it('exposes its sources in order', function (): void {
    $a = fakeSource('a', ModelResolution::notFound());
    $b = fakeSource('b', ModelResolution::notFound());

    expect((new ChainCatalog([$a, $b]))->sources())->toBe([$a, $b]);
});
