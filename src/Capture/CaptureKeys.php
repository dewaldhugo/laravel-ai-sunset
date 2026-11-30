<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use DewaldHugo\Sunset\Exceptions\CaptureException;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\StringEncrypter as EncrypterContract;
use Illuminate\Encryption\Encrypter;

/**
 * The keys behind captured content: the encrypter, and the key for subject hashes.
 *
 * By default captures use the app's own encrypter and `APP_KEY`, so `APP_PREVIOUS_KEYS`
 * works for rotation. If `SUNSET_CAPTURE_KEY` is set, captures use a separate encrypter with
 * that key instead. Then:
 *
 * - Changing `SUNSET_CAPTURE_KEY` without moving the old key to `SUNSET_CAPTURE_PREVIOUS_KEYS`
 *   makes every existing capture unreadable. That is by design: it is how a capture key is destroyed.
 * - A key is an `APP_KEY`-style value. `php artisan key:generate --show` prints a new one.
 */
class CaptureKeys
{
    private ?EncrypterContract $encrypter = null;

    public function __construct(private readonly Config $config, private readonly Container $container) {}

    /**
     * Whether captures use their own key instead of the app key.
     */
    public function usesDedicatedKey(): bool
    {
        return $this->dedicatedKey() !== null;
    }

    /**
     * The encrypter for the content columns of a capture.
     *
     * @throws CaptureException When the configured capture key does not fit the cipher.
     */
    public function encrypter(): EncrypterContract
    {
        if ($this->encrypter !== null) {
            return $this->encrypter;
        }

        $key = $this->dedicatedKey();

        if ($key === null) {
            // Asked for only now, because a missing APP_KEY must not break code that never needs an encrypter.
            return $this->encrypter = $this->container->make(EncrypterContract::class);
        }

        $cipher = $this->cipher();

        if (! Encrypter::supported($key, $cipher)) {
            throw new CaptureException("The capture key (sunset.capture.key) is not valid for the cipher {$cipher}. Create one with: php artisan key:generate --show");
        }

        $encrypter = new Encrypter($key, $cipher);
        $encrypter->previousKeys($this->previousKeys());

        return $this->encrypter = $encrypter;
    }

    /**
     * The raw keys that subject hashes are made with: the current key first, then the previous ones.
     *
     * @return list<string>
     */
    public function hmacKeys(): array
    {
        $dedicated = $this->dedicatedKey();

        if ($dedicated !== null) {
            return [$dedicated, ...$this->previousKeys()];
        }

        $current = $this->parse($this->config->get('app.key'));
        $previous = $this->config->get('app.previous_keys', []);

        return array_values(array_filter([
            $current,
            ...array_map(fn (mixed $key): ?string => $this->parse($key), is_array($previous) ? $previous : []),
        ], static fn (?string $key): bool => $key !== null && $key !== ''));
    }

    /**
     * The hash that stands for a user in a capture. It is an HMAC-SHA256 of the user id, keyed with the capture key,
     * so it cannot be turned back into the id and cannot be linked to the same user in another app.
     *
     * @throws CaptureException When there is no key to make the hash with.
     */
    public function subjectHash(string|int $subject): string
    {
        $key = $this->hmacKeys()[0] ?? throw new CaptureException('There is no key to make a subject hash with. Set APP_KEY or SUNSET_CAPTURE_KEY.');

        return hash_hmac('sha256', (string) $subject, $key);
    }

    /**
     * Every hash a user may have in the table, one for each key that was ever current (current and previous keys).
     *
     * @return list<string>
     */
    public function allSubjectHashes(string|int $subject): array
    {
        $keys = $this->hmacKeys();

        if ($keys === []) {
            throw new CaptureException('There is no key to make a subject hash with. Set APP_KEY or SUNSET_CAPTURE_KEY.');
        }

        return array_values(array_unique(array_map(
            static fn (string $key): string => hash_hmac('sha256', (string) $subject, $key),
            $keys,
        )));
    }

    private function cipher(): string
    {
        $cipher = $this->config->get('sunset.capture.cipher') ?? $this->config->get('app.cipher', 'aes-256-cbc');

        return is_string($cipher) ? $cipher : 'aes-256-cbc';
    }

    private function dedicatedKey(): ?string
    {
        return $this->parse($this->config->get('sunset.capture.key'));
    }

    /**
     * @return list<string>
     */
    private function previousKeys(): array
    {
        $keys = $this->config->get('sunset.capture.previous_keys', []);

        return array_values(array_filter(
            array_map(fn (mixed $key): ?string => $this->parse($key), is_array($keys) ? $keys : []),
            static fn (?string $key): bool => $key !== null,
        ));
    }

    /**
     * Turn a configured key (`base64:...` or raw) into raw bytes. Returns null for an empty value.
     */
    private function parse(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        // A key in the `base64:` form may have stray spaces around it, so that form is trimmed before it is decoded.
        $trimmed = trim($value);

        if (str_starts_with($trimmed, 'base64:')) {
            $decoded = base64_decode(substr($trimmed, 7), true);

            return $decoded === false ? null : $decoded;
        }

        // A raw key is exact bytes. A byte that looks like white space (a space, a tab, a new line, a null byte) is part of the key.
        return $value;
    }
}
