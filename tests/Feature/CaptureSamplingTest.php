<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Capture\CaptureListener;
use DewaldHugo\Sunset\Capture\CaptureState;
use DewaldHugo\Sunset\Capture\Sampler;
use DewaldHugo\Sunset\Enums\SkipReason;
use DewaldHugo\Sunset\Facades\Sunset;
use DewaldHugo\Sunset\Support\WarnOnce;
use DewaldHugo\Sunset\Tests\Support\MemoryLogger;
use DewaldHugo\Sunset\Tests\Support\OptedOutAgent;
use DewaldHugo\Sunset\Tests\Support\OptedOutChildAgent;
use DewaldHugo\Sunset\Tests\Support\OtherAgent;
use DewaldHugo\Sunset\Tests\Support\TrackedAgent;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\AiManager;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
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

    // The dice. Tests choose the number the sampler "rolls".
    $this->roll = 0.0;
    $this->app->singleton(Sampler::class, fn ($app) => new Sampler($app['config'], $app['cache'], $app->make(WarnOnce::class), fn (): float => $this->roll));

    $this->migrateCaptureTables();
});

/**
 * Run an agent once against the SDK fake.
 *
 * @param  class-string  $agent
 */
function ask(string $agent = TrackedAgent::class, string $text = 'hello'): void
{
    $agent::fake(['ok']);
    $agent::make()->prompt($text, provider: 'anthropic', model: 'claude-haiku-4-5');
}

function aPromptFor(object $agent, string $id = 'inv-1'): AgentPrompt
{
    return new AgentPrompt($agent, 'hi', [], app(AiManager::class)->textProvider('anthropic'), 'claude-haiku-4-5', invocationId: $id);
}

describe('the sample rate', function (): void {
    it('is off by default', function (): void {
        expect((require dirname(__DIR__, 2).'/config/sunset.php')['capture']['sample_rate'])->toBe(0.0);

        config()->set('sunset.capture.sample_rate', 0);

        expect(app(Sampler::class)->isEnabled())->toBeFalse();
    });

    it('is on when the global rate is above zero, or any agent has a rate above zero', function (): void {
        config()->set('sunset.capture.sample_rate', 0.01);
        expect(app(Sampler::class)->isEnabled())->toBeTrue();

        config()->set('sunset.capture.sample_rate', 0);
        config()->set('sunset.capture.agents', [TrackedAgent::class => ['sample_rate' => 0.5]]);
        expect(app(Sampler::class)->isEnabled())->toBeTrue();

        config()->set('sunset.capture.agents', [TrackedAgent::class => ['sample_rate' => 0]]);
        expect(app(Sampler::class)->isEnabled())->toBeFalse();
    });

    it('uses the rate of an agent over the global rate, whatever the case of the class name', function (): void {
        config()->set('sunset.capture.sample_rate', 0.5);
        config()->set('sunset.capture.agents', [
            '\\'.strtoupper(TrackedAgent::class) => ['sample_rate' => 0.2],
            OtherAgent::class => ['sample_rate' => 0],
        ]);

        $sampler = app(Sampler::class);

        expect($sampler->rateFor(TrackedAgent::class))->toBe(0.2)
            ->and($sampler->rateFor(OtherAgent::class))->toBe(0.0)
            ->and($sampler->rateFor('App\Unlisted'))->toBe(0.5);
    });

    it('keeps rates between 0 and 1', function (): void {
        config()->set('sunset.capture.agents', [TrackedAgent::class => ['sample_rate' => 7], OtherAgent::class => ['sample_rate' => -3]]);

        $sampler = app(Sampler::class);

        expect($sampler->rateFor(TrackedAgent::class))->toBe(1.0)->and($sampler->rateFor(OtherAgent::class))->toBe(0.0);

        config()->set('sunset.capture.sample_rate', 'nonsense');

        expect($sampler->rateFor('App\Unlisted'))->toBe(0.0);
    });

    it('picks a run when the roll is below the rate, and not when it is equal or above', function (float $roll, bool $picked): void {
        config()->set('sunset.capture.sample_rate', 0.3);
        $this->roll = $roll;

        ask();

        expect(count($this->rawCaptures()))->toBe($picked ? 1 : 0);
    })->with([
        'zero' => [0.0, true],
        'just below' => [0.299999, true],
        'equal' => [0.3, false],
        'above' => [0.7, false],
        'just under one' => [0.999999, false],
    ]);

    it('always picks a run at rate 1, whatever the roll', function (): void {
        config()->set('sunset.capture.sample_rate', 1);
        $this->roll = 0.999999;

        ask();

        expect($this->rawCaptures())->toHaveCount(1);
    });

    it('does not count runs that were not picked', function (): void {
        config()->set('sunset.capture.sample_rate', 0.5);
        $this->roll = 0.9;

        foreach (range(1, 5) as $ignored) {
            ask();
        }

        expect($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([]);
    });

    it('with the real dice, picks about the share that was asked for', function (): void {
        $this->app->forgetInstance(Sampler::class);
        $this->app->singleton(Sampler::class, fn ($app) => new Sampler($app['config'], $app['cache'], $app->make(WarnOnce::class)));
        config()->set('sunset.capture.sample_rate', 0.5);
        config()->set('sunset.capture.max_per_agent_per_day', null);

        $sampler = app(Sampler::class);
        $state = new CaptureState;
        $picked = 0;

        foreach (range(1, 2000) as $ignored) {
            $picked += $sampler->decide(aPromptFor(new TrackedAgent), $state)->sampled ? 1 : 0;
        }

        // 2000 draws at 0.5: the share is within 0.4 and 0.6 with a chance of better than one in ten billion.
        expect($picked / 2000)->toBeGreaterThan(0.4)->toBeLessThan(0.6);
    });
});

describe('opting out', function (): void {
    it('keeps an agent with #[WithoutCapture] out, and counts it', function (): void {
        ask(OptedOutAgent::class);

        expect($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([OptedOutAgent::class.'|opted_out' => 1]);
    });

    it('keeps a child class of such an agent out too, although PHP does not inherit attributes', function (): void {
        expect((new ReflectionClass(OptedOutChildAgent::class))->getAttributes())->toBe([]);

        ask(OptedOutChildAgent::class);

        expect($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([OptedOutChildAgent::class.'|opted_out' => 1]);
    });

    it('keeps an agent out when its rate in the config is 0', function (): void {
        config()->set('sunset.capture.agents', [TrackedAgent::class => ['sample_rate' => 0]]);

        ask();
        ask(OtherAgent::class);

        $captures = $this->captures();

        expect($captures)->toHaveCount(1)->and($captures[0]->agent)->toBe(OtherAgent::class)->and($this->skipCounts())->toBe([]);
    });

    it('keeps out everything that runs inside Sunset::withoutCapture()', function (): void {
        $result = Sunset::withoutCapture(function (): string {
            ask();

            return 'done';
        });

        expect($result)->toBe('done')->and($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|opted_out' => 1]);
    });

    it('captures again once the callback is over', function (): void {
        Sunset::withoutCapture(fn () => ask());
        ask();

        expect($this->rawCaptures())->toHaveCount(1);
    });

    it('can be nested, and capture comes back only when the outer callback ends', function (): void {
        Sunset::withoutCapture(function (): void {
            Sunset::withoutCapture(fn () => ask());
            ask();   // still inside the outer callback
        });

        expect($this->rawCaptures())->toBe([]);

        ask();

        expect($this->rawCaptures())->toHaveCount(1);
    });

    it('brings capture back even when the callback throws', function (): void {
        try {
            Sunset::withoutCapture(function (): never {
                throw new RuntimeException('the callback failed');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        expect(app(CaptureState::class)->isSuppressed())->toBeFalse();

        ask();

        expect($this->rawCaptures())->toHaveCount(1);
    });

    it('returns whatever the callback returns', function (): void {
        expect(Sunset::withoutCapture(fn (): array => ['a' => 1]))->toBe(['a' => 1]);
    });

    it('is switched off per request, so a request that never ends the callback cannot affect the next one', function (): void {
        app(CaptureState::class)->suppress();

        // What Octane and the queue worker do between requests and jobs.
        app()->forgetScopedInstances();

        expect(app(CaptureState::class)->isSuppressed())->toBeFalse();

        ask();

        expect($this->rawCaptures())->toHaveCount(1);
    });
});

describe('the daily cap', function (): void {
    it('stops capturing an agent after the cap, and counts what it refused', function (): void {
        config()->set('sunset.capture.max_per_agent_per_day', 2);

        foreach (range(1, 5) as $ignored) {
            ask();
        }

        expect($this->rawCaptures())->toHaveCount(2)->and($this->skipCounts())->toBe([TrackedAgent::class.'|daily_cap' => 3]);
    });

    it('keeps a separate count for each agent', function (): void {
        config()->set('sunset.capture.max_per_agent_per_day', 1);

        ask();
        ask(OtherAgent::class);
        ask();
        ask(OtherAgent::class);

        expect($this->rawCaptures())->toHaveCount(2)->and($this->skipCounts())->toBe([TrackedAgent::class.'|daily_cap' => 1, OtherAgent::class.'|daily_cap' => 1]);
    });

    it('lets a single agent have its own cap', function (): void {
        config()->set('sunset.capture.max_per_agent_per_day', 1);
        config()->set('sunset.capture.agents', [TrackedAgent::class => ['max_per_day' => 3]]);

        foreach (range(1, 5) as $ignored) {
            ask();
        }

        ask(OtherAgent::class);
        ask(OtherAgent::class);

        $counts = array_count_values(array_column($this->rawCaptures(), 'agent'));

        expect($counts)->toBe([TrackedAgent::class => 3, OtherAgent::class => 1]);
    });

    it('refuses everything with a cap of 0', function (): void {
        config()->set('sunset.capture.max_per_agent_per_day', 0);

        ask();

        expect($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|daily_cap' => 1]);
    });

    it('has no limit when the cap is null', function (): void {
        config()->set('sunset.capture.max_per_agent_per_day', null);

        foreach (range(1, 8) as $ignored) {
            ask();
        }

        expect($this->rawCaptures())->toHaveCount(8);
    });

    it('starts again at the next UTC day', function (): void {
        config()->set('sunset.capture.max_per_agent_per_day', 1);

        ask();
        ask();

        expect($this->rawCaptures())->toHaveCount(1);

        Carbon::setTestNow('2026-11-29 00:00:01');
        ask();

        expect($this->rawCaptures())->toHaveCount(2);
    });

    it('counts days in UTC, whatever the time zone of the app', function (): void {
        config()->set('sunset.capture.max_per_agent_per_day', 1);

        // 23:30 on 28 November in New York is 04:30 on 29 November in UTC.
        Carbon::setTestNow(Carbon::parse('2026-11-28 23:30:00', 'America/New_York'));
        ask();

        // 00:30 on 29 November in New York is still 29 November in UTC: the same day, so the cap holds.
        Carbon::setTestNow(Carbon::parse('2026-11-29 00:30:00', 'America/New_York'));
        ask();

        expect($this->rawCaptures())->toHaveCount(1);
    });
});

describe('a cache store that cannot count atomically', function (): void {
    it('captures nothing, and counts the refusals, instead of capturing without a cap', function (): void {
        config()->set('sunset.capture.atomic_cache_stores', []);

        ask();
        ask();

        expect($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|store_not_atomic' => 2]);
    });

    it('logs one warning only, however many requests are refused', function (): void {
        config()->set('sunset.capture.atomic_cache_stores', []);

        foreach (range(1, 6) as $ignored) {
            ask();
        }

        $warnings = $this->logger->messages();

        expect($warnings)->toHaveCount(1)->and($warnings[0])->toContain('capture is switched off')->toContain('cannot count atomically')->toContain('array');
    });

    it('treats the file, null and array stores as unsafe, and the main shared stores as safe', function (): void {
        $atomic = Sampler::ATOMIC_STORES;

        expect($atomic)->toContain(RedisStore::class)->toContain(DatabaseStore::class)
            ->and($atomic)->not->toContain(FileStore::class)->not->toContain(NullStore::class)->not->toContain(ArrayStore::class)
            ->and(count($atomic))->toBe(4);
    });

    it('refuses with the file store', function (): void {
        config()->set('sunset.capture.atomic_cache_stores', []);
        config()->set('cache.default', 'file');

        expect(Cache::getStore())->toBeInstanceOf(FileStore::class);

        ask();

        expect($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|store_not_atomic' => 1]);
    });

    it('refuses with the null store, which cannot count at all', function (): void {
        config()->set('sunset.capture.atomic_cache_stores', []);
        config()->set('cache.stores.nothing', ['driver' => 'null']);
        config()->set('sunset.capture.cache_store', 'nothing');

        ask();

        expect($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|store_not_atomic' => 1]);
    });

    it('accepts the database store, which counts under a row lock', function (): void {
        config()->set('sunset.capture.atomic_cache_stores', []);

        Schema::create('cache', function ($table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });

        config()->set('cache.stores.db', ['driver' => 'database', 'table' => 'cache']);
        config()->set('sunset.capture.cache_store', 'db');

        expect(Cache::store('db')->getStore())->toBeInstanceOf(DatabaseStore::class);

        config()->set('sunset.capture.max_per_agent_per_day', 2);

        foreach (range(1, 4) as $ignored) {
            ask();
        }

        expect($this->rawCaptures())->toHaveCount(2)->and($this->skipCounts())->toBe([TrackedAgent::class.'|daily_cap' => 2]);
    });

    it('needs no counter when there is no cap, so any store works', function (): void {
        config()->set('sunset.capture.atomic_cache_stores', []);
        config()->set('sunset.capture.max_per_agent_per_day', null);

        ask();

        expect($this->rawCaptures())->toHaveCount(1)->and($this->logger->messages())->toBe([]);
    });

    it('accepts a custom store class that is listed in the config', function (): void {
        config()->set('sunset.capture.atomic_cache_stores', [ArrayStore::class]);

        ask();

        expect($this->rawCaptures())->toHaveCount(1);
    });

    it('refuses when the cache cannot be reached', function (): void {
        config()->set('sunset.capture.cache_store', 'a-store-that-is-not-configured');

        ask();

        expect($this->rawCaptures())->toBe([])->and($this->skipCounts())->toBe([TrackedAgent::class.'|store_not_atomic' => 1]);
    });
});

describe('state that lives between a run starting and ending', function (): void {
    it('is empty again after a run completes', function (): void {
        ask();
        ask(OtherAgent::class);

        expect(app(CaptureState::class)->count())->toBe(0);
    });

    it('is empty again after a run fails', function (): void {
        TrackedAgent::fake([fn () => throw new RuntimeException('boom')]);

        expect(fn () => TrackedAgent::make()->prompt('hi', provider: 'anthropic', model: 'claude-haiku-4-5'))->toThrow(RuntimeException::class);

        expect(app(CaptureState::class)->count())->toBe(0)->and($this->skipCounts())->toBe([TrackedAgent::class.'|failed' => 1]);
    });

    it('is empty again after a run that was not picked', function (): void {
        config()->set('sunset.capture.sample_rate', 0.5);
        $this->roll = 0.9;

        ask();

        expect(app(CaptureState::class)->count())->toBe(0);
    });

    it('does not grow when many runs start and never end, in one request', function (): void {
        $agent = new TrackedAgent;

        foreach (range(1, 3000) as $number) {
            event(new PromptingAgent("never-ends-{$number}", aPromptFor($agent, "never-ends-{$number}")));
        }

        expect(app(CaptureState::class)->count())->toBeLessThanOrEqual(256);
    });

    it('drops runs that never ended after 15 minutes', function (): void {
        $agent = new TrackedAgent;

        event(new PromptingAgent('forgotten', aPromptFor($agent, 'forgotten')));

        Carbon::setTestNow('2026-11-28 12:16:00');
        event(new PromptingAgent('fresh', aPromptFor($agent, 'fresh')));

        $state = app(CaptureState::class);

        expect($state->get('forgotten'))->toBeNull()->and($state->get('fresh'))->not->toBeNull();
    });

    it('is thrown away between requests and jobs, which is what Octane and the queue worker do', function (): void {
        $agent = new TrackedAgent;
        event(new PromptingAgent('left-over', aPromptFor($agent, 'left-over')));

        $before = app(CaptureState::class);

        expect($before->count())->toBe(1);

        app()->forgetScopedInstances();

        $after = app(CaptureState::class);

        expect($after)->not->toBe($before)->and($after->count())->toBe(0);
    });

    it('is not kept by the listener, which lives for the whole process', function (): void {
        $agent = new TrackedAgent;
        $listener = app(CaptureListener::class);

        event(new PromptingAgent('left-over', aPromptFor($agent, 'left-over')));
        app()->forgetScopedInstances();

        // The old run is gone with the old state, so its end finds nothing and captures nothing.
        event(new AgentPrompted('left-over', aPromptFor($agent, 'left-over'), new AgentResponse('left-over', 'ok', new TextUsage, new Meta('anthropic'))));

        expect(app(CaptureListener::class))->toBe($listener)->and($this->rawCaptures())->toBe([])->and(app(CaptureState::class)->count())->toBe(0);
    });

    it('is registered as a scoped binding, not a singleton', function (): void {
        $first = app(CaptureState::class);

        expect(app(CaptureState::class))->toBe($first);

        app()->forgetScopedInstances();

        expect(app(CaptureState::class))->not->toBe($first);
    });
});

it('describes every skip reason in plain words', function (): void {
    foreach (SkipReason::cases() as $reason) {
        expect($reason->describe())->not->toBe('')->and($reason->value)->toMatch('/^[a-z_]+$/');
    }
});
