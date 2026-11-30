<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use PhpParser\Error;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Turns PHP source text into a syntax tree with every class name written out in full.
 *
 * It only reads text. Nothing is included, required or run.
 */
final class PhpFileParser
{
    private ?Parser $parser = null;

    /**
     * @return list<Stmt>
     *
     * @throws Error When the code is not valid PHP.
     */
    public function parse(string $code): array
    {
        $this->parser ??= (new ParserFactory)->createForHostVersion();

        $statements = $this->parser->parse($code) ?? [];

        $traverser = new NodeTraverser(new NameResolver);

        /** @var list<Stmt> $resolved */
        $resolved = $traverser->traverse($statements);

        return $resolved;
    }
}
