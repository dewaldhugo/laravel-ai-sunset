<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Catalog;

/**
 * A model id broken into the parts the catalog needs for matching.
 */
final readonly class NormalizedModelId
{
    /**
     * @param  string  $provider  The laravel/ai provider name.
     * @param  string  $original  The id exactly as given.
     * @param  string  $id  Lower-cased, trimmed, and without a provider prefix. A date or region is kept.
     * @param  string  $base  The same as `$id`, but without the date snapshot.
     * @param  string|null  $date  The snapshot date as `YYYY-MM-DD`, if the id contains one.
     * @param  bool  $isLatest  True for ids that end in `-latest` or `:latest`. These point at a moving target.
     * @param  string|null  $regionless  `$id` without a Bedrock region prefix, if it had one.
     */
    public function __construct(
        public string $provider,
        public string $original,
        public string $id,
        public string $base,
        public ?string $date,
        public bool $isLatest,
        public ?string $regionless,
    ) {}
}
