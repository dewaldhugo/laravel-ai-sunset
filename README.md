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
| `php artisan sunset:catalog:refresh` | Downloads the latest retirement and price list. See [docs/catalog.md](docs/catalog.md). |

More commands (capture, replay and reports) are planned. See the [changelog](CHANGELOG.md) for what each release adds.

## How it knows the dates

Sunset has a catalog of model retirement dates and prices. It asks these sources in order and uses the first answer:

1. **Your own overrides** in `config/sunset.php`. Use them for private models, negotiated prices and internal dates.
2. **LiteLLM's public list.** Sunset downloads it, caches it for 24 hours, and falls back to a snapshot bundled in the package when the download fails.

If a model id is unclear, for example `gpt-4o` when several dated versions exist with different retirement dates, Sunset reports it as **unknown**. It never guesses.

## Privacy

What Sunset does in this release:

| Question | Answer |
| --- | --- |
| Does it store prompts, responses or user data? | No. |
| What does `sunset:scan` read? | Your PHP files and `config/ai.php`, as text, on your machine. It does not run your code, and it sends nothing anywhere. |
| Does it make network requests? | One kind only: a plain `GET` of LiteLLM's public JSON file from `raw.githubusercontent.com`. It sends no data about your app. |
| Can I turn that request off? | Yes. Set `SUNSET_CATALOG_FETCH=false`. Sunset then uses only the bundled snapshot. |
| Does it store anything in my database? | Only if you run the usage migration: one row per day, per model and per agent class, with counts. No prompts, responses, user data, or per-request rows. See [docs/usage.md](docs/usage.md). |
| Does it contact any Sunset server? | No. No code in this package calls a Sunset service. |

Usage counting is on by default but writes nothing until you run its migration, and you can turn it off with `SUNSET_USAGE_ENABLED=false`. A later release adds optional, opt-in capture of requests for replay. Their privacy details will be listed here when they ship, mode by mode.

## Documentation

- [The scan](docs/scan.md)
- [Usage tracking](docs/usage.md)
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
