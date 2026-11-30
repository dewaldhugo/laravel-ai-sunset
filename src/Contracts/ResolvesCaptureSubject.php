<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Contracts;

/**
 * Says which user a captured request belongs to, so that all of that user's captures can be deleted later
 * with `php artisan sunset:forget`.
 *
 * Return the id of the user (or tenant, or any other subject), or null when there is none.
 * Sunset never stores the id itself. It stores an HMAC-SHA256 hash of it, made with the capture key.
 * Return an id and never an email address or a name.
 */
interface ResolvesCaptureSubject
{
    /**
     * The id of the subject of the current request, or null.
     */
    public function resolve(): string|int|null;
}
