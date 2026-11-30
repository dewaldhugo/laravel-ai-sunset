<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Support;

/**
 * A subclass of an agent that is kept out of capture. PHP does not inherit attributes, but this one is
 * read from parent classes on purpose, so this agent is kept out of capture too.
 */
class OptedOutChildAgent extends OptedOutAgent {}
