<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

use DewaldHugo\Sunset\Catalog\ModelRecord;
use DewaldHugo\Sunset\Enums\RetirementStatus;

/**
 * A usage row together with what the catalog knows about the model.
 */
final readonly class UsageEntry
{
    /**
     * @param  'resolved'|'requested'|null  $matchedOn  Which model id found the catalog record.
     * @param  string|null  $unknownReason  "not_in_catalog" or "ambiguous" for an unknown status.
     * @param  list<string>  $candidates  For an ambiguous result: the catalog ids that matched.
     */
    public function __construct(
        public UsageRow $row,
        public RetirementStatus $status,
        public ?ModelRecord $record,
        public ?int $daysRemaining,
        public ?string $driver,
        public ?string $matchedOn,
        public ?string $unknownReason = null,
        public array $candidates = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'provider' => $this->row->provider,
            'driver' => $this->driver,
            'model' => $this->row->model,
            'resolved_model' => $this->row->resolvedModel,
            'agent' => $this->row->agent,
            'agents' => $this->row->agents,
            'requests' => $this->row->requests,
            'failures' => $this->row->failures,
            'not_found_failures' => $this->row->notFoundFailures,
            'last_seen' => $this->row->lastSeen,
            'retires_on' => $this->record?->deprecationDate?->format('Y-m-d'),
            'days_remaining' => $this->daysRemaining,
            'suggested_replacement' => $this->record?->suggestedReplacement,
            'catalog_source' => $this->record?->source,
            'catalog_model' => $this->record?->modelId,
            'matched_on' => $this->matchedOn,
            'unknown_reason' => $this->unknownReason,
        ];
    }
}
