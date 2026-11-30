<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset;

use Closure;
use DewaldHugo\Sunset\Capture\CaptureState;
use Illuminate\Contracts\Container\Container;

/**
 * The small public API of the package. Use it through the {@see Facades\Sunset} facade.
 */
class Sunset
{
    public function __construct(private readonly Container $container) {}

    /**
     * Run a callback with capture switched off. Agents that run inside it are never captured.
     *
     * It is safe to nest, and capture comes back even if the callback throws.
     * It covers work that runs inside the callback. A job that the callback only puts on a queue runs
     * later, outside it, and is not covered. Use `#[WithoutCapture]` on the agent for that.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function withoutCapture(Closure $callback): mixed
    {
        $state = $this->container->make(CaptureState::class);

        $state->suppress();

        try {
            return $callback();
        } finally {
            $state->release();
        }
    }
}
