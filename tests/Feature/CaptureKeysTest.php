<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Capture\CapturedRequest;
use DewaldHugo\Sunset\Capture\CaptureKeys;
use DewaldHugo\Sunset\Capture\CaptureListener;
use DewaldHugo\Sunset\Capture\CaptureRecorder;
use DewaldHugo\Sunset\Exceptions\CaptureException;
use DewaldHugo\Sunset\Tests\Support\MemoryLogger;
use DewaldHugo\Sunset\Tests\Support\TrackedAgent;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Psr\Log\LoggerInterface;

pest()->group('database');

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00');
    config()->set('sunset.usage.enabled', false);

    $this->logger = new MemoryLogger;
    $this->app->instance(LoggerInterface::class, $this->logger);

    $this->migrateCaptureTables();
});

function newKey(string $cipher = 'aes-256-cbc'): string
{
    return 'base64:'.base64_encode(Encrypter::generateKey($cipher));
}

/**
 * Use these keys from now on, as if the app had been started with them.
 *
 * @param  list<string>  $previous
 */
function useCaptureKey(?string $key, array $previous = [], ?string $cipher = null): void
{
    config()->set('sunset.capture.key', $key);
    config()->set('sunset.capture.previous_keys', $previous);
    config()->set('sunset.capture.cipher', $cipher);

    app()->forgetInstance(CaptureKeys::class);
    app()->forgetInstance(CaptureRecorder::class);
    app()->forgetInstance(CaptureListener::class);
    app()->forgetScopedInstances();
}

function captureOnce(string $text = 'hello from jane@example.com'): void
{
    TrackedAgent::fake(['ok']);
    TrackedAgent::make()->prompt($text, provider: 'anthropic', model: 'claude-haiku-4-5');
}

/**
 * The stored content of the newest capture, read straight from the table and decrypted with the given encrypter.
 */
function readWith(Encrypter $encrypter, int $index = 0): string
{
    $rows = test()->rawCaptures();

    return $encrypter->decryptString((string) $rows[$index]['messages']);
}

describe('by default', function (): void {
    it('uses the app key', function (): void {
        expect(app(CaptureKeys::class)->usesDedicatedKey())->toBeFalse();

        captureOnce();

        $stored = $this->rawCaptures()[0]['messages'];

        expect(json_decode(Crypt::decryptString($stored), true))->toBe([['role' => 'user', 'content' => 'hello from [EMAIL_1]']]);
    });

    it('reads a capture back through the model', function (): void {
        captureOnce();

        expect($this->captures()[0]->messages[0]['content'])->toBe('hello from [EMAIL_1]');
    });
});

describe('with SUNSET_CAPTURE_KEY', function (): void {
    it('encrypts with the capture key, and the app key cannot read it', function (): void {
        $key = newKey();
        useCaptureKey($key);

        expect(app(CaptureKeys::class)->usesDedicatedKey())->toBeTrue();

        captureOnce();

        $stored = $this->rawCaptures()[0]['messages'];

        expect(fn () => Crypt::decryptString($stored))->toThrow(DecryptException::class);

        $capture = new Encrypter(base64_decode(substr($key, 7)), 'aes-256-cbc');

        expect(json_decode($capture->decryptString($stored), true)[0]['content'])->toBe('hello from [EMAIL_1]')
            ->and($this->captures()[0]->messages[0]['content'])->toBe('hello from [EMAIL_1]');
    });

    it('keeps every byte of a raw key, also bytes that look like white space at either end', function (string $key): void {
        useCaptureKey($key);

        expect(strlen($key))->toBe(32)
            ->and(app(CaptureKeys::class)->hmacKeys()[0])->toBe($key)
            ->and(app(CaptureKeys::class)->subjectHash(42))->toBe(hash_hmac('sha256', '42', $key));

        captureOnce();

        expect(json_decode((new Encrypter($key, 'aes-256-cbc'))->decryptString($this->rawCaptures()[0]['messages']), true))->not->toBeNull();
    })->with([
        'a space at the end' => [str_repeat('k', 31).' '],
        'a space at the start' => [' '.str_repeat('k', 31)],
        'a new line at the end' => [str_repeat('k', 31)."\n"],
        'a tab at the start' => ["\t".str_repeat('k', 31)],
        'a null byte at the end' => [str_repeat('k', 31)."\0"],
        'a carriage return and a vertical tab' => ["\r".str_repeat('k', 30)."\x0B"],
        'white space at both ends' => [" \t".str_repeat('k', 28)."\n\r"],
    ]);

    it('keeps every byte of any random raw key', function (): void {
        foreach (range(1, 400) as $round) {
            $key = random_bytes(32);
            useCaptureKey($key);

            expect(app(CaptureKeys::class)->hmacKeys()[0])->toBe($key);
            expect(app(CaptureKeys::class)->encrypter()->decryptString(app(CaptureKeys::class)->encrypter()->encryptString('x')))->toBe('x');
        }
    });

    it('still trims white space around a key in the base64 form', function (): void {
        $raw = random_bytes(32);
        useCaptureKey("  \n base64:".base64_encode($raw)." \t ");

        expect(app(CaptureKeys::class)->hmacKeys()[0])->toBe($raw);
    });

    it('accepts a key written as raw bytes, without the base64 prefix', function (): void {
        $raw = random_bytes(32);
        useCaptureKey($raw);

        captureOnce();

        expect(json_decode((new Encrypter($raw, 'aes-256-cbc'))->decryptString($this->rawCaptures()[0]['messages']), true))->not->toBeNull();
    });

    it('accepts another cipher, with a key of the right size', function (): void {
        $key = newKey('aes-128-gcm');
        useCaptureKey($key, cipher: 'aes-128-gcm');

        captureOnce();

        expect((new Encrypter(base64_decode(substr($key, 7)), 'aes-128-gcm'))->decryptString($this->rawCaptures()[0]['response']))->toContain('"text":"ok"');
    });

    it('refuses a key that does not fit the cipher', function (): void {
        useCaptureKey('base64:'.base64_encode('too short'));

        expect(fn () => app(CaptureKeys::class)->encrypter())->toThrow(CaptureException::class, 'is not valid for the cipher');
    });

    it('does not break the app when the key is not valid, and saves nothing', function (): void {
        useCaptureKey('base64:'.base64_encode('too short'));

        TrackedAgent::fake(['ok']);
        $response = TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');

        expect($response->text)->toBe('ok')->and($this->rawCaptures())->toBe([])
            ->and($this->logger->messages())->toHaveCount(1)->and($this->logger->messages()[0])->toContain('not valid for the cipher');
    });

    it('treats an empty value as not set, and uses the app key', function (): void {
        useCaptureKey('   ');

        expect(app(CaptureKeys::class)->usesDedicatedKey())->toBeFalse();
    });
});

describe('changing the capture key', function (): void {
    it('makes existing captures unreadable when the old key is not kept, which is by design', function (): void {
        $old = newKey();
        $new = newKey();

        useCaptureKey($old);
        captureOnce();

        useCaptureKey($new);

        expect(fn () => $this->captures()[0]->messages)->toThrow(DecryptException::class);
    });

    it('keeps them readable when the old key is moved to the previous keys', function (): void {
        $old = newKey();
        $new = newKey();

        useCaptureKey($old);
        captureOnce('first from a@example.com');

        useCaptureKey($new, previous: [$old]);

        expect($this->captures()[0]->messages[0]['content'])->toBe('first from [EMAIL_1]');
    });

    it('writes new captures with the new key, which the old key cannot read', function (): void {
        $old = newKey();
        $new = newKey();

        useCaptureKey($old);
        captureOnce('first');
        useCaptureKey($new, previous: [$old]);
        captureOnce('second');

        $rows = $this->rawCaptures();
        $oldEncrypter = new Encrypter(base64_decode(substr($old, 7)), 'aes-256-cbc');
        $newEncrypter = new Encrypter(base64_decode(substr($new, 7)), 'aes-256-cbc');

        expect(readWith($oldEncrypter, 0))->toContain('first')
            ->and(readWith($newEncrypter, 1))->toContain('second')
            ->and(fn () => readWith($oldEncrypter, 1))->toThrow(DecryptException::class);
    });

    it('reads many previous keys', function (): void {
        [$one, $two, $three] = [newKey(), newKey(), newKey()];

        useCaptureKey($one);
        captureOnce('from one');
        useCaptureKey($two, previous: [$one]);
        captureOnce('from two');
        useCaptureKey($three, previous: [$two, $one]);

        $contents = array_map(fn (CapturedRequest $capture): string => $capture->messages[0]['content'], $this->captures());

        expect($contents)->toBe(['from one', 'from two']);
    });

    it('is also how captures are destroyed: remove the key and they cannot be read, even with the app key', function (): void {
        useCaptureKey(newKey());
        captureOnce();
        useCaptureKey(null);

        expect(fn () => Crypt::decryptString($this->rawCaptures()[0]['messages']))->toThrow(DecryptException::class)
            ->and(fn () => $this->captures()[0]->messages)->toThrow(DecryptException::class);
    });

    it('reads previous keys from a comma separated environment value in the config file', function (): void {
        putenv('SUNSET_CAPTURE_PREVIOUS_KEYS= base64:AAAA , base64:BBBB ,,');

        $config = require dirname(__DIR__, 2).'/config/sunset.php';

        putenv('SUNSET_CAPTURE_PREVIOUS_KEYS');

        expect($config['capture']['previous_keys'])->toBe(['base64:AAAA', 'base64:BBBB']);
    });
});

describe('subject hashes', function (): void {
    it('is an HMAC-SHA256 of the id, made with the capture key, as 64 hex characters', function (): void {
        $key = random_bytes(32);
        useCaptureKey($key);

        $hash = app(CaptureKeys::class)->subjectHash(42);

        expect($hash)->toBe(hash_hmac('sha256', '42', $key))->and($hash)->toMatch('/^[0-9a-f]{64}$/');
    });

    it('is the same for the same id, written as a number or as text', function (): void {
        useCaptureKey(newKey());

        $keys = app(CaptureKeys::class);

        expect($keys->subjectHash(42))->toBe($keys->subjectHash('42'))->and($keys->subjectHash(42))->not->toBe($keys->subjectHash(43));
    });

    it('is different with another key, so it cannot be matched across apps', function (): void {
        useCaptureKey(newKey());
        $first = app(CaptureKeys::class)->subjectHash(42);

        useCaptureKey(newKey());

        expect(app(CaptureKeys::class)->subjectHash(42))->not->toBe($first);
    });

    it('does not contain the id', function (): void {
        useCaptureKey(newKey());

        expect(app(CaptureKeys::class)->subjectHash('jane@example.com'))->not->toContain('jane')->not->toContain('example');
    });

    it('lists a hash for the current key and for every previous key', function (): void {
        [$old, $new] = [random_bytes(32), random_bytes(32)];
        useCaptureKey($new, previous: [$old]);

        $hashes = app(CaptureKeys::class)->allSubjectHashes(42);

        expect($hashes)->toBe([hash_hmac('sha256', '42', $new), hash_hmac('sha256', '42', $old)]);
    });

    it('falls back to the app key, and to its previous keys', function (): void {
        useCaptureKey(null);
        config()->set('app.key', 'base64:'.base64_encode('current-app-key-of-32-bytes-long!'));
        config()->set('app.previous_keys', ['base64:'.base64_encode('older-app-key-of-32-bytes-long!!!')]);

        $hashes = app(CaptureKeys::class)->allSubjectHashes(7);

        expect($hashes)->toBe([
            hash_hmac('sha256', '7', 'current-app-key-of-32-bytes-long!'),
            hash_hmac('sha256', '7', 'older-app-key-of-32-bytes-long!!!'),
        ]);
    });

    it('fails with a clear message when there is no key at all', function (): void {
        useCaptureKey(null);
        config()->set('app.key', null);
        config()->set('app.previous_keys', []);

        expect(fn () => app(CaptureKeys::class)->subjectHash(1))->toThrow(CaptureException::class, 'There is no key');
    });
});
