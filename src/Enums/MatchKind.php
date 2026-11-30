<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Enums;

/**
 * How a model id was matched to a catalog record.
 */
enum MatchKind: string
{
    /** The id matched a catalog id (ignoring case and a provider prefix). */
    case Exact = 'exact';

    /** The id matched after removing a region prefix or after dropping a date from the catalog id. */
    case Normalized = 'normalized';
}
