<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Capture\Truncator;
use DewaldHugo\Sunset\Redaction\RedactionPipeline;
use DewaldHugo\Sunset\Redaction\Redactors\ApiKeyRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\CardRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\EmailRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\IbanRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\PhoneRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\SouthAfricanIdRedactor;

function encodedSize(mixed $value): int
{
    return strlen((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

it('keeps a field that fits, and reports that nothing was cut', function (): void {
    [$fields, $truncated] = (new Truncator)->apply(['a' => 'short', 'b' => ['x' => 'y'], 'c' => null, 'd' => 5], 1024);

    expect($fields)->toBe(['a' => 'short', 'b' => ['x' => 'y'], 'c' => null, 'd' => 5])->and($truncated)->toBeFalse();
});

it('keeps a text that is exactly at the limit', function (): void {
    $text = str_repeat('a', 500);

    [$fields, $truncated] = (new Truncator)->apply(['t' => $text], 500);

    expect($fields['t'])->toBe($text)->and($truncated)->toBeFalse();
});

it('cuts a text that is one byte over the limit, so that it fits with its marker', function (): void {
    [$fields, $truncated] = (new Truncator)->apply(['t' => str_repeat('a', 501)], 500);

    expect(strlen($fields['t']))->toBeLessThanOrEqual(500)->and($fields['t'])->toEndWith(Truncator::MARKER)->and($truncated)->toBeTrue();
});

it('never cuts through a multibyte character', function (): void {
    // Every character here is two bytes, so a cut at an odd byte would split one.
    foreach ([300, 301, 302, 303] as $limit) {
        [$fields] = (new Truncator)->apply(['t' => str_repeat('é', 400)], $limit);

        expect(mb_check_encoding($fields['t'], 'UTF-8'))->toBeTrue("limit {$limit}")->and(strlen($fields['t']))->toBeLessThanOrEqual($limit);
    }
});

it('shrinks a list or map field until it fits, and keeps it valid', function (): void {
    $field = ['messages' => [['role' => 'user', 'content' => str_repeat('word ', 4000)], ['role' => 'assistant', 'content' => 'ok']]];

    [$fields, $truncated] = (new Truncator)->apply(['messages' => $field['messages']], 2048);

    expect($truncated)->toBeTrue()
        ->and(encodedSize($fields['messages']))->toBeLessThanOrEqual(2048)
        ->and($fields['messages'][0]['role'])->toBe('user')
        ->and($fields['messages'][0]['content'])->toContain(Truncator::MARKER)
        ->and($fields['messages'][1])->toBe(['role' => 'assistant', 'content' => 'ok']);
});

it('shrinks the longest text first and leaves short texts whole', function (): void {
    $field = ['short' => 'keep me', 'long' => str_repeat('x', 5000), 'medium' => str_repeat('y', 300)];

    [$fields] = (new Truncator)->apply(['f' => $field], 1500);

    expect($fields['f']['short'])->toBe('keep me')->and($fields['f']['medium'])->toBe(str_repeat('y', 300))->and(strlen($fields['f']['long']))->toBeLessThan(5000);
});

it('replaces a field that cannot be made to fit, with a note', function (): void {
    // Hundreds of small texts: none of them is long enough to cut.
    $field = array_fill(0, 600, 'twelve bytes');

    [$fields, $truncated] = (new Truncator)->apply(['f' => $field], 512);

    expect($fields['f'])->toBe(['_truncated' => 'This field was too large to keep.'])->and($truncated)->toBeTrue();
});

it('cuts each field on its own, and reports a cut if any field was cut', function (): void {
    [$fields, $truncated] = (new Truncator)->apply(['small' => 'fine', 'big' => str_repeat('b', 5000)], 1000);

    expect($fields['small'])->toBe('fine')->and(strlen($fields['big']))->toBeLessThanOrEqual(1000)->and($truncated)->toBeTrue();
});

describe('redaction happens before the cut', function (): void {
    function realPipeline(): RedactionPipeline
    {
        return new RedactionPipeline([
            new ApiKeyRedactor, new IbanRedactor, new SouthAfricanIdRedactor, new CardRedactor, new EmailRedactor, new PhoneRedactor,
        ], ['password', 'token', 'api_key']);
    }

    /**
     * Redact, then cut, the way the recorder does.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    function redactThenCut(array $fields, int $limit): array
    {
        [$cut] = (new Truncator)->apply(realPipeline()->run($fields)->fields, $limit);

        return $cut;
    }

    /**
     * Where a text is cut when it is over the limit: the limit, minus the marker and one space.
     */
    function cutPoint(int $limit): int
    {
        return $limit - strlen(Truncator::MARKER) - 1;
    }

    it('does not leave half a card number when the number sits across the cut', function (): void {
        $limit = 1024;
        $text = str_repeat('x', cutPoint($limit) - 11).' 4111 1111 1111 1111 and more words '.str_repeat('padding ', 40);

        // The number starts 10 bytes before the cut point, so the cut falls in the middle of it.
        $start = strpos($text, '4111 1111 1111 1111');
        expect($start)->toBeLessThan(cutPoint($limit))->and($start + 19)->toBeGreaterThan(cutPoint($limit));

        $stored = redactThenCut(['instructions' => $text], $limit)['instructions'];

        expect($stored)->not->toContain('4111')->not->toContain('1111')->toEndWith(Truncator::MARKER)
            ->and(strlen($stored))->toBeLessThanOrEqual($limit);
    });

    it('does not leave half an email address when the address sits across the cut', function (): void {
        $limit = 1024;
        $text = str_repeat('y', cutPoint($limit) - 12).' jane.doe@example.com wrote back '.str_repeat('padding ', 40);

        // "jane.doe@" is before the cut point, and "example.com" runs across it.
        $domain = strpos($text, 'example.com');
        expect(strpos($text, '@'))->toBeLessThan(cutPoint($limit))->and($domain)->toBeLessThan(cutPoint($limit))->and($domain + 11)->toBeGreaterThan(cutPoint($limit));

        $stored = redactThenCut(['response' => $text], $limit)['response'];

        expect($stored)->not->toContain('jane')->not->toContain('doe')->not->toContain('@')->not->toContain('example')->toEndWith(Truncator::MARKER);
    });

    it('would leave the pieces behind if the text were cut first, which is why the order matters', function (): void {
        $limit = 1024;
        $card = str_repeat('x', cutPoint($limit) - 11).' 4111 1111 1111 1111 '.str_repeat('padding ', 40);
        $email = str_repeat('y', cutPoint($limit) - 12).' jane.doe@example.com '.str_repeat('padding ', 40);

        // Wrong order: cut first, redact second. The same texts as in the two tests above.
        $cutFirstCard = realPipeline()->redactText((new Truncator)->apply(['t' => $card], $limit)[0]['t']);
        $cutFirstEmail = realPipeline()->redactText((new Truncator)->apply(['t' => $email], $limit)[0]['t']);

        expect($cutFirstCard)->toContain('4111 1')
            ->and($cutFirstEmail)->toContain('jane.doe@');
    });

    it('does the same for a field that is a list, where the longest text is shrunk', function (): void {
        $limit = 2048;
        // Cards and addresses all through the text, so that any place the text is cut falls across one.
        $content = str_repeat('filler 4111 1111 1111 1111 filler jane.doe@example.com ', 80);

        $stored = redactThenCut(['messages' => [['role' => 'user', 'content' => $content]]], $limit)['messages'];

        expect(json_encode($stored))->not->toContain('4111')->not->toContain('jane')->not->toContain('example.com')->toContain(Truncator::MARKER)
            ->and(encodedSize($stored))->toBeLessThanOrEqual($limit);
    });

    it('cuts a text at several different lengths without ever leaving part of a value', function (): void {
        $content = str_repeat('a 4111 1111 1111 1111 b jane.doe@example.com c ', 60);

        foreach (range(900, 1100, 7) as $limit) {
            $stored = redactThenCut(['t' => $content], $limit)['t'];

            expect($stored)->not->toContain('4111')->not->toContain('jane')->not->toContain('@', "limit {$limit}");
        }
    });
    it('redacts values inside tool results that are cut', function (): void {
        $limit = 1500;
        $result = json_encode(['rows' => array_fill(0, 40, ['email' => 'user@corp.com', 'card' => '4111111111111111', 'note' => str_repeat('n', 40)])]);

        $stored = redactThenCut(['tool_calls' => ['results' => [['result' => $result]]]], $limit)['tool_calls'];

        expect(json_encode($stored))->not->toContain('user@corp.com')->not->toContain('4111111111111111');
    });

    it('turns a long secret into a short placeholder before it can be cut in half', function (): void {
        $limit = 1024;
        $text = str_repeat('k', $limit - 20).' sk-ant-api03-abcdefghijklmnopqrstuvwxyz0123456789 '.str_repeat('padding ', 30);

        $stored = redactThenCut(['instructions' => $text], $limit)['instructions'];

        expect($stored)->not->toContain('sk-ant')->not->toContain('abcdefgh');
    });
});
