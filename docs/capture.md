# Capture

Capture saves a small sample of real requests, so that they can be replayed on a different model. It is **off** until you turn it on.

Read this page before you turn it on. Capture stores the content of requests. It protects that content, but it cannot promise that every personal detail is removed.

## What it is for, and what it is not for

Capture exists for one job: to give a replay (a later release) real traffic to run on a candidate model. It is not a log, an audit trail or an analytics tool. Keep the sample small, keep it for a short time, and turn it off when you are done.

## Set up

```bash
php artisan vendor:publish --tag=sunset-migrations
php artisan migrate
```

Then choose a sample rate. In `.env`:

```
SUNSET_CAPTURE_SAMPLE_RATE=0.05
```

`0` (the default) is off. `0.05` captures about 1 request in 20. `1` captures every request, up to the daily cap.

Add the cleanup to your scheduler. It is not scheduled for you:

```php
// routes/console.php
Schedule::command('sunset:prune')->daily();
```

## What is stored

For each captured request:

| Stored | How |
| --- | --- |
| Agent class, provider, model, resolved model | Plain text. |
| Time of the capture, run time (ms), token counts, number of tool calls | Plain text. |
| Whether the output was cut, and how many values were redacted | Plain text. |
| A keyed hash of the user (see "Forgetting a user") | Plain text. Never the user id. |
| **Instructions, messages, tool definitions, tool calls and their results, the output schema, the response** | **Redacted, cut to a size limit, then encrypted.** |

**Never stored:** attachments, the model's reasoning text, raw provider responses, the provider's reasoning data on tool calls, API keys.

### What the messages contain

The messages are the ones the SDK really sent in the first step (the history and your prompt). If the SDK did not report them, they are built from the history of the agent and your prompt.

### Instructions: sent, or asked for again

The SDK does not let an outside listener read the instructions it sent. For an agent made with the `agent()` helper (`AnonymousAgent`) the instructions are a plain property, so what is stored is exactly what was sent. The column `instructions_source` says `sent`.

For every other agent, Sunset calls `instructions()` **a second time** and stores that. The column says `recomputed`. If your `instructions()` depends on state that has changed (the current time, a database value, the signed-in user), the stored text can be different from what was sent. A replay warns about this. If the second call fails, the instructions are left out and the column says `none`.

The same applies to `tools()`: it is called again for a captured request, to read the definitions. Tools are never run.

If your `instructions()` or `tools()` is slow or has side effects, keep that agent out of capture with `#[WithoutCapture]`.

## Order of work

1. The request is made as normal. Capture does not change it.
2. The sampler decides, at the start of the run, whether this run is picked.
3. When the run completes, Sunset reads what it needs from the SDK.
4. After the response is sent (the work is deferred, and it also runs after a failed request): every field is **redacted**, then **cut** to size, then **encrypted** and saved.

Redaction comes before cutting on purpose. If a card number sat across the size limit and the text were cut first, half of the number would be left, and no redactor could recognise it. After redaction it is a short placeholder.

## Which requests are captured

A request is captured only if all of these hold:

- The sample rate (global, or for the agent) is above 0, and the random draw picks it.
- Capture is not switched off for it (see "Opting out").
- The agent has not reached its daily cap (`max_per_agent_per_day`, default 100, counted per UTC day).
- The run completed. A failed run has no response to capture.
- The run did not pause for tool approval.
- The request had **no attachments**. Their content is never stored, so the request could not be replayed faithfully.

Agents that are used as tools by another agent are captured separately, with the `parent_invocation_id` of the run that called them.

### The daily cap needs a good cache store

The cap is a counter in your cache. It must count correctly across every process and server. Sunset accepts the **Redis**, **Memcached**, **database** and **DynamoDB** cache stores. With any other store (`file`, `array`, `null`), capture **fails closed**: nothing is captured, one warning is written to the log, and the refused requests are counted as `store_not_atomic`.

This is on purpose. With a store that cannot count safely, a cap would not hold, and you would capture more than you asked for.

Options: use one of the four stores (set `capture.cache_store` if your default is a different one), or set `capture.max_per_agent_per_day` to `null` for no cap. With no cap there is no counter, and any store works.

If you use your own cache store class that counts atomically and is shared by all servers, list its class in `capture.atomic_cache_stores`.

## Opting out

- **An agent:** put `#[WithoutCapture]` on the class. Unlike most PHP attributes, it is **inherited**: a class that extends an agent with the attribute is also kept out of capture. A subclass that quietly started capturing would be a privacy leak.
- **A piece of code:** `Sunset::withoutCapture(fn () => ...)`.

  ```php
  use DewaldHugo\Sunset\Facades\Sunset;

  $answer = Sunset::withoutCapture(fn () => $agent->prompt($text));
  ```

  It can be nested, it works even if the callback throws, and it returns what the callback returns. It covers the work that runs **inside** the callback. A job that the callback only puts on a queue runs later, outside it, and is not covered. Use `#[WithoutCapture]` for that.
- **In the config:** `capture.agents` with `'sample_rate' => 0` for that class.

## What was skipped

`php artisan sunset:captures` lists, for each agent and reason, how many requests were picked for capture and then not saved:

| Reason | Meaning |
| --- | --- |
| `daily_cap` | The agent reached its cap for the day. |
| `attachments` | The request had attachments. |
| `pending_approval` | The run stopped to wait for tool approval. |
| `failed` | The run failed. |
| `opted_out` | The agent has `#[WithoutCapture]`, or the code ran inside `Sunset::withoutCapture()`. |
| `store_not_atomic` | The cache store cannot count safely. See above. |
| `capture_error` | Something went wrong while building or saving the capture. The reason is in your log. |

Requests that the sampler did not pick are not counted. That is almost every request.

## Encryption

The content columns are encrypted before they are saved, with the app key (`APP_KEY`) by default. `APP_PREVIOUS_KEYS` works for rotation, as for the rest of your app.

### A separate key (optional)

Set `SUNSET_CAPTURE_KEY` to give captures their own key. Create one with:

```bash
php artisan key:generate --show
```

Then captures are encrypted with that key only. Your app key cannot read them.

A key written as `base64:...` may have spaces around it. A key written without the prefix is used **exactly as written**, byte for byte, and spaces or new lines at its ends are part of the key. Use the `base64:` form.

### Rotating or removing the capture key

**If you change `SUNSET_CAPTURE_KEY` and do not move the old key to `SUNSET_CAPTURE_PREVIOUS_KEYS`, every existing capture becomes unreadable.** This is by design. It is how a capture key is destroyed: remove the key and the stored content cannot be read by anyone. To rotate without losing captures:

```
SUNSET_CAPTURE_KEY=base64:NEW_KEY...
SUNSET_CAPTURE_PREVIOUS_KEYS=base64:OLD_KEY...
```

Several old keys can be listed, separated by commas. New captures are written with the new key. Old ones stay readable until you remove their key.

The same is true of `APP_KEY` when you do not use a capture key: if you rotate it without `APP_PREVIOUS_KEYS`, existing captures cannot be read.

## Forgetting a user

Each capture can be linked to the user it was made for. Sunset saves only a keyed hash of the user's id (an HMAC-SHA256, made with the capture key), never the id. The hash cannot be turned back into the id, and it cannot be matched with the same user in another app.

By default the user is the signed-in user of the default guard. To use something else (a tenant, an account), write a class that implements `DewaldHugo\Sunset\Contracts\ResolvesCaptureSubject`, return an **id** (never an email address or a name), and set it in `capture.subject.resolver`. Set `capture.subject.enabled` to `false` to turn attribution off.

To delete everything that belongs to one user:

```bash
php artisan sunset:forget 42
```

It asks first. Add `--force` to skip the question (it refuses to delete without being asked when it cannot ask). It checks the hash with the current key and with every previous key.

It cannot find captures that were made with attribution turned off, or while nobody was signed in. If you change the capture key and do not keep the old one, hashes made with the old key can no longer be found.

## Looking at what is stored

```bash
php artisan sunset:captures
```

It shows whether capture is on, which key is used, a summary for each agent, the skip counts, and the most recent captures. Options: `--days`, `--agent`, `--limit`.

```bash
php artisan sunset:captures --show=01KB...
```

prints one capture in full as JSON, decrypted. It is the **redacted** content, as stored. In a production environment it asks for confirmation first (use `--force` to skip it; it refuses to print when it cannot ask).

Use it to read real captures from your own app before you rely on the redaction. See "What redaction cannot do" in [redaction.md](redaction.md).

## Keeping captures short

`sunset:prune` deletes captures older than `capture.retention_days` (default 14), skip counts of the same age, and usage rows older than `usage.retention_days` (default 400). It deletes in batches of 1000. `--dry-run` shows what it would delete.

Keep the retention short. Captures have no purpose once the replay they were made for is done.

## Failures never reach your app

Capture runs inside guards. If something fails (the table is missing, the key is wrong, a redactor throws), the request is not affected. The capture is skipped, counted as `capture_error`, and one warning is written to the log. A misconfigured redactor or a missing app key is reported the same way, and does not break the AI call.

## Memory and Octane

The only per-request state is the list of runs that have started and not yet ended. It is bound as a **scoped** service, so Laravel drops it after every request (also under Octane) and every queue job. It also drops runs older than 15 minutes, and it never holds more than 256 runs, in case a run never ends (for example a stream that is not read to the end).

## Replay (a later release)

A replay will keep its own redacted result for every sample it runs, so that its report is still complete after the captures themselves have been pruned.

## Turning it off

Set `SUNSET_CAPTURE_SAMPLE_RATE=0`. Existing captures stay until `sunset:prune` removes them, or you delete the table. To destroy them at once without touching the table, remove the capture key (see above).
