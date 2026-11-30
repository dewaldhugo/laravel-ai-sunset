# The model catalog

The catalog answers two questions about a model: when does it retire, and what does it cost.

## How a lookup works

Sunset asks each source in `sunset.catalog.chain` in order.

- The first source that **finds** the model wins.
- A source that **does not know** the model passes it to the next source.
- A source that says the model is **ambiguous** ends the search. The result is "unknown". A later source is not allowed to pick an answer that an earlier source refused to give.

The default chain is `['config', 'litellm']`.

## Sources

### `config`: your own records

Add records under `catalog.overrides` in `config/sunset.php`:

```php
'overrides' => [
    [
        'provider' => 'openai',
        'model' => 'ft:gpt-4o:acme:support:abc123',
        'retires_on' => '2027-03-01',
        'replacement' => 'openai:gpt-5',
        'input_per_million' => 3.75,
        'output_per_million' => 15.0,
    ],
],
```

A record here **replaces** the whole record from later sources. It does not merge with it. If you set only `retires_on`, the prices for that model will be unknown.

Bad config fails loudly with the position of the bad item, for example `sunset.catalog.overrides[2].retires_on`.

### `litellm`: the public list

LiteLLM publishes a JSON file with prices and, for many models, a `deprecation_date`. Sunset keeps only text models and only the fields it needs.

Load order:

1. The cache (default: 24 hours).
2. A fresh download.
3. The snapshot bundled in `resources/catalog/litellm-snapshot.json`.

A failed download is written to the log once and never stops a command. After a failure Sunset waits 5 minutes (`failure_backoff`) before it tries again.

LiteLLM has **no field for a replacement model**. In this open-source package, replacements come only from your own overrides.

## Running without internet access

Set this in your environment:

```
SUNSET_CATALOG_FETCH=false
```

Sunset then uses only the bundled snapshot and never makes a request. The snapshot is only as fresh as the package release, so update the package regularly.

## How model ids are matched

The same model can be written in many ways. Sunset uses these rules, in order:

1. **Exact match.** Case and a provider prefix such as `gemini/` are ignored.
2. **Bedrock region prefix.** `eu.anthropic.claude-...` is tried again as `anthropic.claude-...`.
3. **`-latest` ids** (and Ollama `:latest`) are unknown unless the catalog lists that exact id. They point at a moving target, so no retirement date is correct for them.
4. **Dated ids** such as `gpt-4o-2024-08-06` match only that exact snapshot. A different snapshot has a different retirement date.
5. **Undated ids** such as `claude-haiku-4-5` may match a dated record, but only if every matching record has the same facts. If the matching records differ (for example `gpt-4o` and three different snapshots), the result is ambiguous and therefore unknown.

Records that carry identical facts count as one record, so harmless duplicates (for example ids that differ only by letter case) do not cause ambiguity.

### Known limits

- Dates without a year (`gpt-4-0613`) or with a two-digit year and month (`mistral-large-2411`) are not read as dates. Such ids match only exactly.
- Azure uses your deployment name as the model id. Names that you chose yourself will not be in any public catalog. Add them as overrides.
- `openai-compatible` providers can serve any model. Add overrides for them.

## Commands

### `sunset:catalog:refresh`

Downloads the list now and replaces the cached copy. It exits with a non-zero code if the download fails, or if fetching is turned off.

## Rebuilding the bundled snapshot

Only package maintainers need this:

```bash
php bin/refresh-catalog-snapshot.php                  # download
php bin/refresh-catalog-snapshot.php --from=file.json # use a local copy
```

The script refuses to write a snapshot with fewer than 100 models.
