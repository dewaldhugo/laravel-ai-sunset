<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Catalog;

use DewaldHugo\Sunset\Enums\MatchKind;

/**
 * An in-memory lookup table of model records, with the package's matching rules.
 *
 * The rules, in order:
 *
 * 1. An id that matches a record id or alias exactly (ignoring case and provider prefix) wins.
 * 2. For Bedrock, the id is tried again without its region prefix (`us.`, `eu.`).
 * 3. An id ending in `-latest` that is not listed explicitly is not found.
 *    It points at a moving target, so its retirement date is unknowable.
 * 4. An id that carries a date snapshot that is not listed exactly is not found.
 *    A different snapshot has a different retirement date.
 * 5. An id without a date may match a dated record, but only if one distinct
 *    record matches. If several differ, the result is ambiguous.
 *
 * Records that carry identical facts are one record. This removes harmless
 * duplicates such as ids that differ only by case.
 */
final class ModelIndex
{
    /** @var array<string, list<ModelRecord>> */
    private array $exact = [];

    /** @var array<string, list<ModelRecord>> */
    private array $dated = [];

    /**
     * @param  iterable<ModelRecord>  $records
     */
    public function __construct(private readonly ModelIdNormalizer $normalizer, iterable $records = [])
    {
        foreach ($records as $record) {
            $this->add($record);
        }
    }

    /**
     * Add one record to the index. Its id and every alias become searchable.
     */
    public function add(ModelRecord $record): void
    {
        foreach ([$record->modelId, ...$record->aliases] as $id) {
            $normalized = $this->normalizer->normalize($record->provider, $id);

            $this->exact[$this->key($normalized->provider, $normalized->id)][] = $record;

            if ($normalized->date !== null) {
                $this->dated[$this->key($normalized->provider, $normalized->base)][] = $record;
            }
        }
    }

    /**
     * Resolve a provider and model id to a record.
     */
    public function resolve(string $provider, string $model): ModelResolution
    {
        $wanted = $this->normalizer->normalize($provider, $model);

        $steps = [[$this->exact, $wanted->id, MatchKind::Exact]];

        if ($wanted->regionless !== null) {
            $steps[] = [$this->exact, $wanted->regionless, MatchKind::Normalized];
        }

        foreach ($steps as [$table, $id, $kind]) {
            $outcome = $this->lookup($table, $wanted->provider, $id, $kind, $model);

            if ($outcome !== null) {
                return $outcome;
            }
        }

        if ($wanted->isLatest || $wanted->date !== null) {
            return ModelResolution::notFound();
        }

        foreach (array_filter([$wanted->id, $wanted->regionless]) as $id) {
            $outcome = $this->lookup($this->dated, $wanted->provider, $id, MatchKind::Normalized, $model);

            if ($outcome !== null) {
                return $outcome;
            }
        }

        return ModelResolution::notFound();
    }

    /**
     * @param  array<string, list<ModelRecord>>  $table
     */
    private function lookup(array $table, string $provider, string $id, MatchKind $kind, string $requested): ?ModelResolution
    {
        $candidates = $table[$this->key($provider, $id)] ?? [];

        if ($candidates === []) {
            return null;
        }

        $groups = [];

        foreach ($candidates as $candidate) {
            $groups[$candidate->signature()][spl_object_id($candidate)] = $candidate;
        }

        if (count($groups) > 1) {
            $ids = [];

            foreach ($groups as $group) {
                foreach ($group as $candidate) {
                    $ids[$candidate->modelId] = $candidate->modelId;
                }
            }

            $ids = array_values($ids);
            sort($ids);

            return ModelResolution::ambiguous($ids);
        }

        $group = array_values(array_values($groups)[0]);

        foreach ($group as $candidate) {
            if ($candidate->modelId === $requested) {
                return ModelResolution::found($candidate, $kind);
            }
        }

        return ModelResolution::found($group[0], $kind);
    }

    private function key(string $provider, string $id): string
    {
        return $provider.'|'.$id;
    }
}
