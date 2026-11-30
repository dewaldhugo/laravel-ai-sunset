<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Support;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Carbon;

/**
 * A package table and its database connection, with a cheap "does the table exist" check.
 *
 * Once the table is found, the answer is remembered for the process. A missing table is
 * checked again after 5 minutes, so a migration that runs later is noticed without a restart.
 */
abstract class ProbedTable
{
    /** How long, in seconds, a "table is missing" answer is trusted before the check is repeated. */
    private const RECHECK_AFTER = 300;

    private ?bool $exists = null;

    private int $checkedAt = 0;

    public function __construct(private readonly ConnectionResolverInterface $db, private readonly Config $config) {}

    /**
     * The name of the table.
     */
    abstract protected function tableName(): string;

    /**
     * The config key that holds the connection name, for example `sunset.usage.connection`.
     */
    abstract protected function connectionKey(): string;

    /**
     * The connection chosen in the config. Null in the config means the default connection.
     */
    public function connection(): Connection
    {
        $name = $this->config->get($this->connectionKey());

        /** @var Connection $connection */
        $connection = $this->db->connection(is_string($name) ? $name : null);

        return $connection;
    }

    /**
     * Whether the table exists.
     */
    public function exists(): bool
    {
        $now = Carbon::now()->getTimestamp();

        if ($this->exists === true || ($this->exists === false && $now - $this->checkedAt < self::RECHECK_AFTER)) {
            return $this->exists;
        }

        $this->checkedAt = $now;

        return $this->exists = $this->connection()->getSchemaBuilder()->hasTable($this->tableName());
    }

    /**
     * Forget what was learned about the table.
     */
    public function forget(): void
    {
        $this->exists = null;
        $this->checkedAt = 0;
    }
}
