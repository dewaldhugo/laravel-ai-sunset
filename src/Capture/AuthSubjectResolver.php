<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use DewaldHugo\Sunset\Contracts\ResolvesCaptureSubject;
use Illuminate\Contracts\Auth\Factory as Auth;
use Throwable;

/**
 * The default subject: the id of the user who is signed in with the default guard, or null when nobody is
 * (for example in a queue job or a console command).
 */
final class AuthSubjectResolver implements ResolvesCaptureSubject
{
    public function __construct(private readonly Auth $auth) {}

    public function resolve(): string|int|null
    {
        try {
            $id = $this->auth->guard()->id();
        } catch (Throwable) {
            return null;
        }

        return is_string($id) || is_int($id) ? $id : null;
    }
}
