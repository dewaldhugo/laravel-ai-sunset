# Changelog

All notable changes to this package are written here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this package follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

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
