<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * A lookup of every class found in the scanned files.
 *
 * It answers "is this class a laravel/ai agent?" and finds methods and constants
 * the way PHP would: the class itself, then its traits, then its parent.
 */
final class ClassIndex
{
    /** The interface every agent implements. */
    public const AGENT_INTERFACE = 'Laravel\Ai\Contracts\Agent';

    /** The trait that gives a class its prompt methods. */
    public const PROMPTABLE = 'Laravel\Ai\Promptable';

    /**
     * SDK classes that are agents without a user-written subclass.
     *
     * @var list<string>
     */
    public const SDK_AGENTS = ['Laravel\Ai\AnonymousAgent', 'Laravel\Ai\StructuredAnonymousAgent'];

    /** @var array<string, ClassInfo> */
    private array $classes = [];

    /** @var array<string, bool> */
    private array $agentCache = [];

    /**
     * Add a class to the index.
     */
    public function add(ClassInfo $class): void
    {
        $this->classes[strtolower($class->fqcn)] = $class;
        $this->agentCache = [];
    }

    /**
     * Find a class read from the scanned files. Names are not case sensitive.
     */
    public function get(string $fqcn): ?ClassInfo
    {
        return $this->classes[strtolower(ltrim($fqcn, '\\'))] ?? null;
    }

    /**
     * Every class that is a real, instantiable laravel/ai agent.
     *
     * @return list<ClassInfo>
     */
    public function concreteAgents(): array
    {
        $agents = [];

        foreach ($this->classes as $class) {
            if ($class->kind === 'class' && ! $class->abstract && $this->isAgent($class->fqcn)) {
                $agents[] = $class;
            }
        }

        return $agents;
    }

    /**
     * Whether the class is a laravel/ai agent: it implements the Agent contract,
     * uses the Promptable trait, or extends a class that does.
     */
    public function isAgent(string $fqcn): bool
    {
        return $this->checkAgent(strtolower(ltrim($fqcn, '\\')), []);
    }

    /**
     * Whether a name belongs to the SDK, for example `Laravel\Ai\AnonymousAgent`.
     */
    public function isSdkAgent(string $fqcn): bool
    {
        $fqcn = strtolower(ltrim($fqcn, '\\'));

        foreach (self::SDK_AGENTS as $known) {
            if (strtolower($known) === $fqcn) {
                return true;
            }
        }

        return false;
    }

    /**
     * Find a method on a class, its traits, or its parents.
     *
     * @return array{0: ClassInfo, 1: ClassMethod}|null The class that declares it, and the method.
     */
    public function findMethod(string $fqcn, string $name): ?array
    {
        return $this->searchMethod(strtolower(ltrim($fqcn, '\\')), strtolower($name), []);
    }

    /**
     * Find a constant expression on a class, its traits, its interfaces, or its parents.
     *
     * @return array{0: ClassInfo, 1: Expr}|null
     */
    public function findConstant(string $fqcn, string $name): ?array
    {
        return $this->searchConstant(strtolower(ltrim($fqcn, '\\')), $name, []);
    }

    /**
     * @param  list<string>  $seen
     */
    private function checkAgent(string $key, array $seen): bool
    {
        if (isset($this->agentCache[$key])) {
            return $this->agentCache[$key];
        }

        if ($this->isSdkAgent($key)) {
            return $this->agentCache[$key] = true;
        }

        $class = $this->classes[$key] ?? null;

        if ($class === null || in_array($key, $seen, true)) {
            return false;
        }

        $seen[] = $key;

        $agentInterface = strtolower(self::AGENT_INTERFACE);

        foreach ($class->interfaces as $interface) {
            if (strtolower($interface) === $agentInterface || $this->checkAgent(strtolower($interface), $seen)) {
                return $this->agentCache[$key] = true;
            }
        }

        foreach ($class->traits as $trait) {
            if (strtolower($trait) === strtolower(self::PROMPTABLE) || $this->checkAgent(strtolower($trait), $seen)) {
                return $this->agentCache[$key] = true;
            }
        }

        if ($class->parent !== null && $this->checkAgent(strtolower($class->parent), $seen)) {
            return $this->agentCache[$key] = true;
        }

        return $this->agentCache[$key] = false;
    }

    /**
     * @param  list<string>  $seen
     * @return array{0: ClassInfo, 1: ClassMethod}|null
     */
    private function searchMethod(string $key, string $method, array $seen): ?array
    {
        $class = $this->classes[$key] ?? null;

        if ($class === null || in_array($key, $seen, true)) {
            return null;
        }

        $seen[] = $key;

        if (isset($class->methods[$method])) {
            return [$class, $class->methods[$method]];
        }

        foreach ($class->traits as $trait) {
            $found = $this->searchMethod(strtolower($trait), $method, $seen);

            if ($found !== null) {
                return $found;
            }
        }

        return $class->parent === null ? null : $this->searchMethod(strtolower($class->parent), $method, $seen);
    }

    /**
     * @param  list<string>  $seen
     * @return array{0: ClassInfo, 1: Expr}|null
     */
    private function searchConstant(string $key, string $constant, array $seen): ?array
    {
        $class = $this->classes[$key] ?? null;

        if ($class === null || in_array($key, $seen, true)) {
            return null;
        }

        $seen[] = $key;

        if (isset($class->constants[$constant])) {
            return [$class, $class->constants[$constant]];
        }

        foreach ([...$class->traits, ...$class->interfaces] as $other) {
            $found = $this->searchConstant(strtolower($other), $constant, $seen);

            if ($found !== null) {
                return $found;
            }
        }

        return $class->parent === null ? null : $this->searchConstant(strtolower($class->parent), $constant, $seen);
    }
}
