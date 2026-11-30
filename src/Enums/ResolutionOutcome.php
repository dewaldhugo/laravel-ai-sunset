<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Enums;

/**
 * The result type of a catalog lookup.
 */
enum ResolutionOutcome: string
{
    /** Exactly one record matched. */
    case Found = 'found';

    /** No record matched. */
    case NotFound = 'not_found';

    /** More than one different record matched, so the package refuses to pick one. */
    case Ambiguous = 'ambiguous';
}
