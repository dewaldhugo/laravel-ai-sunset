# Changelog

All notable changes to this package are written here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this package follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Model catalog with a chain of sources: your own config overrides first, then the public LiteLLM list.
- Bundled LiteLLM snapshot, used when the list cannot be downloaded or when downloading is turned off.
- `ModelIdNormalizer` and matching rules for dated snapshots, `-latest` aliases, provider prefixes and Bedrock region prefixes. An unclear match is reported as unknown, never guessed.
- `sunset:catalog:refresh` command.
- `bin/refresh-catalog-snapshot.php` maintainer script.
- GitHub Actions: tests on PHP 8.3, 8.4 and 8.5 with Laravel 12 and 13 (lowest and stable), Pint, and PHPStan level 8.
