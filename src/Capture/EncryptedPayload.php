<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use Illuminate\Container\Container;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * An Eloquent cast that stores a value as encrypted JSON, using the capture encrypter.
 *
 * It does not use Laravel's own `encrypted` cast, because that always uses the app key.
 * This one follows {@see CaptureKeys}, so a dedicated capture key works.
 *
 * @implements CastsAttributes<mixed, mixed>
 */
final class EncryptedPayload implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return json_decode($this->keys()->encrypter()->decryptString((string) $value), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return $this->keys()->encrypter()->encryptString(
            json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        );
    }

    private function keys(): CaptureKeys
    {
        return Container::getInstance()->make(CaptureKeys::class);
    }
}
