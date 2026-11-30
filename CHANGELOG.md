# Changelog

All notable changes to this package are written here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this package follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Capture: saves a sample of real requests for a later replay. Off until `SUNSET_CAPTURE_SAMPLE_RATE` is above 0. Per-agent rates and daily caps, a fail-closed check of the cache store, and skip counts per agent and reason. See `docs/capture.md`.
- Redaction pipeline with six validated redactors (API keys and secrets, IBAN, South African ID, payment card, email, phone), deterministic placeholders within one capture, case-insensitive key scrubbing, and JSON-aware redaction. Add your own with `Contracts\Redactor`. See `docs/redaction.md`.
- Every stored field is redacted first, then cut to `capture.max_field_kb`, then encrypted.
- Encrypted storage with the app key, or a separate `SUNSET_CAPTURE_KEY` with `SUNSET_CAPTURE_PREVIOUS_KEYS`. Changing the capture key without keeping the old one makes existing captures unreadable, by design.
- `instructions_source` on each capture says whether the instructions were sent (`AnonymousAgent`), asked for again (`recomputed`), or unavailable (`none`).
- Opt-outs: the `#[WithoutCapture]` attribute (inherited by child classes), `Sunset::withoutCapture()`, and a per-agent rate of 0.
- A keyed `subject_hash` (HMAC-SHA256 of the user id) and `sunset:forget {userId}` to delete one user's captures. Attribution is on by default for a signed-in user, and can be changed or turned off.
- `sunset:captures`: an overview of captures and skipped requests, and `--show=ID` to print one decrypted capture (it asks first in production).
- `sunset:prune`: deletes old captures, skip counts and usage rows, in batches, with `--dry-run`.
- `capture` block and `usage.retention_days` in `config/sunset.php`, and the `sunset_captures` and `sunset_capture_skips` tables in a publishable migration.
- Per-request capture state is a scoped service, bounded in size and age, so it cannot grow under Octane or in queue workers.
- Usage tracking: counts requests per day, provider, model, resolved model and agent class in one aggregate table (`sunset_model_usage`), never one row per request. No prompt, response or user data is stored. Publish the migration with `php artisan vendor:publish --tag=sunset-migrations`.
- `sunset:usage`: the models the app really used in the last N days, joined to retirement data, with `--days`, `--by-agent`, `--json` and `--fail-within`. The catalog is asked about the model the provider reported first, because an alias such as `gpt-4o` is ambiguous on its own.
- Failures are counted too: final failures, attempts that failed over to the next provider, and failures that clearly mean the model is unknown or retired (`not_found_failures`). The classifier is conservative. See `docs/usage.md`.
- Direct mode writes after the response with `defer()->always()`, so failed requests are still recorded. The insert runs in a savepoint, so a unique-key race cannot abort the app's own Postgres transaction.
- Buffered mode: counts in the cache with a lock-protected index, and `sunset:usage:flush` writes them to the database. A crash overcounts and never undercounts.
- `usage` block in `config/sunset.php`.
- GitHub Actions job `database`: runs the database tests on MySQL 8 and Postgres 16.
- `sunset:scan`: finds the AI models a project uses in `config/ai.php`, agent classes and calls, and shows when each retires. Options: `--json`, `--fail-within=N`, `--include-unknown`, `--path`. See `docs/scan.md`.
- The scan reads files as text with `nikic/php-parser`. It never runs project code.
- The scan picks a provider and model in the same order as `laravel/ai`: call arguments, `provider()` and `model()`, `#[Provider]` and `#[Model]`, then the provider default. It handles failover lists, `#[UseCheapestModel]` and `#[UseSmartestModel]`, inherited methods, traits, enums, class constants, and `config()` and `env()` lookups. Attributes are not inherited, as in PHP.
- A footer that lists what a static scan cannot see.
- `scan` block in `config/sunset.php`: `paths`, `exclude` and `warn_within_days`.
- Model catalog with a chain of sources: your own config overrides first, then the public LiteLLM list.
- Bundled LiteLLM snapshot, used when the list cannot be downloaded or when downloading is turned off.
- `ModelIdNormalizer` and matching rules for dated snapshots, `-latest` aliases, provider prefixes and Bedrock region prefixes. An unclear match is reported as unknown, never guessed.
- `sunset:catalog:refresh` command.
- `bin/refresh-catalog-snapshot.php` maintainer script.
- GitHub Actions: tests on PHP 8.3, 8.4 and 8.5 with Laravel 12 and 13 (lowest and stable), Pint, and PHPStan level 8.
