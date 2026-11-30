<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

use DewaldHugo\Sunset\Support\ProbedTable;

/**
 * The usage table and its database connection.
 */
class UsageTable extends ProbedTable
{
    /** The table name. */
    public const NAME = 'sunset_model_usage';

    protected function tableName(): string
    {
        return self::NAME;
    }

    protected function connectionKey(): string
    {
        return 'sunset.usage.connection';
    }
}
