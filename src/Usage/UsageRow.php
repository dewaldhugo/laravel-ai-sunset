<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

/**
 * Usage added up over a time window, for one provider and model (and one agent, when split by agent).
 */
final readonly class UsageRow
{
    /**
     * @param  string  $model  The model as requested.
     * @param  string|null  $resolvedModel  The model the provider reported, when it differs.
     * @param  string|null  $agent  Set only when the report is split by agent.
     * @param  int  $agents  How many different agent classes used this model.
     * @param  string  $lastSeen  The most recent day, as `YYYY-MM-DD`.
     */
    public function __construct(
        public string $provider,
        public string $model,
        public ?string $resolvedModel,
        public ?string $agent,
        public int $agents,
        public int $requests,
        public int $failures,
        public int $notFoundFailures,
        public string $lastSeen,
    ) {}
}
