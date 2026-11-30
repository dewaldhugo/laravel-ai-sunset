# Laravel AI Sunset

Find out which AI models your `laravel/ai` app uses, and when they retire.

AI providers retire models on fixed dates. Most teams find out late, change the model name, and hope nothing breaks. Sunset tells you early which models your code uses and when each one retires, and it can fail your CI before the date, not after.

## Requirements

- PHP 8.3 or newer
- Laravel 12 or 13
- `laravel/ai` 1.4 or newer

## Quickstart

```bash
composer require dewaldhugo/laravel-ai-sunset
php artisan vendor:publish --tag=sunset-config   # optional
php artisan sunset:scan
```

You get a table like this:

```
+----------+-------------------------------------+-----------+---------------------------+------------+-----------+
| Status   | Location                            | Provider  | Model                     | Retires    | Days left |
+----------+-------------------------------------+-----------+---------------------------+------------+-----------+
| retired  | app/Ai/Agents/CheapestAgent.php:11  | anthropic | claude-3-haiku-20240307   | 2026-11-01 | -27       |
| retiring | config/ai.php:13                    | anthropic | claude-3-5-haiku-20241022 | 2026-12-10 | 12        |
| ok       | app/Ai/Agents/MethodAgent.php:26    | openai    | gpt-4o                    | 2027-01-14 | 47        |
+----------+-------------------------------------+-----------+---------------------------+------------+-----------+
```

Read [docs/scan.md](docs/scan.md) to see exactly what the scan finds, and what it cannot find.

## Fail CI before a model retires

Add one step to your GitHub Actions workflow:

```yaml
- name: Check AI model retirements
  run: php artisan sunset:scan --fail-within=30
```

The step fails (exit code 1) if any model in your code is retired, or retires within 30 days. Use `--json` if you want to read the result in a script.

## What you can do today

| Command | What it does |
| --- | --- |
| `php artisan sunset:scan` | Finds the models your code and config use, and shows when each retires. See [docs/scan.md](docs/scan.md). |
| `php artisan sunset:usage` | Shows the models your app really called, with request counts and retirement dates. Needs the migration. See [docs/usage.md](docs/usage.md). |
| `php artisan sunset:usage:flush` | Writes buffered usage counts to the database (buffered mode only). |
| `php artisan sunset:captures` | Shows what capture has stored and skipped, and prints one capture in full. See [docs/capture.md](docs/capture.md). |
| `php artisan sunset:prune` | Deletes old captures and old usage rows. Add it to your scheduler. |
| `php artisan sunset:forget {userId}` | Deletes every capture that belongs to one user. |
| `php artisan sunset:catalog:refresh` | Downloads the latest retirement and price list. See [docs/catalog.md](docs/catalog.md). |

More commands (replay and reports) are planned. See the [changelog](CHANGELOG.md) for what each release adds.

## How it knows the dates

Sunset has a catalog of model retirement dates and prices. It asks these sources in order and uses the first answer:

1. **Your own overrides** in `config/sunset.php`. Use them for private models, negotiated prices and internal dates.
2. **LiteLLM's public list.** Sunset downloads it, caches it for 24 hours, and falls back to a snapshot bundled in the package when the download fails.

If a model id is unclear, for example `gpt-4o` when several dated versions exist with different retirement dates, Sunset reports it as **unknown**. It never guesses.

## Privacy

Sunset has three modes. This is exactly what each one stores.

| | Scan | Usage tracking | Capture |
| --- | --- | --- | --- |
| **Turned on** | When you run the command | On by default, but it writes nothing until you run its migration | **Off.** You turn it on with `SUNSET_CAPTURE_SAMPLE_RATE` |
| **Stores in your database** | Nothing | One row per day, model and agent class, with counts | A sample of requests (see below) |
| **Prompts, responses, user data** | Never stored | Never stored | Stored, **redacted and encrypted**, for a short time |
| **Sends data anywhere** | No | No | No |

### Scan

Reads your PHP files and `config/ai.php` as text, on your machine. It does not run your code and sends nothing anywhere. The only network request is described under "Network" below.

### Usage tracking

Stores the day, provider, model, agent class and counts. It never stores prompts, responses, user ids or anything else about a request. Turn it off with `SUNSET_USAGE_ENABLED=false`. See [docs/usage.md](docs/usage.md).

### Capture

Capture saves a **sample** of real requests, so they can be replayed on another model later. It is off until you set a sample rate above 0. For each captured request it stores:

- The instructions, the messages, the tool definitions, the tool calls and their results, the output schema and the response.
- The agent, provider, model, token counts and run time, in plain text.
- A keyed hash of the signed-in user (never the user id), so you can delete a user's captures with `sunset:forget`.

How it is protected:

- **Redacted** before it is saved: email addresses, phone numbers, payment cards, IBANs, South African ID numbers, and API keys, tokens and passwords are replaced with placeholders. Values under keys such as `password` are always replaced.
- **Cut** to a size limit after redaction.
- **Encrypted** with your `APP_KEY`, or with a separate `SUNSET_CAPTURE_KEY` if you set one.
- **Kept short**: 14 days by default. `sunset:prune` deletes older captures.
- **Never stored:** attachments, the model's reasoning, raw provider responses.
- Requests with attachments are not captured at all. Agents with `#[WithoutCapture]`, and code inside `Sunset::withoutCapture()`, are never captured.

**What redaction cannot find:** names, addresses and personal details written in plain words. Read [docs/redaction.md](docs/redaction.md) and look at real captures with `php artisan sunset:captures --show=ID` before you turn capture on for agents that handle personal data. See [docs/capture.md](docs/capture.md).

### Network

| Question | Answer |
| --- | --- |
| Does it make network requests? | One kind only: a plain `GET` of LiteLLM's public JSON file from `raw.githubusercontent.com`. It sends no data about your app. |
| Can I turn that request off? | Yes. Set `SUNSET_CATALOG_FETCH=false`. Sunset then uses only the bundled snapshot. |
| Does it contact any Sunset server? | No. No code in this package calls a Sunset service. |
## Documentation

- [The scan](docs/scan.md)
- [Usage tracking](docs/usage.md)
- [Capture](docs/capture.md)
- [Redaction](docs/redaction.md)
- [The catalog](docs/catalog.md)
- [Extending Sunset](docs/extending.md)
- [Changelog](CHANGELOG.md)
- [Security policy](SECURITY.md)

## Development

```bash
composer install
composer test      # Pest
composer analyse   # PHPStan level 8
composer lint      # Pint (check only)
```

The test suite makes no network calls. Any HTTP request that a test does not fake fails the test.

To rebuild the bundled snapshot (maintainers only):

```bash
php bin/refresh-catalog-snapshot.php
```

## License

MIT. See [LICENSE.md](LICENSE.md).
