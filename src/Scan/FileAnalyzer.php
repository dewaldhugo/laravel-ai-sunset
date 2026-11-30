<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Reads one parsed file. It adds every class to the index and notes calls that may pass a model.
 *
 * The visitor keeps a simple memory of variables inside each function, so that
 * `$agent = SummaryAgent::make(); $agent->prompt(...)` is understood. It does not
 * follow values across functions, properties or files.
 */
final class FileAnalyzer
{
    /**
     * Methods that take a provider and a model, with the argument positions of each.
     *
     * @var array<string, array{provider: int, model: int}>
     */
    private const CALL_POSITIONS = [
        'prompt' => ['provider' => 2, 'model' => 3],
        'stream' => ['provider' => 2, 'model' => 3],
        'queue' => ['provider' => 2, 'model' => 3],
        'broadcast' => ['provider' => 4, 'model' => 5],
        'broadcastnow' => ['provider' => 3, 'model' => 4],
        'broadcastonqueue' => ['provider' => 3, 'model' => 4],
    ];

    /**
     * SDK entry points that are not text generation.
     *
     * @var list<string>
     */
    private const NON_TEXT_CLASSES = [
        'laravel\ai\embeddings',
        'laravel\ai\image',
        'laravel\ai\audio',
        'laravel\ai\transcription',
        'laravel\ai\reranking',
        'laravel\ai\classification',
    ];

    /**
     * Fluent methods that return the same agent, so the receiver stays known.
     *
     * @var list<string>
     */
    private const FLUENT_METHODS = ['withmessages', 'withtools'];

    /**
     * @param  list<Node>  $statements  A tree from {@see PhpFileParser}.
     */
    public function analyze(string $file, array $statements, ClassIndex $index): FileAnalysis
    {
        $visitor = new class($file, $index) extends NodeVisitorAbstract
        {
            /** @var list<CallCandidate> */
            public array $candidates = [];

            /** @var array<string, true> */
            public array $names = [];

            public int $nonTextCalls = 0;

            /** @var array<int, array<string, array{kind: 'class'|'helper', class: string|null}>> */
            private array $scopes = [[]];

            /** @var list<string|null> */
            private array $classes = [];

            public function __construct(private readonly string $file, private readonly ClassIndex $index) {}

            public function enterNode(Node $node): null
            {
                if ($node instanceof Name) {
                    $this->names[$node->toString()] = true;
                }

                if ($node instanceof ClassLike) {
                    $this->enterClass($node);
                }

                if ($node instanceof FunctionLike) {
                    $this->enterFunction($node);
                }

                if ($node instanceof Assign && $node->var instanceof Variable && is_string($node->var->name)) {
                    $this->assign($node->var->name, $node->expr);
                }

                if ($node instanceof MethodCall) {
                    $this->methodCall($node);
                }

                if ($node instanceof StaticCall) {
                    $this->staticCall($node);
                }

                return null;
            }

            public function leaveNode(Node $node): null
            {
                if ($node instanceof ClassLike) {
                    array_pop($this->classes);
                }

                if ($node instanceof FunctionLike) {
                    array_pop($this->scopes);
                }

                return null;
            }

            private function enterClass(ClassLike $node): void
            {
                $fqcn = $node->namespacedName?->toString();
                $this->classes[] = $fqcn;

                if ($fqcn === null || $node->name === null) {
                    return;
                }

                $kind = match (true) {
                    $node instanceof Trait_ => 'trait',
                    $node instanceof Interface_ => 'interface',
                    $node instanceof Enum_ => 'enum',
                    default => 'class',
                };

                $traits = [];
                $constants = [];
                $cases = [];

                foreach ($node->stmts as $statement) {
                    if ($statement instanceof TraitUse) {
                        foreach ($statement->traits as $trait) {
                            $traits[] = $trait->toString();
                        }
                    }

                    if ($statement instanceof ClassConst) {
                        foreach ($statement->consts as $constant) {
                            $constants[$constant->name->toString()] = $constant->value;
                        }
                    }

                    if ($statement instanceof EnumCase) {
                        $cases[$statement->name->toString()] = $statement->expr;
                    }
                }

                $methods = [];

                foreach ($node->getMethods() as $method) {
                    $methods[strtolower($method->name->toString())] = $method;
                }

                $attributes = [];

                foreach ($node->attrGroups as $group) {
                    foreach ($group->attrs as $attribute) {
                        $attributes[] = $attribute;
                    }
                }

                $interfaces = match (true) {
                    $node instanceof Class_, $node instanceof Enum_ => array_values(array_map(static fn (Name $name): string => $name->toString(), $node->implements)),
                    $node instanceof Interface_ => array_values(array_map(static fn (Name $name): string => $name->toString(), $node->extends)),
                    default => [],
                };

                $this->index->add(new ClassInfo(
                    fqcn: $fqcn,
                    kind: $kind,
                    file: $this->file,
                    line: $node->name->getStartLine(),
                    abstract: $node instanceof Class_ && $node->isAbstract(),
                    parent: $node instanceof Class_ && $node->extends !== null ? $node->extends->toString() : null,
                    traits: $traits,
                    interfaces: $interfaces,
                    attributes: $attributes,
                    methods: $methods,
                    constants: $constants,
                    cases: $cases,
                ));
            }

            private function enterFunction(FunctionLike $node): void
            {
                $scope = [];

                foreach ($node->getParams() as $param) {
                    $type = $param->type instanceof NullableType ? $param->type->type : $param->type;

                    if ($param->var instanceof Variable && is_string($param->var->name) && $type instanceof Name) {
                        $scope[$param->var->name] = ['kind' => 'class', 'class' => $type->toString()];
                    }
                }

                $this->scopes[] = $scope;
            }

            private function assign(string $name, Node\Expr $value): void
            {
                $descriptor = $this->describe($value);
                $last = count($this->scopes) - 1;

                if ($descriptor === null) {
                    unset($this->scopes[$last][$name]);

                    return;
                }

                $this->scopes[$last][$name] = $descriptor;
            }

            /**
             * What kind of agent an expression produces, when that is obvious from the code.
             *
             * @return array{kind: 'class'|'helper', class: string|null}|null
             */
            private function describe(Node\Expr $expr): ?array
            {
                if ($expr instanceof New_ && $expr->class instanceof Name) {
                    return ['kind' => 'class', 'class' => $expr->class->toString()];
                }

                if ($expr instanceof StaticCall && $expr->class instanceof Name && $expr->name instanceof Identifier && strtolower($expr->name->toString()) === 'make') {
                    return ['kind' => 'class', 'class' => $expr->class->toString()];
                }

                if ($expr instanceof FuncCall && $expr->name instanceof Name && strtolower($expr->name->toString()) === 'laravel\ai\agent') {
                    return ['kind' => 'helper', 'class' => null];
                }

                if ($expr instanceof MethodCall && $expr->name instanceof Identifier && in_array(strtolower($expr->name->toString()), FileAnalyzer::fluentMethods(), true)) {
                    return $this->describe($expr->var);
                }

                if ($expr instanceof Variable && is_string($expr->name)) {
                    if ($expr->name === 'this') {
                        $class = end($this->classes);

                        return $class === false || $class === null ? null : ['kind' => 'class', 'class' => $class];
                    }

                    return $this->scopes[count($this->scopes) - 1][$expr->name] ?? null;
                }

                return null;
            }

            private function methodCall(MethodCall $node): void
            {
                if (! $node->name instanceof Identifier) {
                    return;
                }

                $positions = FileAnalyzer::callPositions()[strtolower($node->name->toString())] ?? null;

                if ($positions === null) {
                    return;
                }

                [$provider, $providerUnpacked] = $this->argument($node->getArgs(), $positions['provider'], 'provider');
                [$model, $modelUnpacked] = $this->argument($node->getArgs(), $positions['model'], 'model');
                $unpacked = $providerUnpacked || $modelUnpacked;

                if ($provider === null && $model === null && ! $unpacked) {
                    return;
                }

                $class = end($this->classes);

                $this->candidates[] = new CallCandidate(
                    file: $this->file,
                    line: $node->getStartLine(),
                    method: $node->name->toString(),
                    receiver: $this->describe($node->var),
                    providerExpr: $provider,
                    modelExpr: $model,
                    unpacked: $unpacked,
                    contextClass: $class === false ? null : $class,
                );
            }

            private function staticCall(StaticCall $node): void
            {
                if (! $node->class instanceof Name || ! $node->name instanceof Identifier) {
                    return;
                }

                $method = strtolower($node->name->toString());

                if (in_array(strtolower($node->class->toString()), FileAnalyzer::nonTextClasses(), true)
                    && ! str_starts_with($method, 'assert') && ! in_array($method, ['fake', 'isfaked', 'fakeembedding'], true)) {
                    $this->nonTextCalls++;
                }
            }

            /**
             * @param  array<array-key, Node\Arg>  $args
             * @return array{0: Node\Expr|null, 1: bool} The argument value, and whether a spread made the position unknown.
             */
            private function argument(array $args, int $position, string $name): array
            {
                $index = 0;

                foreach ($args as $arg) {
                    if ($arg->unpack) {
                        return [null, true];
                    }

                    if ($arg->name !== null) {
                        if ($arg->name->toString() === $name) {
                            return [$arg->value, false];
                        }

                        continue;
                    }

                    if ($index === $position) {
                        return [$arg->value, false];
                    }

                    $index++;
                }

                return [null, false];
            }
        };

        (new NodeTraverser($visitor))->traverse($statements);

        return new FileAnalysis($file, $visitor->candidates, $visitor->names, $visitor->nonTextCalls);
    }

    /**
     * @return array<string, array{provider: int, model: int}>
     *
     * @internal Used by the visitor in {@see self::analyze()}.
     */
    public static function callPositions(): array
    {
        return self::CALL_POSITIONS;
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    public static function nonTextClasses(): array
    {
        return self::NON_TEXT_CLASSES;
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    public static function fluentMethods(): array
    {
        return self::FLUENT_METHODS;
    }
}
