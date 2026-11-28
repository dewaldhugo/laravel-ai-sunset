# Extending Sunset

Sunset has two places where other code can plug in. This page describes the one that exists today and the one that is planned.

> No code in this package calls a remote Sunset service. There are no licence checks. The `cloud` block in the config is commented out and nothing reads it.

## Add a catalog source (available now)

A catalog source is a class that implements `DewaldHugo\Sunset\Contracts\CatalogSource`:

```php
use DewaldHugo\Sunset\Catalog\ModelRecord;
use DewaldHugo\Sunset\Catalog\ModelResolution;
use DewaldHugo\Sunset\Contracts\CatalogSource;
use DewaldHugo\Sunset\Enums\MatchKind;

final class InternalRegistryCatalog implements CatalogSource
{
    public function name(): string
    {
        return 'internal-registry';
    }

    public function resolve(string $provider, string $modelId): ModelResolution
    {
        $row = $this->lookup($provider, $modelId); // your own storage or API

        if ($row === null) {
            return ModelResolution::notFound();
        }

        return ModelResolution::found(new ModelRecord(
            provider: $provider,
            modelId: $modelId,
            deprecationDate: ModelRecord::parseDate($row['retires_on']),
            suggestedReplacement: $row['replacement'],
            source: $this->name(),
        ), MatchKind::Exact);
    }
}
```

Then list it in the chain. Put it first if it should have the final say:

```php
// config/sunset.php
'catalog' => [
    'chain' => [App\Sunset\InternalRegistryCatalog::class, 'config', 'litellm'],
],
```

The class is built by the Laravel container, so it can take dependencies in its constructor.

### Rules for a source

- Return `notFound()` when you do not know the model. The next source then gets a turn.
- Return `ambiguous([...ids])` when more than one different record could match. The search ends and the model is reported as unknown.
- Never guess. A wrong retirement date is worse than an unknown one.
- Keep `resolve()` fast. A scan can call it many times. Load your data once and reuse it.

### Where a hosted catalog would plug in

A hosted catalog is just one more `CatalogSource`, placed first in the chain. A hosted client would:

1. Implement `CatalogSource`.
2. Be added to `sunset.catalog.chain` before `'config'`.
3. Return `notFound()` on any network error, so the local sources still work.

Nothing else in Sunset needs to change.

## Add a report sink (planned)

Reports arrive in a later milestone. They will be written through a `ReportSink` interface, with a local filesystem implementation first. Another sink, such as one that posts to a pull request, will be added the same way as a catalog source: implement the interface and register it in the config. This page will describe the interface when it ships.
