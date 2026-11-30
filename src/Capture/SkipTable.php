<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use DewaldHugo\Sunset\Support\ProbedTable;

/**
 * The table that counts requests that were picked for capture but not saved, and its database connection.
 */
class SkipTable extends ProbedTable
{
    /** The table name. */
    public const NAME = 'sunset_capture_skips';

    protected function tableName(): string
    {
        return self::NAME;
    }

    protected function connectionKey(): string
    {
        return 'sunset.capture.connection';
    }
}
