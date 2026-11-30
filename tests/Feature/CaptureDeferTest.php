<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Tests\Support\TrackedAgent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Ai\AiManager;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;

pest()->group('database');

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00');
    config()->set('app.debug', false);
    config()->set('sunset.usage.enabled', false);

    $this->migrateCaptureTables();

    // Saving after the response is the default. These tests use the real framework behaviour.
    config()->set('sunset.capture.defer', true);
});

function capturedCount(): int
{
    return DB::table('sunset_captures')->count();
}

function askFine(): void
{
    TrackedAgent::fake(['ok']);
    TrackedAgent::make()->prompt('hello from jane@example.com', provider: 'anthropic', model: 'claude-haiku-4-5');
}

it('saves a capture after the response, not during the request', function (): void {
    $during = null;

    Route::get('/ok', function () use (&$during): string {
        askFine();
        $during = capturedCount();

        return 'fine';
    });

    $this->get('/ok')->assertOk();

    expect($during)->toBe(0)->and(capturedCount())->toBe(1)->and($this->captures()[0]->messages[0]['content'])->toBe('hello from [EMAIL_1]');
});

it('still saves the capture when the request ends in an error page', function (): void {
    Route::get('/boom', function (): never {
        askFine();

        throw new RuntimeException('The controller failed after the AI call.');
    });

    $this->get('/boom')->assertStatus(500);

    expect(capturedCount())->toBe(1);
});

it('still saves the capture when the request ends in a client error', function (): void {
    Route::get('/denied', function () {
        askFine();

        return response('no', 403);
    });

    $this->get('/denied')->assertForbidden();

    expect(capturedCount())->toBe(1);
});

it('counts a run that failed, also when the request fails with it', function (): void {
    Route::get('/ai-fails', function (): never {
        TrackedAgent::fake([fn () => throw new RuntimeException('provider down')]);
        TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');

        throw new LogicException('unreachable');
    });

    $this->get('/ai-fails')->assertStatus(500);

    expect(capturedCount())->toBe(0)->and($this->skipCounts())->toBe([TrackedAgent::class.'|failed' => 1]);
});

it('counts a skipped capture after the response too', function (): void {
    $during = null;

    Route::get('/attachments', function () use (&$during): string {
        $agent = new TrackedAgent;
        $prompt = new AgentPrompt($agent, 'hi', ['file.pdf'], app(AiManager::class)->textProvider('anthropic'), 'claude-haiku-4-5', invocationId: 'inv-1');

        event(new PromptingAgent('inv-1', $prompt));
        event(new AgentPrompted('inv-1', $prompt, new AgentResponse('inv-1', 'ok', new TextUsage, new Meta('anthropic'))));

        $during = $this->skipCounts();

        return 'fine';
    });

    $this->get('/attachments')->assertOk();

    expect($during)->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|attachments' => 1]);
});

it('does not hold up or break the request when saving fails', function (): void {
    $this->dropCaptureTables();

    Route::get('/no-table', function (): string {
        askFine();

        return 'fine';
    });

    $this->get('/no-table')->assertOk()->assertSee('fine');
});

it('saves at once when defer is turned off', function (): void {
    config()->set('sunset.capture.defer', false);

    $during = null;

    Route::get('/now', function () use (&$during): string {
        askFine();
        $during = capturedCount();

        return 'fine';
    });

    $this->get('/now')->assertOk();

    expect($during)->toBe(1);
});
