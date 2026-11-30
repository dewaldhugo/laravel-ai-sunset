# Redaction

Before anything is saved, capture passes every piece of text through a pipeline of **redactors**. Each redactor finds one kind of sensitive value and replaces it with a placeholder such as `[EMAIL_1]`.

Redaction finds **patterns**. It cannot understand words. Read "What redaction cannot do" below.

## What is replaced

| Redactor | Replaces | Placeholder |
| --- | --- | --- |
| `ApiKeyRedactor` | API keys, tokens and passwords (see below) | `[SECRET_1]` |
| `IbanRedactor` | IBANs that pass the mod-97 check | `[IBAN_1]` |
| `SouthAfricanIdRedactor` | South African ID numbers (13 digits, real date, citizenship digit 0 or 1, Luhn check) | `[SA_ID_1]` |
| `CardRedactor` | Payment card numbers (13 to 19 digits, Luhn check, not starting with 0) | `[CARD_1]` |
| `EmailRedactor` | Email addresses | `[EMAIL_1]` |
| `PhoneRedactor` | Phone numbers (see the rules below) | `[PHONE_1]` |

They run in this order. Specific patterns go first, so that a 13-digit ID is called an ID and not a card, and a card is not taken for a phone number.

### Validated, not just matched

A card number, an ID number and an IBAN are replaced only when they pass their own check digit. A 16-digit order number that fails the Luhn check is left alone. This keeps captures useful, because order numbers and similar ids stay readable. Some long ids pass the check by chance and are replaced too. Replacing too much is the safe mistake.

### Secrets

`ApiKeyRedactor` knows the shapes of keys from OpenAI and Anthropic (`sk-`), Stripe, AWS, GitHub, Slack and Google, JSON web tokens, private key blocks, and `Bearer` tokens. It also replaces the value in an assignment such as `api_key=abc12345`, `"password": "hunter2222"` or `secret: "value"`, keeping the key name. Values shorter than 8 characters in an assignment are left alone.

### Phone numbers

A phone number cannot be validated the way a card can, so the rules are careful. A run of 9 to 15 digits is replaced when it:

- starts with `+` or `00` (an international number), or
- is written in groups of two or more digits, split by spaces, dashes or brackets (`082 123 4567`, `(555) 123-4567`), or
- is exactly 10 digits starting with `0`.

Dates, times, IP addresses, version numbers, prices and plain long numbers are left alone. The rules miss some real numbers and replace a few things that are not phone numbers.

## Placeholders

- The **same value** gets the **same placeholder** everywhere inside **one capture**. `Jane@Example.com` in the instructions, in a tool argument and in the response is `[EMAIL_1]` each time. A reader can still see that they are the same address.
- Numbers are compared in a normal form: `4111 1111 1111 1111` and `4111-1111-1111-1111` are one card. `+27 82 123 4567` and `0027 82 123 4567` are one number.
- Every capture starts again at 1. Placeholders say nothing across captures.
- Redaction is deterministic. The same input always gives the same output.
- Running the pipeline on text that is already redacted changes nothing.

## Keys

A value under a key that contains one of these words is replaced in full, whatever it holds: `password`, `passwd`, `secret`, `token`, `api_key`, `api-key`, `apikey`, `authorization`, `cookie`, `credential`, `private_key`.

- The match **ignores letter case** and looks **inside** the key. `User_PASSWORD`, `X-Api-Key` and `client_secret` all match.
- Only text and lists are replaced. Numbers, booleans and null are kept, so `max_tokens: 100` stays meaningful.
- A **text** under such a key is replaced, even if it is a harmless value. `token_name: "Standard"` becomes `[REDACTED]`. That is the safe mistake.
- Change the list with `capture.redact_keys`.

## JSON inside text

Tool results are often JSON written as text. When a text is valid JSON (an object or a list), Sunset decodes it, redacts every piece (including keys), and encodes it again, so the result is still valid JSON. It follows JSON inside JSON up to 6 levels deep. A text that only starts with `{` but is not JSON is treated as plain text.

## What redaction cannot do

Redaction does **not** find:

- **Names** of people, companies or places.
- **Addresses** (street, city, postcode).
- Dates of birth, ages, salaries, diagnoses, or any personal detail written in plain words.
- Numbers that have no check digit and no recognisable form, such as account numbers, tax numbers, passport numbers, employee numbers or customer ids.
- Anything inside an attachment (attachments are never stored).
- Personal data in an unusual form, for example a card number with letters between the digits.

That is why capture is off by default, uses a sample, keeps data for a short time, and is encrypted. If your agents handle this kind of data, read real captures with `php artisan sunset:captures --show=ID` before you rely on the redaction, add redactors for your own formats, or keep those agents out of capture with `#[WithoutCapture]`.

## Add your own redactor

Implement `DewaldHugo\Sunset\Contracts\Redactor`:

```php
namespace App\Redaction;

use DewaldHugo\Sunset\Contracts\Redactor;
use DewaldHugo\Sunset\Redaction\RedactionContext;

final class CustomerNumberRedactor implements Redactor
{
    public function name(): string
    {
        return 'customer-number';
    }

    public function redact(string $text, RedactionContext $context): string
    {
        return (string) preg_replace_callback(
            '/\bCUST-\d{6}\b/',
            fn (array $match): string => $context->placeholder('CUSTOMER', $match[0]),
            $text,
        );
    }
}
```

Then list it in `config/sunset.php`. Put it before the general redactors if it must win over them:

```php
'redactors' => [
    App\Redaction\CustomerNumberRedactor::class,
    DewaldHugo\Sunset\Redaction\Redactors\ApiKeyRedactor::class,
    // ... the others
],
```

Rules for a redactor:

- **Ask the context for the placeholder** (`$context->placeholder('LABEL', $identity)`). Do not build one yourself. That is what makes the same value get the same placeholder in one capture. Pass the value in a normal form as `$identity` (for example lower case) so that two ways of writing it are one value.
- **Be deterministic.** No randomness, no dates, no state that survives between calls.
- **Be safe to run on text that is already redacted.** Placeholders look like `[LABEL_1]`. Do not match them.
- **Validate when you can.** A check digit, a known prefix or a length stops you from replacing ordinary text.
- **Never throw on odd input.** If a redactor throws, the whole capture is skipped (and counted as `capture_error`), and nothing is saved. That is the safe result, but you lose the capture.

The class is built by the Laravel container, so it can take dependencies in its constructor. The config accepts only classes that implement `Redactor`.

To try a redactor on a piece of text without saving anything:

```php
use DewaldHugo\Sunset\Redaction\RedactionPipeline;

$pipeline = new RedactionPipeline([new CustomerNumberRedactor], ['password']);

$pipeline->redactText('CUST-123456 wrote to CUST-123456 and CUST-654321');
// "[CUSTOMER_1] wrote to [CUSTOMER_1] and [CUSTOMER_2]"
```

To remove a kind of redaction, take its class out of the list. It is your decision what is safe for your data.

## Size limits and redaction

Each stored field is limited to `capture.max_field_kb` kilobytes (default 64). The limit is applied **after** redaction, so a value that sat across the limit is a short placeholder before any cutting happens. A field that was cut ends with `[truncated by Sunset]`, and the capture is marked `truncated`. A list field is made smaller by shortening its longest texts, so it stays valid. A replay will warn that a truncated capture is not complete.
