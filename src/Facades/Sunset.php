<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Facades;

use Closure;
use DewaldHugo\Sunset\Sunset as SunsetManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static mixed withoutCapture(Closure $callback) Run a callback with capture switched off.
 *
 * @see SunsetManager
 */
class Sunset extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return SunsetManager::class;
    }
}
