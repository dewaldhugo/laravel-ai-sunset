<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Capture\CaptureKeys;
use DewaldHugo\Sunset\Capture\CaptureState;
use DewaldHugo\Sunset\Capture\CaptureTable;
use DewaldHugo\Sunset\Capture\SkipTable;
use DewaldHugo\Sunset\Tests\Support\MemoryLogger;
use DewaldHugo\Sunset\Tests\Support\ThrowingRedactor;
use DewaldHugo\Sunset\Tests\Support\TrackedAgent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\AiManager;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StartingStep;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Psr\Log\LoggerInterface;

pest()->group('database');

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00');
    config()->set('sunset.usage.enabled', false);

    $this->logger = new MemoryLogger;
    $this->app->instance(LoggerInterface::class, $this->logger);

    $this->migrateCaptureTables();
});

function runOnce(array $attachments = [], ?Closure $configure = null): void
{
    $agent = new TrackedAgent;
    $prompt = new AgentPrompt($agent, 'hello', $attachments, app(AiManager::class)->textProvider('anthropic'), 'claude-haiku-4-5', invocationId: 'inv-1');
    $response = new AgentResponse('inv-1', 'ok', new TextUsage, new Meta('anthropic'));

    if ($configure !== null) {
        $configure($response);
    }

    event(new PromptingAgent('inv-1', $prompt));
    event(new AgentPrompted('inv-1', $prompt, $response));
}

describe('requests that are picked and then not saved', function (): void {
    it('skips a request that has attachments, because their content is never stored', function (): void {
        runOnce(attachments: ['invoice.pdf']);

        expect($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|attachments' => 1]);
    });

    it('skips a request when an earlier message in the history has attachments', function (): void {
        $agent = new TrackedAgent;
        $prompt = new AgentPrompt($agent, 'hello', [], app(AiManager::class)->textProvider('anthropic'), 'claude-haiku-4-5', invocationId: 'inv-1');

        event(new PromptingAgent('inv-1', $prompt));
        event(new StartingStep('inv-1', 0, $agent, app(AiManager::class)->textProvider('anthropic'), 'claude-haiku-4-5', false, [new UserMessage('see attached', ['photo.png'])], null));
        event(new AgentPrompted('inv-1', $prompt, new AgentResponse('inv-1', 'ok', new TextUsage, new Meta('anthropic'))));

        expect($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|attachments' => 1]);
    });

    it('skips a run that stopped to wait for tool approval', function (): void {
        runOnce(configure: fn (AgentResponse $response) => $response->withPendingApprovals(new Collection([new stdClass])));

        expect($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|pending_approval' => 1]);
    });

    it('counts the same reason again and again for the same agent and day', function (): void {
        runOnce(attachments: ['a']);
        runOnce(attachments: ['b']);
        runOnce(attachments: ['c']);

        expect($this->skipCounts())->toBe([TrackedAgent::class.'|attachments' => 3])->and(DB::table('sunset_capture_skips')->count())->toBe(1);
    });

    it('keeps a row for each day and each reason', function (): void {
        runOnce(attachments: ['a']);
        runOnce(configure: fn (AgentResponse $r) => $r->withPendingApprovals(new Collection([new stdClass])));

        Carbon::setTestNow('2026-11-29 09:00:00');
        runOnce(attachments: ['a']);

        expect(DB::table('sunset_capture_skips')->count())->toBe(3);
    });

    it('counts a request that was picked and then skipped against the daily cap', function (): void {
        config()->set('sunset.capture.max_per_agent_per_day', 1);

        runOnce(attachments: ['a']);   // picked, then skipped for its attachment. It used the one place of the day.

        app()->forgetScopedInstances();
        runOnce();

        expect($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|attachments' => 1, TrackedAgent::class.'|daily_cap' => 1]);
    });

    it('holds no content in the skip counts', function (): void {
        runOnce(attachments: ['secret-file.pdf']);

        $row = (array) DB::table('sunset_capture_skips')->first();

        expect(array_keys($row))->toBe(['id', 'key_hash', 'day', 'agent', 'reason', 'skipped', 'created_at', 'updated_at'])
            ->and(json_encode($row))->not->toContain('secret-file');
    });
});

describe('when capture itself fails', function (): void {
    it('never breaks the app when a redactor throws, and counts and logs the failure once', function (): void {
        config()->set('sunset.capture.redactors', [ThrowingRedactor::class]);

        runOnce();
        $this->app->forgetInstance(CaptureState::class);
        runOnce();

        expect($this->rawCaptures())->toBe([])
            ->and($this->skipCounts())->toBe([TrackedAgent::class.'|capture_error' => 2])
            ->and($this->logger->messages())->toHaveCount(1)
            ->and($this->logger->messages()[0])->toContain('could not save a capture')->toContain('The redactor is broken.');
    });

    it('stores nothing from the capture when a redactor throws', function (): void {
        config()->set('sunset.capture.redactors', [ThrowingRedactor::class]);

        TrackedAgent::fake(['Reply to jane@example.com']);
        $response = TrackedAgent::make()->prompt('Mail jane@example.com', provider: 'anthropic', model: 'claude-haiku-4-5');

        expect($response->text)->toBe('Reply to jane@example.com')->and($this->rawCaptures())->toBe([]);
    });

    it('reports a redactor class that does not exist, and does not break the app', function (): void {
        config()->set('sunset.capture.redactors', ['Not\A\Real\Redactor']);

        TrackedAgent::fake(['ok']);
        $response = TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');

        expect($response->text)->toBe('ok')->and($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|capture_error' => 1])
            ->and($this->logger->messages())->toHaveCount(1);
    });

    it('reports a redactor that does not implement the contract', function (): void {
        config()->set('sunset.capture.redactors', [stdClass::class]);

        runOnce();

        expect($this->rawCaptures())->toBe([])->and($this->logger->messages()[0])->toContain('may only contain names of classes that implement');
    });

    it('does not break the app when there is no app key, because the encrypter is only asked for when saving', function (): void {
        $this->app->forgetInstance('encrypter');
        $this->app->forgetInstance(CaptureKeys::class);
        $this->app->bind('encrypter', fn () => throw new RuntimeException('No application encryption key has been specified.'));

        TrackedAgent::fake(['ok']);
        $response = TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');

        expect($response->text)->toBe('ok')->and($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|capture_error' => 1])
            ->and($this->logger->messages()[0])->toContain('No application encryption key');
    });

    it('does not even look for an encrypter while capture is off', function (): void {
        config()->set('sunset.capture.sample_rate', 0);
        $this->app->forgetInstance(CaptureKeys::class);
        $this->app->bind('encrypter', fn () => throw new RuntimeException('Must not be asked for.'));

        TrackedAgent::fake(['ok']);

        expect(TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5')->text)->toBe('ok');
    });

    it('warns once, and saves nothing, when the capture table does not exist', function (): void {
        $this->dropCaptureTables();

        runOnce();
        runOnce();

        expect($this->logger->messages())->toHaveCount(1)
            ->and($this->logger->messages()[0])->toContain('sunset_captures')->toContain('vendor:publish --tag=sunset-migrations')->toContain('capture.sample_rate to 0');
    });

    it('does not break the app when the skip table does not exist', function (): void {
        Schema::drop('sunset_capture_skips');
        $this->app->make(SkipTable::class)->forget();

        runOnce(attachments: ['a']);

        expect($this->rawCaptures())->toBe([]);
    });

    it('checks for a table that was added later, after five minutes', function (): void {
        $this->dropCaptureTables();

        runOnce();
        $this->migrateCaptureTables();
        $this->app->make(CaptureTable::class)->exists();   // the table is found, and remembered from now on
        $this->dropCaptureTables();

        $migration = require dirname(__DIR__, 2).'/database/migrations/create_sunset_captures_table.php.stub';
        runOnce();                                  // missing, and remembered as missing
        $migration->up();                           // it appears

        Carbon::setTestNow('2026-11-28 12:04:00');
        app()->forgetScopedInstances();
        runOnce();
        expect($this->rawCaptures())->toBe([]);     // trusted for five minutes

        Carbon::setTestNow('2026-11-28 12:05:30');
        app()->forgetScopedInstances();
        runOnce();
        expect($this->rawCaptures())->toHaveCount(1);
    });
});
