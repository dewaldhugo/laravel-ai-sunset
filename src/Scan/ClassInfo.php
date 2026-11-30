<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use PhpParser\Node\Attribute;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * What the scanner remembers about one class, trait, interface or enum it read.
 *
 * Only the parts needed to work out which model an agent uses are kept. Attributes
 * hold the class's own attributes only, because PHP does not inherit them.
 */
final readonly class ClassInfo
{
    /**
     * @param  'class'|'trait'|'interface'|'enum'  $kind
     * @param  list<string>  $traits  Traits used by this class.
     * @param  list<string>  $interfaces  Interfaces this class implements.
     * @param  list<Attribute>  $attributes  The class's own attributes, names already resolved.
     * @param  array<string, ClassMethod>  $methods  Methods by lower-case name.
     * @param  array<string, Expr>  $constants  Constant expressions by name.
     * @param  array<string, Expr|null>  $cases  Enum case values by case name.
     */
    public function __construct(
        public string $fqcn,
        public string $kind,
        public string $file,
        public int $line,
        public bool $abstract,
        public ?string $parent,
        public array $traits,
        public array $interfaces,
        public array $attributes,
        public array $methods,
        public array $constants,
        public array $cases,
    ) {}
}
