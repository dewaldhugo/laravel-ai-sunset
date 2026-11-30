<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Contracts\Redactor;
use DewaldHugo\Sunset\Redaction\Luhn;
use DewaldHugo\Sunset\Redaction\RedactionContext;
use DewaldHugo\Sunset\Redaction\Redactors\ApiKeyRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\CardRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\EmailRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\IbanRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\PhoneRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\SouthAfricanIdRedactor;

/**
 * Run one redactor over a text with a new context.
 */
function redactWith(Redactor $redactor, string $text): string
{
    return $redactor->redact($text, new RedactionContext);
}

/**
 * Add the Luhn check digit to a number.
 */
function withLuhnDigit(string $base): string
{
    foreach (range(0, 9) as $digit) {
        if (Luhn::isValid($base.$digit)) {
            return $base.$digit;
        }
    }

    throw new LogicException('Every base has one check digit.');
}

describe('Luhn', function (): void {
    it('accepts numbers with a correct check digit', function (string $number): void {
        expect(Luhn::isValid($number))->toBeTrue();
    })->with(['4111111111111111', '5500000000000004', '340000000000009', '6011111111111117', '4222222222222', '0']);

    it('rejects numbers with a wrong check digit, and anything that is not only digits', function (string $number): void {
        expect(Luhn::isValid($number))->toBeFalse();
    })->with(['4111111111111112', '5500000000000005', '1234567890123456', '', '4111 1111 1111 1111', '411111111111111a']);
});

describe('EmailRedactor', function (): void {
    it('replaces email addresses', function (string $text, string $expected): void {
        expect(redactWith(new EmailRedactor, $text))->toBe($expected);
    })->with([
        'simple' => ['Write to jane@example.com today', 'Write to [EMAIL_1] today'],
        'with a plus tag' => ['jane+news@example.com', '[EMAIL_1]'],
        'with dots and dashes' => ['first.last-name@sub.my-corp.co.za', '[EMAIL_1]'],
        'at the end of a sentence' => ['Mail bob@corp.io.', 'Mail [EMAIL_1].'],
        'in angle brackets' => ['Jane <jane@example.com>', 'Jane <[EMAIL_1]>'],
        'in JSON text' => ['{"to":"a@b.co"}', '{"to":"[EMAIL_1]"}'],
        'two different ones' => ['a@b.co and c@d.co', '[EMAIL_1] and [EMAIL_2]'],
    ]);

    it('gives the same address the same placeholder, whatever its letter case', function (): void {
        expect(redactWith(new EmailRedactor, 'Jane@Example.com, jane@example.com, JANE@EXAMPLE.COM and bob@example.com'))
            ->toBe('[EMAIL_1], [EMAIL_1], [EMAIL_1] and [EMAIL_2]');
    });

    it('leaves text that is not an email address alone', function (string $text): void {
        expect(redactWith(new EmailRedactor, $text))->toBe($text);
    })->with(['at sign only' => 'meet @ noon', 'no domain' => 'user@', 'no dot' => 'user@localhost', 'a handle' => '@jane', 'nothing' => 'hello world']);
});

describe('CardRedactor', function (): void {
    it('replaces valid card numbers, written in any usual way', function (string $text, string $expected): void {
        expect(redactWith(new CardRedactor, $text))->toBe($expected);
    })->with([
        'plain 16 digits' => ['Card 4111111111111111 ok', 'Card [CARD_1] ok'],
        'with spaces' => ['4111 1111 1111 1111', '[CARD_1]'],
        'with dashes' => ['5500-0000-0000-0004', '[CARD_1]'],
        'amex, 15 digits' => ['340000000000009', '[CARD_1]'],
        'old 13 digit visa' => ['4222222222222', '[CARD_1]'],
        'in JSON text' => ['{"pan":"6011111111111117"}', '{"pan":"[CARD_1]"}'],
    ]);

    it('gives the same card the same placeholder, however it is written', function (): void {
        expect(redactWith(new CardRedactor, '4111 1111 1111 1111 then 4111-1111-1111-1111 then 4111111111111111 then 5500000000000004'))
            ->toBe('[CARD_1] then [CARD_1] then [CARD_1] then [CARD_2]');
    });

    it('leaves numbers that fail the Luhn check, or have the wrong length, alone', function (string $text): void {
        expect(redactWith(new CardRedactor, $text))->toBe($text);
    })->with([
        'wrong check digit' => '4111111111111112',
        'order number' => 'Order 1234567890123456',
        'too short' => '41111111111',
        '12 digits' => '411111111111',
        'a card inside a longer number' => '411111111111111122223333',
        'starts with zero' => '0000000000000000',
    ]);

    it('does not redact a number that starts with 0, because no card network uses one', function (): void {
        $number = withLuhnDigit('002782123456');

        expect(redactWith(new CardRedactor, $number))->toBe($number);
    });
});

describe('SouthAfricanIdRedactor', function (): void {
    it('replaces valid ID numbers', function (string $id): void {
        expect(redactWith(new SouthAfricanIdRedactor, "ID {$id}."))->toBe('ID [SA_ID_1].');
    })->with(['8001015009087', '9202204720083', '0102035043086']);

    it('rejects a 13 digit number that fails any one of the checks', function (string $number, string $why): void {
        expect(redactWith(new SouthAfricanIdRedactor, $number))->toBe($number, $why);
    })->with([
        'wrong check digit' => ['8001015009088', 'the Luhn check fails'],
        'month 13' => [withLuhnDigit('801301500908'), 'month 13 is not a date'],
        'day 00' => [withLuhnDigit('800100500908'), 'day 0 is not a date'],
        'day 32' => [withLuhnDigit('800132500908'), 'day 32 is not a date'],
        'february 30th' => [withLuhnDigit('800230500908'), 'no february has 30 days'],
        'citizenship digit 2' => [withLuhnDigit('800101500928'), 'the citizenship digit is 0 or 1'],
        'citizenship digit 9' => [withLuhnDigit('800101500998'), 'the citizenship digit is 0 or 1'],
    ]);

    it('accepts the citizenship digit 1 (a resident)', function (): void {
        $id = withLuhnDigit('800101500918');

        expect(redactWith(new SouthAfricanIdRedactor, $id))->toBe('[SA_ID_1]');
    });

    it('accepts 29 february in a leap year in either century', function (): void {
        expect(redactWith(new SouthAfricanIdRedactor, withLuhnDigit('000229500908')))->toBe('[SA_ID_1]')
            ->and(redactWith(new SouthAfricanIdRedactor, withLuhnDigit('960229500908')))->toBe('[SA_ID_1]');
    });

    it('does not match inside longer numbers', function (): void {
        $text = '80010150090871';

        expect(redactWith(new SouthAfricanIdRedactor, $text))->toBe($text);
    });
});

describe('IbanRedactor', function (): void {
    it('replaces valid IBANs, with or without spaces', function (string $iban): void {
        expect(redactWith(new IbanRedactor, "Pay to {$iban} please"))->toBe('Pay to [IBAN_1] please');
    })->with([
        'GB82WEST12345698765432',
        'GB82 WEST 1234 5698 7654 32',
        'DE89370400440532013000',
        'DE89 3704 0044 0532 0130 00',
        'FR1420041010050500013M02606',
        'NL91ABNA0417164300',
        'ES9121000418450200051332',
        'CH9300762011623852957',
        'IT60X0542811101000000123456',
        'BE68539007547034',
    ]);

    it('gives the same IBAN the same placeholder with or without spaces', function (): void {
        expect(redactWith(new IbanRedactor, 'GB82 WEST 1234 5698 7654 32 and GB82WEST12345698765432'))->toBe('[IBAN_1] and [IBAN_1]');
    });

    it('keeps the words after an IBAN that runs into them', function (): void {
        expect(redactWith(new IbanRedactor, 'GB82 WEST 1234 5698 7654 32 is the account'))->toBe('[IBAN_1] is the account');
    });

    it('leaves a value with a wrong check number alone', function (string $text): void {
        expect(redactWith(new IbanRedactor, $text))->toBe($text);
    })->with([
        'last digit changed' => 'GB82 WEST 1234 5698 7654 33',
        'compact, last digit changed' => 'DE89370400440532013001',
        'too short' => 'GB82 WEST 12',
        'a product code' => 'AB12 CDEF GHIJ KLMN',
        'plain words' => 'This is not an account number',
    ]);
});

describe('ApiKeyRedactor', function (): void {
    it('replaces the known key shapes', function (string $secret): void {
        expect(redactWith(new ApiKeyRedactor, "use {$secret} now"))->toBe('use [SECRET_1] now');
    })->with([
        'OpenAI key' => 'sk-abcdefghijklmnopqrstuvwxyz0123456789',
        'OpenAI project key' => 'sk-proj-abcdefghijklmnopqrstuvwxyz0123456789',
        'Anthropic key' => 'sk-ant-api03-abcdefghijklmnopqrstuvwxyz0123456789',
        'Stripe live key' => 'sk_live_abcdefghijklmnop1234',
        'Stripe test key' => 'rk_test_abcdefghijklmnop1234',
        'AWS access key' => 'AKIAIOSFODNN7EXAMPLE',
        'AWS temporary key' => 'ASIAIOSFODNN7EXAMPLE',
        'GitHub token' => 'ghp_abcdefghijklmnopqrstuvwxyz0123456789',
        'GitHub fine grained token' => 'github_pat_11ABCDEFG0abcdefghijkl_abcdefghijklmnopqrstuvwxyz0123456789abcdefghijklmnop',
        'Slack token' => 'xoxb-1234567890-abcdefghij',
        'Google key' => 'AIzaSyA1234567890abcdefghijklmnopqrstuv',
        'JSON web token' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.abcdefghijklmnop',
    ]);

    it('replaces a private key block', function (): void {
        $text = "key:\n-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA\nabc\n-----END RSA PRIVATE KEY-----\nend";

        expect(redactWith(new ApiKeyRedactor, $text))->toBe("key:\n[SECRET_1]\nend");
    });

    it('keeps the word Bearer and replaces the token', function (): void {
        expect(redactWith(new ApiKeyRedactor, 'Authorization: Bearer abcdefghijklmnop1234567890'))->toBe('Authorization: Bearer [SECRET_1]');
    });

    it('keeps the key and the quotes in an assignment, and replaces the value', function (string $text, string $expected): void {
        expect(redactWith(new ApiKeyRedactor, $text))->toBe($expected);
    })->with([
        'equals sign' => ['api_key=abc12345678', 'api_key=[SECRET_1]'],
        'colon and space' => ['password: hunter2222', 'password: [SECRET_1]'],
        'quoted value' => ['secret = "s3cr3t-value"', 'secret = "[SECRET_1]"'],
        'JSON style' => ['{"password": "hunter2222"}', '{"password": "[SECRET_1]"}'],
        'JSON style, single quotes' => ["'token':'abcdef123456'", "'token':'[SECRET_1]'"],
        'capital letters' => ['API-KEY: ABCDEFGH1234', 'API-KEY: [SECRET_1]'],
        'access token' => ['access_token=abcdefgh1234', 'access_token=[SECRET_1]'],
    ]);

    it('leaves short values and ordinary words alone', function (string $text): void {
        expect(redactWith(new ApiKeyRedactor, $text))->toBe($text);
    })->with([
        'short password' => 'password: abc',
        'the word alone' => 'Please enter your password.',
        'a sentence about keys' => 'The api key is in the vault.',
        'sk in a word' => 'task-force-of-people-working-late',
        'near miss' => 'sk-short',
    ]);

    it('does not redact a placeholder again', function (): void {
        $once = redactWith(new ApiKeyRedactor, 'api_key=abc12345678');

        expect(redactWith(new ApiKeyRedactor, $once))->toBe('api_key=[SECRET_1]');
    });
});

describe('PhoneRedactor', function (): void {
    it('replaces phone numbers in the usual forms', function (string $number): void {
        expect(redactWith(new PhoneRedactor, "Call {$number} now"))->toBe('Call [PHONE_1] now');
    })->with([
        'international with spaces' => '+27 82 123 4567',
        'international, no spaces' => '+27821234567',
        'international, dashes' => '+1-555-123-4567',
        'with 00 prefix' => '0027 82 123 4567',
        'local with spaces' => '082 123 4567',
        'local with dashes' => '082-123-4567',
        'local, no spaces' => '0821234567',
        'US style with brackets' => '(555) 123-4567',
        'UK style' => '+44 20 7946 0958',
    ]);

    it('gives the same number the same placeholder, however it is written', function (): void {
        expect(redactWith(new PhoneRedactor, '+27 82 123 4567 and 0027821234567 and +27-82-123-4567'))->toBe('[PHONE_1] and [PHONE_1] and [PHONE_1]');
        expect(redactWith(new PhoneRedactor, '082 123 4567 and 0821234567 and 083 123 4567'))->toBe('[PHONE_1] and [PHONE_1] and [PHONE_2]');
    });

    it('leaves dates, times, IP addresses, plain long numbers and short numbers alone', function (string $text): void {
        expect(redactWith(new PhoneRedactor, $text))->toBe($text);
    })->with([
        'ISO date' => 'on 2024-01-15',
        'date and time' => 'on 2024-01-15 12:30:00',
        'slash date' => 'on 15/01/2024',
        'IP address' => 'from 192.168.100.200',
        'plain 11 digit number' => 'id 12345678901',
        'plain 10 digit number not starting with 0' => 'id 1234567890',
        'a year' => 'in 2024',
        'a price' => 'costs 1,234,567.89',
        'a short number' => 'call 555-1234',
        'a version' => 'version 1.2.3',
    ]);
});
