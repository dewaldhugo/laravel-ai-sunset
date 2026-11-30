<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Enums;

/**
 * How close a model is to retirement.
 */
enum RetirementStatus: string
{
    /** The retirement date is today or already in the past. */
    case Retired = 'retired';

    /** The retirement date is inside the warning window. */
    case Retiring = 'retiring';

    /** The model is known, and it has no retirement date inside the warning window. */
    case Ok = 'ok';

    /** The model could not be found in the catalog, or the match was ambiguous. */
    case Unknown = 'unknown';
}
