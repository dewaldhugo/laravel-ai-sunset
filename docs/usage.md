# Usage tracking and `sunset:usage`

`sunset:scan` shows the models that are **written** in your code. Usage tracking shows the models your app **really called**. This is the exposure view you can trust: it also covers model names that are built at runtime, read from a database, or chosen by a tenant.

## Set up

Tracking is on by default, but it needs one table. Publish the migration and run it:

```bash
php artisan vendor:publish --tag=sunset-migrations
php artisan migrate
```

Without the table, tracking does nothing. It logs one warning that tells you what to do, and your app is not affected.

Then use your app. After a while:

```bash
php artisan sunset:usage
```

## What is stored

One row for each **day, provider, model, resolved model and agent class**. The row holds counts. There is never one row per request.

| Column | Meaning |
| --- | --- |
| `day` | The UTC date. |
| `provider` | The provider name, for example `anthropic`. |
| `model` | The model as your app asked for it. |
| `resolved_model` | The model the provider said it used, when that is different. Often a dated snapshot of an alias. |
| `agent` | The agent class name. |
| `requests` | Requests that completed. |
| `failures` | Attempts that failed. |
| `not_found_failures` | Failures that clearly mean "this model does not exist (any more)". Always part of `failures`. |

**Not stored:** prompts, instructions, responses, tool data, user ids, IP addresses, or anything else about a request.

Rows are small. The table grows by at most one row per day for each model and agent you use.

### Why `resolved_model` matters

Your code may ask for `gpt-4o`. The catalog cannot give that a retirement date, because several dated versions exist with different dates. The provider answers with the exact model it used, for example `gpt-4o-2024-05-13`. `sunset:usage` looks up that exact model first, then falls back to the one you asked for.

## What counts as a request

| Event | Counted as |
| --- | --- |
| A prompt completes (`AgentPrompted`) | `requests` |
| A stream is fully read (`AgentStreamed`) | `requests` |
| A run fails for good (`AgentFailed`) | `failures` |
| An attempt fails and the SDK tries the next provider (`AgentFailedOver`) | `failures`, on the model that failed |

Queued agents are counted in the worker that runs them. A stream that is never read to the end is not counted, because the SDK never fires its event.

A failure that is passed on to the next provider is counted on the model that failed. This is how a retired model that errors, but is rescued by a fallback, still shows up.

### Model-not-found errors

`not_found_failures` is deliberately conservative. A wrong "yes" would blame a healthy model, so when in doubt the failure is only counted as an ordinary failure. A failure is counted as "not found" only when:

1. the provider answered **HTTP 404 with a JSON body that has an `error` entry**. An HTML page, an empty body, or a plain `{"message": ...}` from a proxy does not count, because that usually means a wrong URL, not a missing model; or
2. the error body has one of these codes in `error.code`, `error.type`, `code` or `type`, with any status: `model_not_found`, `model_decommissioned`, `not_found_error`, `DeploymentNotFound`, `invalid_model`; or
3. an AWS error has the code `ResourceNotFoundException`.

Error messages are never matched, because the wording changes between providers and versions. Some real "model missing" errors are therefore counted only as ordinary failures. Examples are a 400 with the text "Model Not Exist", and Bedrock's `ValidationException` for an invalid model id.

## Modes

### `direct` (default)

Each count is added to the table with one `UPDATE`. The first request of a day for a key does an `INSERT` as well.

By default the write is **deferred** (`usage.defer`): it runs after the response has been sent, using Laravel's `defer()` helper, so it adds no time to the request. It is marked `always()`, so it also runs when the request ends in an error page, or the job or command fails. Without that flag, Laravel throws deferred work away on a failed request, and the failures you most want to see would be lost.

Set `usage.defer` to `false` to write at once. Do that for scripts that do not finish through Laravel's HTTP, queue or console kernels, because deferred work only runs there.

If two processes try to insert the same row at the same moment, one of them hits the unique index. The insert runs in its own transaction, which becomes a **savepoint** when your app already has a transaction open. The failed insert is rolled back to the savepoint, so it cannot abort your own transaction (on Postgres, a failed statement otherwise aborts the whole transaction). The count is then added with a second `UPDATE`.

If you want usage writes to stay out of your transactions altogether, set `usage.connection` to a separate connection.

### `buffered`

For high-traffic apps. Requests only touch the cache. A scheduled command writes the counts to the database.

```php
// routes/console.php
Schedule::command('sunset:usage:flush')->everyMinute();
```

Set `SUNSET_USAGE_MODE=buffered`, and use a cache store with atomic counters and locks, such as Redis. (A store without locks is detected, and counts are written to the database directly.)

How it stays correct:

- Each key has counters in the cache that change only with atomic increments and decrements.
- A lock-protected index lists every key that may hold a count. A key is added to it whenever one of its counters moves from 0 to a positive number.
- A flush reads a counter, writes that amount to the database, and only **then** subtracts the same amount. Counts that arrive in between stay in the cache.
- A key leaves the index only when, under the lock, all its counters are 0 again.
- If the lock cannot be taken within `usage.buffer.lock_wait` seconds, or the cache fails, the increment is undone and the count is written to the database directly.
- Counters live for `usage.buffer.ttl` seconds, never less than 25 hours. A counter belongs to one UTC day, so it cannot expire while it is still being counted, as long as the flush runs at least once a day.

**Crashes overcount. They never undercount.** If the process stops after the database write but before the subtraction, the next flush writes that amount again. The stored number is then too high. It is never too low. If the database fails during a flush, nothing is lost: the counts stay in the cache for the next run.

`sunset:usage` flushes the buffer before it reads, so its report includes recent requests.

## `sunset:usage`

```bash
php artisan sunset:usage [--days=30] [--json] [--by-agent] [--fail-within=N]
```

| Option | What it does |
| --- | --- |
| `--days=N` | The window, counting today. Default 30. |
| `--by-agent` | One row for each agent class, instead of one row per model. |
| `--json` | Prints one JSON document and nothing else. |
| `--fail-within=N` | Exits with code 1 if a model in use is retired or retires within N days. |

Unlike the scan, **unknown models are always listed**. They are real traffic.

The table shows status, provider, model (`requested -> resolved`), requests, failures, not-found failures, the number of agents, the last day the model was seen, the retirement date, days left, your planned replacement, and the catalog source. Models that returned "model not found" errors are called out under the table.

### Exit codes

| Code | Meaning |
| --- | --- |
| 0 | The report ran. Nothing is inside the `--fail-within` window (or the option was not used). |
| 1 | A model in use is retired or retires within the window. |
| 2 | The command could not run: bad option, or the table does not exist. |

### JSON

```json
{
  "generated_at": "2026-11-28T12:00:00+00:00",
  "window": { "days": 30, "from": "2026-10-30", "to": "2026-11-28" },
  "summary": { "models": 6, "requests": 750, "failures": 6, "retired": 1, "retiring": 2, "ok": 1, "unknown": 2 },
  "models": [
    {
      "status": "retiring",
      "provider": "openai",
      "driver": "openai",
      "model": "gpt-4o",
      "resolved_model": "gpt-4o-2024-05-13",
      "agent": null,
      "agents": 1,
      "requests": 200,
      "failures": 2,
      "not_found_failures": 0,
      "last_seen": "2026-11-28",
      "retires_on": "2026-12-20",
      "days_remaining": 22,
      "suggested_replacement": null,
      "catalog_source": "litellm",
      "catalog_model": "gpt-4o-2024-05-13",
      "matched_on": "resolved",
      "unknown_reason": null
    }
  ],
  "fail_within": { "days": 30, "exceeded": true, "count": 3 }
}
```

`matched_on` says which model id found the catalog record: `resolved` or `requested`. `fail_within` is present only when you pass `--fail-within`.

## Configuration

```php
// config/sunset.php
'usage' => [
    'enabled' => env('SUNSET_USAGE_ENABLED', true),
    'mode' => env('SUNSET_USAGE_MODE', 'direct'),   // direct | buffered
    'connection' => null,
    'defer' => true,
    'buffer' => ['store' => null, 'ttl' => 172800, 'lock_wait' => 5],
],
```

The retiring label uses `scan.warn_within_days`, the same as the scan.

## In your own tests

The SDK fires its events when you use `Agent::fake()`, so usage is counted in your test database too. If you do not want that, turn tracking off for the test run. In `phpunit.xml`:

```xml
<env name="SUNSET_USAGE_ENABLED" value="false"/>
```

## Limits

- Only text agents are tracked. Calls to embeddings, images, audio and similar features do not fire the events that Sunset listens to.
- Queue workers and the web app must write to the same database for the counts to add up.
- Days are UTC days.
- Usage rows are deleted by `php artisan sunset:prune` once they are older than `usage.retention_days` (default 400). It is not scheduled for you: add `Schedule::command('sunset:prune')->daily();` to your scheduler.
- The write path is plain SQL (`UPDATE`, `INSERT`, and the query builder's `incrementEach`), with no database-specific syntax. It is tested on SQLite in the main test run, and on MySQL 8 and Postgres 16 by a separate CI job (`database.yml`).
- Deferred writes after a failed **console command** or **queue job** rely on Laravel's own handlers, which honour `always()`. They are checked by reading the framework source. They are not covered by a test, because Laravel's test harness does not fire those handlers. Failed HTTP requests are covered by tests.
