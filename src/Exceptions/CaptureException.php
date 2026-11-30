<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Exceptions;

use RuntimeException;

/**
 * Thrown when capture is configured wrongly, for example with a key that is not valid.
 */
class CaptureException extends RuntimeException {}
