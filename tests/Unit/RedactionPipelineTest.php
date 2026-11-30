<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Contracts\Redactor;
use DewaldHugo\Sunset\Redaction\RedactionContext;
use DewaldHugo\Sunset\Redaction\RedactionPipeline;
use DewaldHugo\Sunset\Redaction\Redactors\ApiKeyRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\CardRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\EmailRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\IbanRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\PhoneRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\SouthAfricanIdRedactor;

const KEY_WORDS = ['password', 'passwd', 'secret', 'token', 'api_key', 'api-key', 'apikey', 'authorization', 'cookie', 'credential', 'private_key'];

function fullPipeline(array $keys = KEY_WORDS): RedactionPipeline
{
    return new RedactionPipeline([
        new ApiKeyRedactor, new IbanRedactor, new SouthAfricanIdRedactor, new CardRedactor, new EmailRedactor, new PhoneRedactor,
    ], $keys);
}

it('redacts text in every kind of value', function (): void {
    $result = fullPipeline()->run([
        'instructions' => 'Support line: help@corp.co.za',
        'messages' => [['role' => 'user', 'content' => 'My card is 4111 1111 1111 1111']],
        'response' => ['text' => 'Sent to jane@example.com', 'structured' => ['iban' => 'GB82 WEST 1234 5698 7654 32']],
    ]);

    expect($result->fields)->toBe([
        'instructions' => 'Support line: [EMAIL_1]',
        'messages' => [['role' => 'user', 'content' => 'My card is [CARD_1]']],
        'response' => ['text' => 'Sent to [EMAIL_2]', 'structured' => ['iban' => '[IBAN_1]']],
    ])->and($result->replacements)->toBe(4);
});

it('gives the same value the same placeholder everywhere inside one capture', function (): void {
    $result = fullPipeline()->run([
        'instructions' => 'Escalate to boss@corp.com',
        'messages' => [
            ['role' => 'user', 'content' => 'Mail BOSS@corp.com please'],
            ['role' => 'assistant', 'content' => 'Mailed boss@corp.com'],
        ],
        'tool_calls' => ['calls' => [['arguments' => ['to' => 'boss@corp.com']]]],
    ]);

    expect(json_encode($result->fields))->toContain('[EMAIL_1]')->not->toContain('[EMAIL_2]')->not->toContain('boss@')
        ->and($result->replacements)->toBe(4);
});

it('starts again from 1 in the next capture, so placeholders say nothing across captures', function (): void {
    $pipeline = fullPipeline();

    $first = $pipeline->run(['text' => 'a@x.com and b@x.com']);
    $second = $pipeline->run(['text' => 'b@x.com']);

    expect($first->fields['text'])->toBe('[EMAIL_1] and [EMAIL_2]')->and($second->fields['text'])->toBe('[EMAIL_1]');
});

it('is deterministic: the same input gives the same output every time', function (): void {
    $input = ['messages' => [['content' => 'x@y.co, 4111111111111111, +27 82 123 4567, x@y.co']]];

    expect(fullPipeline()->run($input)->fields)->toBe(fullPipeline()->run($input)->fields);
});

it('keeps numbers, booleans, null and the shape of the data', function (): void {
    $result = fullPipeline()->run(['n' => 3, 'f' => 1.5, 'b' => true, 'null' => null, 'list' => [1, 2, 3], 'empty' => [], 'text' => '']);

    expect($result->fields)->toBe(['n' => 3, 'f' => 1.5, 'b' => true, 'null' => null, 'list' => [1, 2, 3], 'empty' => [], 'text' => ''])
        ->and($result->replacements)->toBe(0);
});

describe('JSON inside text', function (): void {
    it('redacts a JSON string piece by piece and keeps it valid JSON', function (): void {
        $result = fullPipeline()->run(['result' => '{"customer":{"email":"jane@example.com","note":"call 082 123 4567"},"total":12.5,"paid":true}']);

        $decoded = json_decode($result->fields['result'], true);

        expect($decoded)->toBe(['customer' => ['email' => '[EMAIL_1]', 'note' => 'call [PHONE_1]'], 'total' => 12.5, 'paid' => true]);
    });

    it('scrubs values under sensitive keys inside a JSON string', function (): void {
        $result = fullPipeline()->run(['result' => '{"user":"jane","password":"x","token_count":42}']);

        expect(json_decode($result->fields['result'], true))->toBe(['user' => 'jane', 'password' => '[REDACTED]', 'token_count' => 42]);
    });

    it('follows JSON that contains JSON text', function (): void {
        $inner = json_encode(['email' => 'deep@example.com']);
        $result = fullPipeline()->run(['result' => json_encode(['body' => $inner])]);

        expect($result->fields['result'])->not->toContain('deep@example.com')->toContain('[EMAIL_1]');
    });

    it('treats text that only starts like JSON as plain text', function (): void {
        $result = fullPipeline()->run(['text' => '{not json} mail me at jane@example.com']);

        expect($result->fields['text'])->toBe('{not json} mail me at [EMAIL_1]');
    });

    it('redacts a JSON list', function (): void {
        $result = fullPipeline()->run(['result' => '["a@x.com","b@x.com"]']);

        expect($result->fields['result'])->toBe('["[EMAIL_1]","[EMAIL_2]"]');
    });

    it('gives up following JSON that is nested too deeply, but still redacts the text', function (): void {
        $text = 'leak@example.com';

        for ($level = 0; $level < 12; $level++) {
            $text = json_encode(['x' => $text]);
        }

        expect(json_encode(fullPipeline()->run(['result' => $text])->fields))->not->toContain('leak@example.com');
    });
});

describe('sensitive keys', function (): void {
    it('replaces the value under a key that contains a sensitive word, ignoring letter case', function (string $key): void {
        $result = fullPipeline()->run(['payload' => [$key => 'a-value-that-is-not-a-pattern']]);

        expect($result->fields['payload'][$key])->toBe('[REDACTED]')->and($result->replacements)->toBe(1);
    })->with([
        'password', 'PASSWORD', 'user_password', 'Password_Hash', 'db-passwd', 'client_secret', 'ClientSecret', 'access_token', 'X-Api-Key',
        'api_key', 'apiKey', 'Authorization', 'Set-Cookie', 'aws_credentials', 'private_key_pem',
    ]);

    it('leaves keys alone that do not contain a sensitive word', function (string $key): void {
        $result = fullPipeline()->run(['payload' => [$key => 'plain value']]);

        expect($result->fields['payload'][$key])->toBe('plain value');
    })->with(['name', 'email_subject', 'author', 'description', 'keyboard', 'secure']);

    it('replaces a whole list or map under a sensitive key', function (): void {
        $result = fullPipeline()->run(['payload' => ['credentials' => ['user' => 'x', 'pass' => 'y'], 'ok' => 'fine']]);

        expect($result->fields['payload'])->toBe(['credentials' => '[REDACTED]', 'ok' => 'fine']);
    });

    it('keeps numbers, booleans and null under a sensitive key', function (): void {
        $result = fullPipeline()->run(['usage' => ['max_tokens' => 100, 'token_limit' => 5.5, 'token_logging' => true, 'secret_santa' => null]]);

        expect($result->fields['usage'])->toBe(['max_tokens' => 100, 'token_limit' => 5.5, 'token_logging' => true, 'secret_santa' => null])
            ->and($result->replacements)->toBe(0);
    });

    it('does not replace an empty string under a sensitive key', function (): void {
        expect(fullPipeline()->run(['password' => ''])->fields)->toBe(['password' => '']);
    });

    it('works inside lists of messages and tool calls', function (): void {
        $result = fullPipeline()->run(['tool_calls' => ['calls' => [['name' => 'login', 'arguments' => ['username' => 'jane', 'Password' => 'hunter22']]]]]);

        expect($result->fields['tool_calls']['calls'][0]['arguments'])->toBe(['username' => 'jane', 'Password' => '[REDACTED]']);
    });

    it('can be turned off with an empty list of words', function (): void {
        expect(fullPipeline([])->run(['password' => 'plain'])->fields)->toBe(['password' => 'plain']);
    });
});

it('runs the redactors in the order they are given, so a specific pattern wins over a general one', function (): void {
    // A 13 digit South African ID is also a number that could be a card or a phone number.
    $id = '8001015009087';

    expect(fullPipeline()->redactText("ID {$id}"))->toBe('ID [SA_ID_1]');

    $cardFirst = new RedactionPipeline([new CardRedactor, new SouthAfricanIdRedactor]);

    expect($cardFirst->redactText("ID {$id}"))->toBe('ID [CARD_1]');
});

it('runs a custom redactor that is added to the list', function (): void {
    $custom = new class implements Redactor
    {
        public function name(): string
        {
            return 'customer-number';
        }

        public function redact(string $text, RedactionContext $context): string
        {
            return (string) preg_replace_callback('/CUST-\d{6}/', fn (array $m): string => $context->placeholder('CUSTOMER', $m[0]), $text);
        }
    };

    $pipeline = new RedactionPipeline([$custom, new EmailRedactor]);

    expect($pipeline->redactText('CUST-123456 wrote from a@b.co about CUST-123456 and CUST-654321'))
        ->toBe('[CUSTOMER_1] wrote from [EMAIL_1] about [CUSTOMER_1] and [CUSTOMER_2]');
});

it('with no redactors changes nothing but still scrubs keys', function (): void {
    $pipeline = new RedactionPipeline([], ['password']);

    expect($pipeline->run(['a' => 'x@y.co', 'password' => 'p'])->fields)->toBe(['a' => 'x@y.co', 'password' => '[REDACTED]']);
});

it('is safe to run again on text that is already redacted', function (): void {
    $once = fullPipeline()->run(['text' => 'jane@example.com 4111 1111 1111 1111 api_key=abc12345678 +27 82 123 4567'])->fields;
    $twice = fullPipeline()->run($once)->fields;

    expect($twice)->toBe($once);
});

it('reads every placeholder as plain text that no redactor matches', function (): void {
    foreach (['[EMAIL_1]', '[CARD_12]', '[SA_ID_3]', '[IBAN_1]', '[SECRET_2]', '[PHONE_9]', '[REDACTED]'] as $placeholder) {
        expect(fullPipeline()->redactText("see {$placeholder} here"))->toBe("see {$placeholder} here");
    }
});
