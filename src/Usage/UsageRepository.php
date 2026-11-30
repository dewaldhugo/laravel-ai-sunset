<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

use Illuminate\Database\Query\Builder;

/**
 * Reads the usage table.
 */
class UsageRepository
{
    public function __construct(private readonly UsageTable $table) {}

    /**
     * Usage since a day (including that day), most used models first.
     *
     * @param  string  $fromDay  `YYYY-MM-DD`, in UTC.
     * @param  bool  $byAgent  Split each model by agent class.
     * @return list<UsageRow>
     */
    public function rows(string $fromDay, bool $byAgent = false): array
    {
        $connection = $this->table->connection();
        $groups = ['provider', 'model', 'resolved_model', ...($byAgent ? ['agent'] : [])];

        /** @var Builder $query */
        $query = $connection->table(UsageTable::NAME)
            ->where('day', '>=', $fromDay)
            ->select($groups)
            ->selectRaw('count(distinct agent) as agents')
            ->selectRaw('sum(requests) as requests')
            ->selectRaw('sum(failures) as failures')
            ->selectRaw('sum(not_found_failures) as not_found_failures')
            ->selectRaw('max(day) as last_seen')
            ->groupBy($groups)
            ->orderByDesc('requests')
            ->orderBy('provider')
            ->orderBy('model');

        $rows = [];

        foreach ($query->get() as $record) {
            $rows[] = new UsageRow(
                provider: (string) $record->provider,
                model: (string) $record->model,
                resolvedModel: $record->resolved_model === null ? null : (string) $record->resolved_model,
                agent: $byAgent && $record->agent !== null ? (string) $record->agent : null,
                agents: (int) $record->agents,
                requests: (int) $record->requests,
                failures: (int) $record->failures,
                notFoundFailures: (int) $record->not_found_failures,
                lastSeen: substr((string) $record->last_seen, 0, 10),
            );
        }

        return $rows;
    }
}
