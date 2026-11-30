<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use BackedEnum;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Env;
use Laravel\Ai\Enums\Lab;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;

/**
 * Reads a value from PHP source code without running the code.
 *
 * It understands fixed values only: strings, numbers, null, arrays of those,
 * `Lab::Case` enum cases, class constants, `Enum::Case->value`, joined strings,
 * and calls to `config('literal.key', default)` and `env('LITERAL', default)`.
 * The last two are read from the running app, which is a plain lookup. Anything
 * else (variables, method calls, expressions) is reported as unreadable.
 */
final class ValueEvaluator
{
    /** How many values may be read inside one another before the evaluator gives up. */
    private const MAX_DEPTH = 40;

    private int $depth = 0;

    public function __construct(private readonly ClassIndex $index, private readonly Config $config) {}

    /**
     * @param  string|null  $self  The class that `self::` points to in this code.
     * @param  string|null  $static  The class that `static::` points to. It defaults to `$self`.
     */
    public function evaluate(Expr $expr, ?string $self = null, ?string $static = null): Evaluation
    {
        $line = $expr->getStartLine();

        // Constants can point at each other in a circle. Give up before the stack runs out.
        if ($this->depth >= self::MAX_DEPTH) {
            return Evaluation::unreadable('a value that refers to itself or is nested too deeply', $line);
        }

        $this->depth++;

        try {
            return $this->read($expr, $self, $static, $line);
        } finally {
            $this->depth--;
        }
    }

    private function read(Expr $expr, ?string $self, ?string $static, int $line): Evaluation
    {
        return match (true) {
            $expr instanceof String_ => Evaluation::value($expr->value, $line),
            $expr instanceof Int_, $expr instanceof Float_ => Evaluation::value($expr->value, $line),
            $expr instanceof ConstFetch => $this->constant($expr, $line),
            $expr instanceof Array_ => $this->array($expr, $self, $static),
            $expr instanceof ClassConstFetch => $this->classConstant($expr, $self, $static),
            $expr instanceof PropertyFetch => $this->enumValue($expr, $self, $static),
            $expr instanceof FuncCall => $this->helperCall($expr, $self, $static),
            $expr instanceof Concat => $this->concat($expr, $self, $static),
            $expr instanceof Variable => Evaluation::unreadable('a variable'.(is_string($expr->name) ? " (\${$expr->name})" : ''), $line),
            $expr instanceof MethodCall, $expr instanceof NullsafeMethodCall, $expr instanceof StaticCall => Evaluation::unreadable('a method call', $line),
            default => Evaluation::unreadable('an expression that is not a fixed value', $line),
        };
    }

    private function constant(ConstFetch $expr, int $line): Evaluation
    {
        return match (strtolower($expr->name->toString())) {
            'null' => Evaluation::value(null, $line),
            'true' => Evaluation::value(true, $line),
            'false' => Evaluation::value(false, $line),
            default => Evaluation::unreadable('a constant', $line),
        };
    }

    private function array(Array_ $expr, ?string $self, ?string $static): Evaluation
    {
        $line = $expr->getStartLine();
        $result = [];

        foreach ($expr->items as $item) {
            if ($item->unpack) {
                return Evaluation::unreadable('an array that is spread from another value', $line);
            }

            $value = $this->evaluate($item->value, $self, $static);

            if (! $value->isReadable()) {
                return Evaluation::unreadable($value->reason ?? 'an unreadable array item', $line);
            }

            if ($item->key === null) {
                $result[] = $value->value;

                continue;
            }

            $key = $this->evaluate($item->key, $self, $static);

            if (! $key->isReadable() || (! is_string($key->value) && ! is_int($key->value))) {
                return Evaluation::unreadable('an array with a key that is not a fixed value', $line);
            }

            $result[$key->value] = $value->value;
        }

        return Evaluation::value($result, $line);
    }

    private function classConstant(ClassConstFetch $expr, ?string $self, ?string $static): Evaluation
    {
        $line = $expr->getStartLine();

        if (! $expr->class instanceof Name || ! $expr->name instanceof Identifier) {
            return Evaluation::unreadable('a constant on a dynamic class', $line);
        }

        $constant = $expr->name->toString();
        $class = $this->className($expr->class, $self, $static);

        if ($class === null) {
            return Evaluation::unreadable('a class constant that could not be resolved', $line);
        }

        if (strtolower($constant) === 'class') {
            return Evaluation::value($class, $line);
        }

        if (strcasecmp($class, Lab::class) === 0) {
            return $this->labCase($constant, $line);
        }

        $found = $this->index->findConstant($class, $constant);

        if ($found !== null) {
            return $this->evaluate($found[1], $found[0]->fqcn, $class);
        }

        return Evaluation::unreadable("the constant {$class}::{$constant}, which was not found in the scanned files", $line);
    }

    private function enumValue(PropertyFetch $expr, ?string $self, ?string $static): Evaluation
    {
        $line = $expr->getStartLine();

        if (! $expr->var instanceof ClassConstFetch || ! $expr->name instanceof Identifier || $expr->name->toString() !== 'value') {
            return Evaluation::unreadable('a property of an object', $line);
        }

        $case = $expr->var;

        if (! $case->class instanceof Name || ! $case->name instanceof Identifier) {
            return Evaluation::unreadable('an enum case on a dynamic class', $line);
        }

        $class = $this->className($case->class, $self, $static);

        if ($class === null) {
            return Evaluation::unreadable('an enum that could not be resolved', $line);
        }

        if (strcasecmp($class, Lab::class) === 0) {
            return $this->labCase($case->name->toString(), $line);
        }

        $info = $this->index->get($class);
        $name = $case->name->toString();

        if ($info === null || $info->kind !== 'enum' || ! array_key_exists($name, $info->cases)) {
            return Evaluation::unreadable("the enum case {$class}::{$name}, which was not found in the scanned files", $line);
        }

        $value = $info->cases[$name];

        return $value === null
            ? Evaluation::unreadable("the enum {$class}, which has no values", $line)
            : $this->evaluate($value, $info->fqcn, $info->fqcn);
    }

    private function labCase(string $case, int $line): Evaluation
    {
        $constant = Lab::class.'::'.$case;

        if (! defined($constant)) {
            return Evaluation::unreadable("the case Lab::{$case}, which does not exist", $line);
        }

        $value = constant($constant);

        return $value instanceof Lab ? Evaluation::value($value->value, $line) : Evaluation::unreadable('a Lab constant that is not a case', $line);
    }

    private function helperCall(FuncCall $expr, ?string $self, ?string $static): Evaluation
    {
        $line = $expr->getStartLine();

        if (! $expr->name instanceof Name || $expr->isFirstClassCallable()) {
            return Evaluation::unreadable('a function call', $line);
        }

        $function = strtolower($expr->name->getLast());

        if (! in_array($function, ['config', 'env'], true) || count($expr->name->getParts()) > 1) {
            return Evaluation::unreadable("a call to {$function}()", $line);
        }

        $args = $expr->getArgs();

        if (! isset($args[0]) || $this->hasNamedOrSpread($args)) {
            return Evaluation::unreadable("a call to {$function}() that is not a plain lookup", $line);
        }

        $key = $this->evaluate($args[0]->value, $self, $static);

        if (! $key->isReadable() || ! is_string($key->value)) {
            return Evaluation::unreadable("a call to {$function}() with a key that is not a fixed string", $line);
        }

        $default = null;

        if (isset($args[1])) {
            $evaluated = $this->evaluate($args[1]->value, $self, $static);

            if (! $evaluated->isReadable()) {
                return Evaluation::unreadable("a call to {$function}() with a default that is not a fixed value", $line);
            }

            $default = $evaluated->value;
        }

        $value = $function === 'config' ? $this->config->get($key->value, $default) : Env::get($key->value, $default);

        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if ($value !== null && ! is_scalar($value) && ! is_array($value)) {
            return Evaluation::unreadable("{$function}('{$key->value}'), which is not a plain value", $line);
        }

        return Evaluation::value($value, $line);
    }

    private function concat(Concat $expr, ?string $self, ?string $static): Evaluation
    {
        $left = $this->evaluate($expr->left, $self, $static);
        $right = $this->evaluate($expr->right, $self, $static);

        if (! $left->isReadable() || ! $right->isReadable() || ! is_scalar($left->value) || ! is_scalar($right->value)) {
            return Evaluation::unreadable('a joined string with a part that is not a fixed value', $expr->getStartLine());
        }

        return Evaluation::value($left->value.$right->value, $expr->getStartLine());
    }

    /**
     * @param  array<array-key, Arg>  $args
     */
    private function hasNamedOrSpread(array $args): bool
    {
        foreach ($args as $arg) {
            if ($arg->name !== null || $arg->unpack) {
                return true;
            }
        }

        return false;
    }

    private function className(Name $name, ?string $self, ?string $static): ?string
    {
        return match (strtolower($name->toString())) {
            'self' => $self,
            'static' => $static ?? $self,
            'parent' => $self === null ? null : $this->index->get($self)?->parent,
            default => $name->toString(),
        };
    }
}
