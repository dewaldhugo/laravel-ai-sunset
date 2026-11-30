<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use DewaldHugo\Sunset\Support\ProbedTable;

/**
 * The captures table and its database connection.
 */
class CaptureTable extends ProbedTable
{
    protected function tableName(): string
    {
        return CapturedRequest::TABLE;
    }

    protected function connectionKey(): string
    {
        return 'sunset.capture.connection';
    }
}
