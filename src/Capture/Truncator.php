<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

/**
 * Keeps each stored field under a size limit.
 *
 * This runs AFTER redaction, on purpose. If a card number or an email address sat across the
 * cut point and the text was cut first, half of it would be left behind, and the redactors would
 * no longer recognise it. After redaction it is a short placeholder, which is cut or kept as a whole.
 *
 * A text is cut at the limit (on a character boundary) and ends with a marker. For a field that is
 * a list or a map, the longest text inside it is halved, again and again, until the field fits. The
 * structure of the field stays valid, so it can still be read. A field that cannot be made to fit
 * is replaced by a short note.
 */
final class Truncator
{
    /** The text added at the end of a text that was cut. */
    public const MARKER = '[truncated by Sunset]';

    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE;

    /** The shortest a text may be made by halving, in bytes. */
    private const SMALLEST_CUT = 64;

    /**
     * @param  array<string, mixed>  $fields
     * @param  int  $maxBytes  The limit for each field, in bytes.
     * @return array{0: array<string, mixed>, 1: bool} The fields, and whether anything was cut.
     */
    public function apply(array $fields, int $maxBytes): array
    {
        $truncated = false;

        foreach ($fields as $name => $value) {
            [$fields[$name], $cut] = $this->fit($value, $maxBytes);
            $truncated = $truncated || $cut;
        }

        return [$fields, $truncated];
    }

    /**
     * @return array{0: mixed, 1: bool}
     */
    private function fit(mixed $value, int $max): array
    {
        if (is_string($value)) {
            return strlen($value) <= $max ? [$value, false] : [$this->cut($value, $max), true];
        }

        if (! is_array($value) || $this->size($value) <= $max) {
            return [$value, false];
        }

        for ($round = 0; $round < 400 && $this->size($value) > $max; $round++) {
            $path = $this->longestText($value);

            if ($path === null) {
                break;
            }

            $text = $this->get($value, $path);
            $target = max(self::SMALLEST_CUT, intdiv(strlen($text), 2));

            if (strlen($text) <= self::SMALLEST_CUT + strlen(self::MARKER)) {
                break;
            }

            $this->set($value, $path, $this->cut($text, $target));
        }

        if ($this->size($value) > $max) {
            return [['_truncated' => 'This field was too large to keep.'], true];
        }

        return [$value, true];
    }

    /**
     * Cut a text to at most `$max` bytes, including the marker, without splitting a character.
     */
    private function cut(string $text, int $max): string
    {
        $room = max(0, $max - strlen(self::MARKER) - 1);

        return rtrim(mb_strcut($text, 0, $room, 'UTF-8')).' '.self::MARKER;
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function size(array $value): int
    {
        $encoded = json_encode($value, self::JSON);

        return $encoded === false ? PHP_INT_MAX : strlen($encoded);
    }

    /**
     * The path to the longest text inside a list or map.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<int, int|string>|null
     */
    private function longestText(array $value): ?array
    {
        $best = null;
        $bestLength = 0;

        $walk = function (array $node, array $path) use (&$walk, &$best, &$bestLength): void {
            foreach ($node as $key => $item) {
                if (is_string($item) && strlen($item) > $bestLength) {
                    $bestLength = strlen($item);
                    $best = [...$path, $key];
                } elseif (is_array($item)) {
                    $walk($item, [...$path, $key]);
                }
            }
        };

        $walk($value, []);

        return $best;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  array<int, int|string>  $path
     */
    private function get(array $value, array $path): string
    {
        foreach ($path as $key) {
            $value = $value[$key];
        }

        return (string) $value;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  array<int, int|string>  $path
     */
    private function set(array &$value, array $path, string $text): void
    {
        $node = &$value;

        foreach ($path as $key) {
            $node = &$node[$key];
        }

        $node = $text;
    }
}
