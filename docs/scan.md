# `sunset:scan`

```bash
php artisan sunset:scan [--json] [--fail-within=N] [--include-unknown] [--path=*]
```

The scan finds every AI model your project names in code and config. For each one it shows the provider, the model, when the model retires, how many days are left, the replacement you planned (if you set one), and which catalog gave the answer.

It is a **static** scan. It reads your PHP files as text. It never runs your code, never loads your classes, and makes no network request of its own. (The catalog may download LiteLLM's public list. See [catalog.md](catalog.md).)

## What it finds

| Where | What is read |
| --- | --- |
| `config/ai.php` | `providers.<name>.models.text.default`, `cheapest` and `smartest`, with line numbers. Also the default model of the default provider (`ai.default`), because any prompt that names no model uses it. |
| Agent classes | `#[Provider]`, `#[Model]`, `#[UseCheapestModel]`, `#[UseSmartestModel]`, and the `provider()` and `model()` methods. An agent that names no model is reported with the model its provider uses by default. |
| Calls | `prompt`, `stream`, `queue`, `broadcast`, `broadcastNow` and `broadcastOnQueue` calls that pass `provider:` or `model:` (named or by position). |

An agent is a class that implements `Laravel\Ai\Contracts\Agent`, uses `Laravel\Ai\Promptable`, or extends such a class. Abstract classes are skipped. The scan also understands the `agent()` helper.

### It follows the SDK's own rules

The scan picks a provider and model in the same order as `laravel/ai` does:

1. The provider is the call argument, else `provider()`, else `#[Provider]`, else `ai.default`.
2. If the provider is a list (`['openai', 'anthropic']`) or a map (`['openai' => 'gpt-4o']`), each entry is a failover target. The model of the agent is **ignored** in that case, except for the values of a map.
3. Otherwise the model is the call argument, else `model()`, else `#[Model]`.
4. With no model, the provider's default is used. `#[UseSmartestModel]` and `#[UseCheapestModel]` pick the smartest or cheapest model instead. The model names come from the installed SDK and from `ai.providers.<name>.models.text` in your config.

Two details surprise people, and the scan copies both:

- **Attributes are not inherited.** A child class of an agent with `#[Model('x')]` does not use `x`. PHP does not inherit attributes, and the SDK reads only the class itself.
- **Methods are inherited**, from parent classes and traits. The finding points at the file where the method is written.

### What counts as a readable value

Strings, numbers, `null`, arrays of those, `Lab::OpenAI`, class constants, `MyEnum::Case->value`, joined strings, and calls to `config('literal.key', default)` and `env('LITERAL', default)`. The last two are read from your running app.

Anything else is **unreadable**: a variable, a property, a method call, a `model()` with several `return` paths. These are reported as `unknown`, with the reason.

### Call sites and confidence

A call is `certain` when the scan can prove it is made on an agent: the `agent()` helper, `new SomeAgent`, `SomeAgent::make()`, a variable assigned from those in the same function, or a parameter typed as an agent class.

A call is `probable` (marked with `*` in the table) when the receiver is unknown, but the file uses the AI SDK and the model is written as a plain string. A call on a class that the scan knows is **not** an agent is never reported.

## Status

| Status | Meaning |
| --- | --- |
| `retired` | The retirement date is today or in the past. |
| `retiring` | The retirement date is inside the warning window (`scan.warn_within_days`, default 30). |
| `ok` | The model is known and has no date inside the window. A known model with no date at all is `ok`. |
| `unknown` | The model is not in the catalog, matched more than one catalog entry, or cannot be read from code. |

Unknown rows are hidden unless you pass `--include-unknown`. The footer always tells you how many references could not be read.

Rows are sorted with the most urgent first.

## Options

| Option | What it does |
| --- | --- |
| `--json` | Prints one JSON document and nothing else. See below. |
| `--fail-within=N` | Exits with code 1 if any model is retired or retires within N days. Use it in CI. |
| `--include-unknown` | Also lists unknown models, and says why. |
| `--path=*` | Scans this folder or file instead of the folders in config. Repeat it for more than one. |

`--fail-within` counts a model that is already retired. It ignores unknown models. It is separate from `warn_within_days`, which only changes the label.

### Exit codes

| Code | Meaning |
| --- | --- |
| 0 | The scan ran. Nothing is inside the `--fail-within` window (or the option was not used). |
| 1 | At least one model is retired or retires within the window. |
| 2 | The scan could not run, for example a bad option or a bad catalog config. |

## Config

```php
// config/sunset.php
'scan' => [
    'paths' => ['app', 'routes', 'database'],
    'exclude' => ['vendor', 'node_modules', 'storage', 'tests'],
    'warn_within_days' => 30,
],
```

`exclude` takes folder names (skipped at any depth) or paths relative to the project root. `config/ai.php` is always read.

## JSON output

```json
{
  "generated_at": "2026-11-28T12:00:00+00:00",
  "summary": { "total": 35, "retired": 4, "retiring": 9, "ok": 17, "unknown": 5 },
  "findings": [
    {
      "status": "retired",
      "location": "app/Ai/Agents/CheapestAgent.php:11",
      "file": "app/Ai/Agents/CheapestAgent.php",
      "line": 11,
      "kind": "agent-default",
      "confidence": "certain",
      "agent": "App\\Ai\\Agents\\CheapestAgent",
      "provider": "anthropic",
      "driver": "anthropic",
      "model": "claude-3-haiku-20240307",
      "retires_on": "2026-11-01",
      "days_remaining": -27,
      "suggested_replacement": null,
      "catalog_source": "litellm",
      "catalog_model": "claude-3-haiku-20240307",
      "unknown_reason": null,
      "note": "cheapest model of provider anthropic"
    }
  ],
  "blind_spots": {
    "dynamic_references": 4,
    "non_text_calls": 2,
    "files_with_parse_errors": 1,
    "note": "A static scan cannot see model names that are built at runtime, read from a database, or passed through variables."
  },
  "scan": { "files_scanned": 26, "paths": ["app", "routes"], "catalog_sources": ["config", "litellm"] },
  "warnings": ["app/Console/Broken.php could not be parsed and was skipped: ..."],
  "fail_within": { "days": 30, "exceeded": true, "count": 13 }
}
```

- `kind` is one of `config-model`, `config-default`, `agent-attribute`, `agent-method`, `agent-default`, `call-site`.
- `unknown_reason` is `dynamic`, `not_in_catalog` or `ambiguous` for unknown findings.
- `findings` leaves out unknown models unless you pass `--include-unknown`. `summary` always counts them.
- `fail_within` is present only when you pass `--fail-within`.
- `provider` is the name from your config. `driver` is what the catalog was asked, for example `openai` for a provider you named `openai-eu`.

## CI

```yaml
# .github/workflows/models.yml
name: AI model retirements

on:
  schedule:
    - cron: '0 6 * * 1'
  pull_request:

jobs:
  sunset:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
      - run: composer install --no-interaction --prefer-dist
      - name: Fail before a model retires
        run: php artisan sunset:scan --fail-within=30
```

The scan boots your app but does not need a database or API keys. For a run with no internet access, set `SUNSET_CATALOG_FETCH=false`.

## What the scan cannot see

Be careful to read the footer. A static scan cannot find:

- Model names built at runtime, such as `'gpt-'.$version`.
- Models read from a database, a tenant setting, or a request.
- Values passed through variables, properties, or other functions.
- Agents defined in a package under `vendor/` (they are not scanned), unless your own class extends them and the parent is also in a scanned folder.
- On-demand providers built inside `provider()`.
- Calls to embeddings, images, audio, transcription, reranking and classification. They are counted in the footer, but not checked. The catalog covers text models only.

To see the models your app really uses, run [`sunset:usage`](usage.md). It is built from real requests, so it also covers names that are built at runtime.
