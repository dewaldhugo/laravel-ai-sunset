<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use PhpParser\Node\Expr;

/**
 * A method call in the scanned code that might pass a provider or model to an agent.
 *
 * It is kept as a candidate until every class in the project has been read. Only
 * then can the scanner say whether the receiver really is an agent.
 */
final readonly class CallCandidate
{
    /**
     * @param  string  $method  The method name, for example "prompt".
     * @param  array{kind: 'class'|'helper', class: string|null}|null  $receiver  What the call is made on, when it could be worked out.
     * @param  bool  $unpacked  True when the arguments are spread, so positions are unknown.
     * @param  string|null  $contextClass  The class that contains the call.
     */
    public function __construct(
        public string $file,
        public int $line,
        public string $method,
        public ?array $receiver,
        public ?Expr $providerExpr,
        public ?Expr $modelExpr,
        public bool $unpacked,
        public ?string $contextClass,
    ) {}
}
