<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Attributes;

use Attribute;

/**
 * Keeps an agent out of capture, whatever the sample rate is.
 *
 * ```php
 * #[WithoutCapture]
 * class PayrollAgent implements Agent { ... }
 * ```
 *
 * Unlike most PHP attributes, this one is inherited: a class that extends an agent with
 * `#[WithoutCapture]` is also kept out of capture. A subclass that silently started capturing
 * would be a privacy leak.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class WithoutCapture
{
    //
}
