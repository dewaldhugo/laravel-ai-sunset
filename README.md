# Laravel AI Sunset

Find out which AI models your `laravel/ai` app uses, and when they retire.

AI providers retire models on fixed dates. Most teams find out late, change the model name, and hope nothing breaks. Sunset tells you early which models you use, when each one retires, and (in later releases) how your own real traffic behaves on a replacement.

> **Status: in development.** This is the first milestone: the model catalog. The commands `sunset:scan`, `sunset:usage`, `sunset:replay` and `sunset:report` are not available yet. See the [changelog](CHANGELOG.md) for what each release adds.

## Requirements

- PHP 8.3 or newer
- Laravel 12 or 13
- `laravel/ai` 1.4 or newer

## Install

```bash
composer require dewaldhugo/laravel-ai-sunset
```

Optional: publish the config file.

```bash
php artisan vendor:publish --tag=sunset-config
```

## What you can do today

Sunset has a catalog of model retirement dates and prices. It asks these sources in order and uses the first answer:

1. **Your own overrides** in `config/sunset.php`. Use them for private models, negotiated prices and internal dates.
2. **LiteLLM's public list.** Sunset downloads it, caches it for 24 hours, and falls back to a snapshot bundled in the package when the download fails.

Refresh the cached list at any time:

```bash
php artisan sunset:catalog:refresh
```

Read [docs/catalog.md](docs/catalog.md) for how models are matched, how to add your own records, and how to run without internet access.

## Privacy

What Sunset does in this release:

| Question | Answer |
| --- | --- |
| Does it store prompts, responses or user data? | No. Nothing is stored except the cached model list. |
| Does it make network requests? | One kind only: a plain `GET` of LiteLLM's public JSON file from `raw.githubusercontent.com`. It sends no data about your app. |
| Can I turn that request off? | Yes. Set `SUNSET_CATALOG_FETCH=false`. Sunset then uses only the bundled snapshot. |
| Does it contact any Sunset server? | No. No code in this package calls a Sunset service. |

Later releases add usage counters and optional, opt-in capture of requests for replay. Their privacy details will be listed here when they ship, mode by mode.

## Documentation

- [Catalog](docs/catalog.md)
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
