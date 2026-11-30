<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Tests\Support\MemoryLogger;
use DewaldHugo\Sunset\Tests\Support\OtherAgent;
use DewaldHugo\Sunset\Tests\Support\TrackedAgent;
use DewaldHugo\Sunset\Usage\UsageEvent;
use DewaldHugo\Sunset\Usage\UsageTable;
use DewaldHugo\Sunset\Usage\UsageWriter;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\AiManager;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentFailedOver;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\AgentStreamed;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Psr\Log\LoggerInterface;

pest()->group('database');

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00');
    config()->set('sunset.usage.defer', false);
    config()->set('sunset.catalog.litellm.fetch', false);

    $this->logger = new MemoryLogger;
    $this->app->instance(LoggerInterface::class, $this->logger);

    $this->migrateUsageTable();
});

/**
 * Prompt a tracked agent against the SDK fake.
 */
function promptAgent(string $model = 'claude-haiku-4-5', string $provider = 'anthropic', string $agent = TrackedAgent::class): void
{
    $agent::fake(['ok']);
    $agent::make()->prompt('hello', provider: $provider, model: $model);
}

it('counts a completed request', function (): void {
    promptAgent();

    $rows = $this->usageRows();

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'day' => '2026-11-28',
            'provider' => 'anthropic',
            'model' => 'claude-haiku-4-5',
            'resolved_model' => null,
            'agent' => TrackedAgent::class,
            'requests' => 1,
            'failures' => 0,
            'not_found_failures' => 0,
        ]);
});

it('counts a streamed request, which fires a different event', function (): void {
    TrackedAgent::fake(['streamed text']);

    foreach (TrackedAgent::make()->stream('hello', provider: 'anthropic', model: 'claude-haiku-4-5') as $chunk) {
        // Read the whole stream. The event fires when it ends.
    }

    $rows = $this->usageRows();

    expect($rows)->toHaveCount(1)->and($rows[0]['requests'])->toBe(1)->and($rows[0]['model'])->toBe('claude-haiku-4-5');
});

it('adds repeated requests to one row', function (): void {
    promptAgent();
    promptAgent();
    promptAgent();

    $rows = $this->usageRows();

    expect($rows)->toHaveCount(1)->and($rows[0]['requests'])->toBe(3);
});

it('keeps different models, providers and agents on different rows', function (): void {
    promptAgent();
    promptAgent(model: 'claude-sonnet-5-5');
    promptAgent(provider: 'openai', model: 'gpt-4o');
    promptAgent(agent: OtherAgent::class);

    expect($this->usageRows())->toHaveCount(4);
});

it('records an anonymous agent by its SDK class', function (): void {
    AnonymousAgent::fake(['ok']);
    (new AnonymousAgent('x', [], []))->prompt('hi', provider: 'anthropic', model: 'claude-haiku-4-5');

    expect($this->usageRows()[0]['agent'])->toBe(AnonymousAgent::class);
});

it('starts a new row each UTC day', function (): void {
    promptAgent();

    Carbon::setTestNow('2026-11-29 00:00:01');
    promptAgent();

    $rows = $this->usageRows();

    expect($rows)->toHaveCount(2)->and(array_column($rows, 'day'))->toBe(['2026-11-28', '2026-11-29']);
});

it('counts days in UTC, not in the app time zone', function (): void {
    // 23:30 on 28 November in New York is already 29 November in UTC.
    Carbon::setTestNow(Carbon::parse('2026-11-28 23:30:00', 'America/New_York'));

    promptAgent();

    expect($this->usageRows()[0]['day'])->toBe('2026-11-29');
});

/**
 * An AgentPrompted event as a real provider would produce it, where the provider reports the model it answered with.
 */
function completedEvent(string $requestedModel, ?string $reportedModel): AgentPrompted
{
    $provider = app(AiManager::class)->textProvider('anthropic');
    $prompt = new AgentPrompt(new TrackedAgent, 'hello', [], $provider, $requestedModel);

    return new AgentPrompted('invocation-1', $prompt, new AgentResponse('invocation-1', 'text', new TextUsage, new Meta('anthropic', $reportedModel)));
}

it('stores the model the provider reported when it differs from the requested one', function (): void {
    event(completedEvent('claude-haiku-4-5', 'claude-haiku-4-5-20251001'));

    $row = $this->usageRows()[0];

    expect($row['model'])->toBe('claude-haiku-4-5')->and($row['resolved_model'])->toBe('claude-haiku-4-5-20251001');
});

it('stores nothing extra when the provider reports the same model', function (): void {
    event(completedEvent('claude-haiku-4-5', 'Claude-Haiku-4-5'));
    event(completedEvent('claude-haiku-4-5', null));
    event(completedEvent('claude-haiku-4-5', ''));

    $rows = $this->usageRows();

    expect($rows)->toHaveCount(1)->and($rows[0]['resolved_model'])->toBeNull()->and($rows[0]['requests'])->toBe(3);
});

it('uses the resolved model as part of the key, so two snapshots are two rows', function (): void {
    event(completedEvent('claude-haiku-4-5', 'claude-haiku-4-5-20251001'));
    event(completedEvent('claude-haiku-4-5', 'claude-haiku-4-5-20260101'));
    event(completedEvent('claude-haiku-4-5', 'claude-haiku-4-5-20251001'));

    $rows = $this->usageRows();

    expect($rows)->toHaveCount(2)->and(array_column($rows, 'requests'))->toBe([2, 1]);
});

it('counts a final failure', function (): void {
    TrackedAgent::fake([fn () => throw new RuntimeException('boom')]);

    expect(fn () => TrackedAgent::make()->prompt('hi', provider: 'anthropic', model: 'claude-haiku-4-5'))->toThrow(RuntimeException::class, 'boom');

    $row = $this->usageRows()[0];

    expect($row['requests'])->toBe(0)->and($row['failures'])->toBe(1)->and($row['not_found_failures'])->toBe(0);
});

it('counts a failure with a model-not-found answer as a not-found failure', function (): void {
    $body = json_encode(['error' => ['message' => 'The model does not exist.', 'code' => 'model_not_found']], JSON_THROW_ON_ERROR);
    $error = new RequestException(new Response(new PsrResponse(404, ['Content-Type' => 'application/json'], $body)));

    TrackedAgent::fake([fn () => throw $error]);

    expect(fn () => TrackedAgent::make()->prompt('hi', provider: 'openai', model: 'gpt-3.5-turbo-0301'))->toThrow(RequestException::class);

    $row = $this->usageRows()[0];

    expect($row['model'])->toBe('gpt-3.5-turbo-0301')
        ->and($row['failures'])->toBe(1)
        ->and($row['not_found_failures'])->toBe(1);
});

it('does not count an ordinary provider error as not found', function (): void {
    $error = new RequestException(new Response(new PsrResponse(500, ['Content-Type' => 'application/json'], '{"error":{"code":"server_error"}}')));

    TrackedAgent::fake([fn () => throw $error]);

    expect(fn () => TrackedAgent::make()->prompt('hi', provider: 'openai', model: 'gpt-4o'))->toThrow(RequestException::class);

    $row = $this->usageRows()[0];

    expect($row['failures'])->toBe(1)->and($row['not_found_failures'])->toBe(0);
});

it('counts an attempt that failed over to the next provider, on the model that failed', function (): void {
    $provider = app(AiManager::class)->textProvider('anthropic');

    event(new AgentFailedOver('invocation-1', new TrackedAgent, $provider, 'claude-3-haiku-20240307', RateLimitedException::forProvider('anthropic', 429)));

    $row = $this->usageRows()[0];

    expect($row['provider'])->toBe('anthropic')
        ->and($row['model'])->toBe('claude-3-haiku-20240307')
        ->and($row['agent'])->toBe(TrackedAgent::class)
        ->and($row['failures'])->toBe(1)
        ->and($row['requests'])->toBe(0);
});

it('keeps requests and failures of the same model in one row', function (): void {
    promptAgent();

    TrackedAgent::fake([fn () => throw new RuntimeException('boom')]);
    try {
        TrackedAgent::make()->prompt('hi', provider: 'anthropic', model: 'claude-haiku-4-5');
    } catch (RuntimeException) {
        // The failure is counted by the listener.
    }

    $rows = $this->usageRows();

    expect($rows)->toHaveCount(1)->and($rows[0]['requests'])->toBe(1)->and($rows[0]['failures'])->toBe(1);
});

it('writes nothing when tracking is turned off', function (): void {
    config()->set('sunset.usage.enabled', false);

    promptAgent();

    expect($this->usageRows())->toBe([]);
});

it('never stores prompt, response or user text', function (): void {
    TrackedAgent::fake(['SECRET-REPLY-TEXT']);
    TrackedAgent::make()->prompt('SECRET-PROMPT-TEXT for jane@example.com', provider: 'anthropic', model: 'claude-haiku-4-5');

    $stored = json_encode(DB::table(UsageTable::NAME)->get()->all(), JSON_THROW_ON_ERROR);

    expect($stored)->not->toContain('SECRET')->not->toContain('jane@example.com')
        ->and(array_keys($this->usageRows()[0]))->toBe([
            'id', 'key_hash', 'day', 'provider', 'model', 'resolved_model', 'agent',
            'requests', 'failures', 'not_found_failures', 'created_at', 'updated_at',
        ]);
});

it('uses one query to count a repeat request', function (): void {
    promptAgent();

    DB::flushQueryLog();
    DB::enableQueryLog();

    promptAgent();
    promptAgent();
    promptAgent();

    $queries = array_filter(DB::getQueryLog(), fn (array $log): bool => str_contains($log['query'], UsageTable::NAME));
    DB::disableQueryLog();

    expect($queries)->toHaveCount(3);

    foreach ($queries as $log) {
        expect($log['query'])->toStartWith('update');
    }
});

it('does not break the app when the usage table does not exist, and warns once', function (): void {
    $this->dropUsageTable();

    promptAgent();
    promptAgent();

    expect($this->logger->messages())->toHaveCount(1)
        ->and($this->logger->messages()[0])->toContain('sunset_model_usage')->toContain('vendor:publish --tag=sunset-migrations')->toContain('SUNSET_USAGE_ENABLED=false');
});

it('trusts a missing-table answer for five minutes, then checks again', function (): void {
    $this->dropUsageTable();

    promptAgent();                                    // checks, finds nothing, remembers "missing"

    $migration = require dirname(__DIR__, 2).'/database/migrations/create_sunset_model_usage_table.php.stub';
    $migration->up();                                 // the table appears, but the answer is still trusted

    Carbon::setTestNow('2026-11-28 12:04:00');
    promptAgent();
    expect($this->usageRows())->toBe([]);

    Carbon::setTestNow('2026-11-28 12:05:01');
    promptAgent();
    expect($this->usageRows())->toHaveCount(1);
});

it('never lets a writer error reach the app, and warns once per kind of error', function (): void {
    $this->app->instance(UsageWriter::class, new class implements UsageWriter
    {
        public function write(UsageEvent $event): void
        {
            throw new LogicException('disk full');
        }
    });

    promptAgent();
    promptAgent();

    expect($this->logger->messages())->toHaveCount(1)->and($this->logger->messages()[0])->toContain('could not record model usage')->toContain('disk full');
});

it('listens to the completed, streamed, failed and failed-over events', function (): void {
    foreach ([
        AgentPrompted::class,
        AgentStreamed::class,
        AgentFailed::class,
        AgentFailedOver::class,
    ] as $event) {
        expect(Event::hasListeners($event))->toBeTrue("No listener for {$event}");
    }
});
