<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Capture\AuthSubjectResolver;
use DewaldHugo\Sunset\Capture\CapturedRequest;
use DewaldHugo\Sunset\Capture\CaptureKeys;
use DewaldHugo\Sunset\Tests\Support\FixedSubjectResolver;
use DewaldHugo\Sunset\Tests\Support\MemoryLogger;
use DewaldHugo\Sunset\Tests\Support\TrackedAgent;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

pest()->group('database');

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00');
    config()->set('sunset.usage.enabled', false);

    $this->logger = new MemoryLogger;
    $this->app->instance(LoggerInterface::class, $this->logger);

    FixedSubjectResolver::$id = 'tenant-7';
    FixedSubjectResolver::$fail = false;

    $this->migrateCaptureTables();
});

function captureAs(): void
{
    TrackedAgent::fake(['ok']);
    TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');
}

/**
 * Add a capture row for a subject by hand, without content.
 */
function seedCapture(?string $subjectHash, string $when = '2026-11-28 11:00:00'): string
{
    $id = (string) Str::ulid();

    DB::table(CapturedRequest::TABLE)->insert([
        'id' => $id, 'invocation_id' => 'inv-'.$id, 'agent' => TrackedAgent::class, 'provider' => 'anthropic', 'model' => 'claude-haiku-4-5',
        'captured_at' => $when, 'subject_hash' => $subjectHash,
    ]);

    return $id;
}

describe('who a capture belongs to', function (): void {
    it('is the signed-in user, stored only as a keyed hash', function (): void {
        $this->actingAs(new GenericUser(['id' => 42]));

        captureAs();

        $capture = $this->captures()[0];

        expect($capture->subject_hash)->toBe(app(CaptureKeys::class)->subjectHash(42))
            ->and($capture->subject_hash)->toMatch('/^[0-9a-f]{64}$/')
            ->and(json_encode($this->rawCaptures()[0]))->not->toContain('"42"');
    });

    it('is nobody when nobody is signed in', function (): void {
        captureAs();

        expect($this->captures()[0]->subject_hash)->toBeNull();
    });

    it('is nobody when attribution is turned off, even for a signed-in user', function (): void {
        config()->set('sunset.capture.subject.enabled', false);
        $this->actingAs(new GenericUser(['id' => 42]));

        captureAs();

        expect($this->captures()[0]->subject_hash)->toBeNull();
    });

    it('is on by default', function (): void {
        $config = require dirname(__DIR__, 2).'/config/sunset.php';

        expect($config['capture']['subject'])->toBe(['enabled' => true, 'resolver' => AuthSubjectResolver::class]);
    });

    it('can be decided by your own resolver', function (): void {
        config()->set('sunset.capture.subject.resolver', FixedSubjectResolver::class);

        captureAs();

        expect($this->captures()[0]->subject_hash)->toBe(app(CaptureKeys::class)->subjectHash('tenant-7'));
    });

    it('is nobody when the resolver says there is nobody', function (): void {
        config()->set('sunset.capture.subject.resolver', FixedSubjectResolver::class);
        FixedSubjectResolver::$id = null;

        captureAs();

        expect($this->captures()[0]->subject_hash)->toBeNull();
    });

    it('still saves the capture, without a subject, when the resolver fails, and warns once', function (): void {
        config()->set('sunset.capture.subject.resolver', FixedSubjectResolver::class);
        FixedSubjectResolver::$fail = true;

        captureAs();
        $this->app->forgetScopedInstances();
        captureAs();

        $captures = $this->captures();

        expect($captures)->toHaveCount(2)->and($captures[0]->subject_hash)->toBeNull()
            ->and($this->logger->messages())->toHaveCount(1)->and($this->logger->messages()[0])->toContain('who a capture belongs to');
    });

    it('is nobody when the resolver class does not implement the contract', function (): void {
        config()->set('sunset.capture.subject.resolver', stdClass::class);

        captureAs();

        expect($this->captures()[0]->subject_hash)->toBeNull();
    });

    it('is read when the run completes, while the request is still going, and not later when the work is deferred', function (): void {
        config()->set('sunset.capture.defer', true);
        $this->actingAs(new GenericUser(['id' => 42]));

        captureAs();

        $this->app->make(DeferredCallbackCollection::class)->invoke();

        // The user signs out before the deferred work runs. The hash was taken earlier.
        $this->app['auth']->guard()->forgetUser();

        expect($this->captures()[0]->subject_hash)->toBe(app(CaptureKeys::class)->subjectHash(42));
    });
});

describe('sunset:forget', function (): void {
    it('deletes every capture of one user and nobody else', function (): void {
        $keys = app(CaptureKeys::class);

        $mine = [seedCapture($keys->subjectHash(42)), seedCapture($keys->subjectHash(42))];
        $theirs = seedCapture($keys->subjectHash(43));
        $anonymous = seedCapture(null);

        $this->artisan('sunset:forget', ['userId' => '42', '--force' => true])->expectsOutputToContain('Deleted 2 capture(s).')->assertSuccessful();

        $left = DB::table(CapturedRequest::TABLE)->pluck('id')->all();

        expect($left)->toEqualCanonicalizing([$theirs, $anonymous])->and($left)->not->toContain($mine[0]);
    });

    it('tells the reader what it cannot find', function (): void {
        seedCapture(app(CaptureKeys::class)->subjectHash(42));

        $this->artisan('sunset:forget', ['userId' => '42', '--force' => true])->expectsOutputToContain('made with subject attribution turned off, or while nobody was signed in')->assertSuccessful();
    });

    it('finds captures that were made under an earlier key', function (): void {
        [$old, $new] = [random_bytes(32), random_bytes(32)];
        $oldHash = hash_hmac('sha256', '42', $old);

        config()->set('sunset.capture.key', 'base64:'.base64_encode($new));
        config()->set('sunset.capture.previous_keys', ['base64:'.base64_encode($old)]);
        $this->app->forgetInstance(CaptureKeys::class);

        seedCapture($oldHash);
        seedCapture(app(CaptureKeys::class)->subjectHash(42));
        seedCapture(app(CaptureKeys::class)->subjectHash(43));

        $this->artisan('sunset:forget', ['userId' => '42', '--force' => true])->expectsOutputToContain('Deleted 2 capture(s).')->assertSuccessful();

        expect(DB::table(CapturedRequest::TABLE)->count())->toBe(1);
    });

    it('does not find captures made under an earlier key that was not kept', function (): void {
        [$old, $new] = [random_bytes(32), random_bytes(32)];

        seedCapture(hash_hmac('sha256', '42', $old));

        config()->set('sunset.capture.key', 'base64:'.base64_encode($new));
        $this->app->forgetInstance(CaptureKeys::class);

        $this->artisan('sunset:forget', ['userId' => '42', '--force' => true])->expectsOutputToContain('No captures belong to this user.')->assertSuccessful();

        expect(DB::table(CapturedRequest::TABLE)->count())->toBe(1);
    });

    it('says so when the user has no captures', function (): void {
        seedCapture(app(CaptureKeys::class)->subjectHash(43));

        $this->artisan('sunset:forget', ['userId' => '42', '--force' => true])->expectsOutputToContain('No captures belong to this user.')->assertSuccessful();
    });

    it('asks first, and deletes nothing when the answer is no', function (): void {
        seedCapture(app(CaptureKeys::class)->subjectHash(42));

        $this->artisan('sunset:forget', ['userId' => '42'])
            ->expectsConfirmation('Delete 1 capture(s) that belong to user 42? This cannot be undone.', 'no')
            ->expectsOutputToContain('Nothing was deleted.')
            ->assertFailed();

        expect(DB::table(CapturedRequest::TABLE)->count())->toBe(1);
    });

    it('deletes when the answer is yes', function (): void {
        seedCapture(app(CaptureKeys::class)->subjectHash(42));

        $this->artisan('sunset:forget', ['userId' => '42'])
            ->expectsConfirmation('Delete 1 capture(s) that belong to user 42? This cannot be undone.', 'yes')
            ->assertSuccessful();

        expect(DB::table(CapturedRequest::TABLE)->count())->toBe(0);
    });

    it('refuses to delete without being asked, when it cannot ask', function (): void {
        seedCapture(app(CaptureKeys::class)->subjectHash(42));

        $this->artisan('sunset:forget', ['userId' => '42', '--no-interaction' => true])
            ->expectsOutputToContain('Add --force to delete without being asked.')
            ->assertFailed();

        expect(DB::table(CapturedRequest::TABLE)->count())->toBe(1);
    });

    it('deletes more than one batch', function (): void {
        $hash = app(CaptureKeys::class)->subjectHash(42);
        $rows = [];

        foreach (range(1, 2300) as $number) {
            $id = (string) Str::ulid();
            $rows[] = ['id' => $id, 'invocation_id' => 'i'.$number, 'agent' => 'A', 'provider' => 'p', 'model' => 'm', 'captured_at' => '2026-11-28 10:00:00', 'subject_hash' => $hash];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table(CapturedRequest::TABLE)->insert($chunk);
        }

        seedCapture(app(CaptureKeys::class)->subjectHash(43));

        $this->artisan('sunset:forget', ['userId' => '42', '--force' => true])->expectsOutputToContain('Deleted 2300 capture(s).')->assertSuccessful();

        expect(DB::table(CapturedRequest::TABLE)->count())->toBe(1);
    });

    it('fails with a clear message when the table does not exist', function (): void {
        $this->dropCaptureTables();

        $this->artisan('sunset:forget', ['userId' => '42', '--force' => true])->expectsOutputToContain('does not exist')->assertFailed();
    });

    it('fails with a clear message when there is no key to make the hash with', function (): void {
        config()->set('sunset.capture.key', null);
        config()->set('app.key', null);
        config()->set('app.previous_keys', []);
        $this->app->forgetInstance(CaptureKeys::class);
        seedCapture(null);

        $this->artisan('sunset:forget', ['userId' => '42', '--force' => true])->expectsOutputToContain('There is no key')->assertFailed();
    });
});
