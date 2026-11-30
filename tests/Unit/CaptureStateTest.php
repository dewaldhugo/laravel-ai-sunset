<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Capture\CaptureState;
use DewaldHugo\Sunset\Capture\PendingCapture;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

function pending(float $createdAt = 1000.0, bool $sampled = true): PendingCapture
{
    return new PendingCapture('App\Agent', $sampled, $createdAt, $createdAt);
}

it('remembers a run until it is taken', function (): void {
    $state = new CaptureState;
    $run = pending();

    $state->begin('a', $run);

    expect($state->get('a'))->toBe($run)->and($state->count())->toBe(1)->and($state->take('a'))->toBe($run)->and($state->get('a'))->toBeNull()->and($state->count())->toBe(0);
});

it('returns null for a run that is not remembered, and for a second take', function (): void {
    $state = new CaptureState;

    expect($state->get('nope'))->toBeNull()->and($state->take('nope'))->toBeNull();

    $state->begin('a', pending());
    $state->take('a');

    expect($state->take('a'))->toBeNull();
});

it('replaces a run that begins again with the same id, without growing', function (): void {
    $state = new CaptureState;

    $state->begin('a', pending());
    $state->begin('a', pending());

    expect($state->count())->toBe(1);
});

it('never remembers more than 256 runs, however many start and never end', function (): void {
    $state = new CaptureState;

    foreach (range(1, 5000) as $number) {
        $state->begin("run-{$number}", pending(1000.0 + $number / 1000));
    }

    expect($state->count())->toBe(CaptureState::MAX_ENTRIES)->and(CaptureState::MAX_ENTRIES)->toBe(256);
});

it('drops the oldest runs first when it is full', function (): void {
    $state = new CaptureState;

    foreach (range(1, 300) as $number) {
        $state->begin("run-{$number}", pending());
    }

    expect($state->get('run-1'))->toBeNull()->and($state->get('run-44'))->toBeNull()->and($state->get('run-45'))->not->toBeNull()->and($state->get('run-300'))->not->toBeNull();
});

it('forgets runs that are older than 15 minutes when a new run begins', function (): void {
    $state = new CaptureState;

    $state->begin('old', pending(1000.0));
    $state->begin('recent', pending(1800.0));

    expect($state->count())->toBe(2);

    $state->begin('new', pending(1000.0 + CaptureState::MAX_AGE + 1));

    expect($state->get('old'))->toBeNull()->and($state->get('recent'))->not->toBeNull()->and($state->get('new'))->not->toBeNull();
});

it('keeps a run that is exactly at the age limit', function (): void {
    $state = new CaptureState;

    $state->begin('edge', pending(1000.0));
    $state->begin('new', pending(1000.0 + CaptureState::MAX_AGE));

    expect($state->get('edge'))->not->toBeNull();
});

it('counts how deep capture is switched off, and never goes below zero', function (): void {
    $state = new CaptureState;

    expect($state->isSuppressed())->toBeFalse();

    $state->suppress();
    $state->suppress();

    expect($state->isSuppressed())->toBeTrue();

    $state->release();

    expect($state->isSuppressed())->toBeTrue();

    $state->release();
    $state->release();
    $state->release();

    expect($state->isSuppressed())->toBeFalse();

    $state->suppress();

    expect($state->isSuppressed())->toBeTrue();
});

it('reads the time from Carbon, so that tests can move it', function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00.250');

    expect(CaptureState::now())->toBe((float) strtotime('2026-11-28 12:00:00') + 0.25);
});
