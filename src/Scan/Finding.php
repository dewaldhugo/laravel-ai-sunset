<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use DewaldHugo\Sunset\Catalog\ModelRecord;
use DewaldHugo\Sunset\Enums\RetirementStatus;

/**
 * A model reference together with what the catalog knows about the model.
 */
final readonly class Finding
{
    /**
     * @param  string|null  $driver  The provider driver used to look the model up, for example "openai" for a provider named "openai-eu".
     * @param  string|null  $unknownReason  For an unknown status: "dynamic", "not_in_catalog" or "ambiguous".
     * @param  list<string>  $candidates  For an ambiguous result: the catalog ids that matched.
     */
    public function __construct(
        public ModelReference $reference,
        public RetirementStatus $status,
        public ?ModelRecord $record,
        public ?int $daysRemaining,
        public ?string $driver = null,
        public ?string $unknownReason = null,
        public array $candidates = [],
    ) {}

    /**
     * A one-line explanation of why a model is unknown, or null when it is known.
     */
    public function unknownExplanation(): ?string
    {
        return match ($this->unknownReason) {
            'dynamic' => 'cannot be read from code: '.($this->reference->reason ?? 'unknown reason'),
            'ambiguous' => 'matches more than one catalog entry: '.implode(', ', $this->candidates),
            'not_in_catalog' => 'not in the catalog',
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'location' => $this->reference->location(),
            'file' => $this->reference->file,
            'line' => $this->reference->line,
            'kind' => $this->reference->kind->value,
            'confidence' => $this->reference->confidence,
            'agent' => $this->reference->agent,
            'provider' => $this->reference->provider,
            'driver' => $this->driver,
            'model' => $this->reference->model,
            'retires_on' => $this->record?->deprecationDate?->format('Y-m-d'),
            'days_remaining' => $this->daysRemaining,
            'suggested_replacement' => $this->record?->suggestedReplacement,
            'catalog_source' => $this->record?->source,
            'catalog_model' => $this->record?->modelId,
            'unknown_reason' => $this->unknownReason,
            'note' => $this->unknownExplanation() ?? $this->reference->note,
        ];
    }
}
