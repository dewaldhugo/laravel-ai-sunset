<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Usage\UsageEvent;

function baseEvent(array $changes = []): UsageEvent
{
    $values = ['day' => '2026-11-28', 'provider' => 'anthropic', 'model' => 'claude-haiku-4-5', 'resolved' => null, 'agent' => 'App\Agent', ...$changes];

    return UsageEvent::make($values['day'], $values['provider'], $values['model'], $values['resolved'], $values['agent'], requests: 1);
}

it('gives the same key to the same facts', function (): void {
    expect(baseEvent()->keyHash())->toBe(baseEvent()->keyHash())->and(strlen(baseEvent()->keyHash()))->toBe(40);
});

it('gives a different key when any part of the identity changes, the resolved model included', function (string $field, mixed $value): void {
    expect(baseEvent([$field => $value])->keyHash())->not->toBe(baseEvent()->keyHash());
})->with([
    ['day', '2026-11-29'],
    ['provider', 'openai'],
    ['model', 'claude-sonnet-5-5'],
    ['resolved', 'claude-haiku-4-5-20251001'],
    ['agent', 'App\Other'],
    ['agent', null],
]);

it('does not mix up neighbouring values', function (): void {
    $a = baseEvent(['model' => 'ab', 'resolved' => 'c']);
    $b = baseEvent(['model' => 'a', 'resolved' => 'bc']);

    expect($a->keyHash())->not->toBe($b->keyHash());
});

it('treats a resolved model that equals the requested one as none', function (): void {
    expect(baseEvent(['resolved' => 'CLAUDE-HAIKU-4-5'])->resolvedModel)->toBeNull()
        ->and(baseEvent(['resolved' => ''])->resolvedModel)->toBeNull()
        ->and(baseEvent(['resolved' => 'claude-haiku-4-5-20251001'])->resolvedModel)->toBe('claude-haiku-4-5-20251001')
        ->and(baseEvent(['resolved' => 'CLAUDE-HAIKU-4-5'])->keyHash())->toBe(baseEvent()->keyHash());
});

it('cuts long values to the column sizes', function (): void {
    $event = UsageEvent::make('2026-11-28', str_repeat('p', 100), str_repeat('m', 300), str_repeat('r', 300), str_repeat('a', 300), requests: 1);

    expect(strlen($event->provider))->toBe(64)
        ->and(strlen($event->model))->toBe(255)
        ->and(strlen((string) $event->resolvedModel))->toBe(255)
        ->and(strlen((string) $event->agent))->toBe(255);
});

it('lists only counts above zero', function (): void {
    $event = UsageEvent::make('2026-11-28', 'anthropic', 'm', null, null, requests: 2, notFoundFailures: 1);

    expect($event->counts())->toBe(['requests' => 2, 'not_found_failures' => 1]);
});

it('keeps the identity when the counts are replaced', function (): void {
    $event = baseEvent()->withCounts(5, 4, 3);

    expect($event->keyHash())->toBe(baseEvent()->keyHash())->and($event->counts())->toBe(['requests' => 5, 'failures' => 4, 'not_found_failures' => 3]);
});
