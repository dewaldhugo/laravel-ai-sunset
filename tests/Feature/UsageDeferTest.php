<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Tests\Support\TrackedAgent;
use DewaldHugo\Sunset\Usage\UsageTable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

pest()->group('database');

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00');
    config()->set('app.debug', false);

    // Deferring is on by default. These tests rely on the real framework behaviour, so withoutDefer() is not used.
    expect(config('sunset.usage.defer'))->toBeTrue();

    $this->migrateUsageTable();
});

function usageRowCount(): int
{
    return DB::table(UsageTable::NAME)->count();
}

function succeedingPrompt(): void
{
    TrackedAgent::fake(['ok']);
    TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');
}

it('writes after the response has been prepared, not during the request', function (): void {
    $during = null;

    Route::get('/ok', function () use (&$during): string {
        succeedingPrompt();
        $during = usageRowCount();

        return 'fine';
    });

    $this->get('/ok')->assertOk();

    expect($during)->toBe(0)->and(usageRowCount())->toBe(1);
});

it('still records the request when the request ends in an error page', function (): void {
    Route::get('/boom', function (): never {
        succeedingPrompt();

        throw new RuntimeException('The controller failed after the AI call.');
    });

    $this->get('/boom')->assertStatus(500);

    $rows = $this->usageRows();

    expect($rows)->toHaveCount(1)->and($rows[0]['requests'])->toBe(1);
});

it('records the failure when the AI call itself throws and the request fails', function (): void {
    Route::get('/ai-fails', function (): never {
        TrackedAgent::fake([fn () => throw new RuntimeException('provider down')]);
        TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');

        throw new LogicException('unreachable');
    });

    $this->get('/ai-fails')->assertStatus(500);

    $rows = $this->usageRows();

    expect($rows)->toHaveCount(1)->and($rows[0]['failures'])->toBe(1)->and($rows[0]['requests'])->toBe(0);
});

it('records a request that ends in a client error response', function (): void {
    Route::get('/not-allowed', function () {
        succeedingPrompt();

        return response('no', 403);
    });

    $this->get('/not-allowed')->assertForbidden();

    expect(usageRowCount())->toBe(1);
});

it('is the always() flag that keeps the write: a plain defer is dropped when the request fails', function (): void {
    // This pins the framework behaviour the package depends on (see InvokeDeferredCallbacks).
    $plain = false;
    $always = false;

    Route::get('/control', function () use (&$plain, &$always): never {
        defer(function () use (&$plain): void {
            $plain = true;
        });
        defer(function () use (&$always): void {
            $always = true;
        })->always();

        throw new RuntimeException('fail');
    });

    $this->get('/control')->assertStatus(500);

    expect($plain)->toBeFalse()->and($always)->toBeTrue();
});

it('writes at once when defer is turned off', function (): void {
    config()->set('sunset.usage.defer', false);

    $during = null;

    Route::get('/now', function () use (&$during): string {
        succeedingPrompt();
        $during = usageRowCount();

        return 'fine';
    });

    $this->get('/now')->assertOk();

    expect($during)->toBe(1);
});
