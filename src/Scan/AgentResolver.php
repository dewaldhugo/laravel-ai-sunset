<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use PhpParser\Node;
use PhpParser\Node\Attribute;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;

/**
 * Works out which providers and models an agent uses, the way the SDK does.
 *
 * This copies the order of `Laravel\Ai\Promptable::getProvidersAndModels()`:
 *
 * 1. The provider is the call argument, else the `provider()` method, else the
 *    `#[Provider]` attribute, else `config('ai.default')`.
 * 2. If the provider is a list or map, the model is ignored, except for map
 *    values (`['openai' => 'gpt-4o']`). Each entry is one failover target.
 * 3. Otherwise the model is the call argument, else the `model()` method, else
 *    the `#[Model]` attribute.
 * 4. With no model, the provider's smartest, cheapest or default model is used,
 *    chosen by `#[UseSmartestModel]` or `#[UseCheapestModel]`.
 *
 * Attributes are read from the agent's own class only. PHP does not inherit them,
 * and neither does the SDK. Methods are inherited.
 */
final class AgentResolver
{
    private const PROVIDER_ATTRIBUTE = 'Laravel\Ai\Attributes\Provider';

    private const MODEL_ATTRIBUTE = 'Laravel\Ai\Attributes\Model';

    private const CHEAPEST_ATTRIBUTE = 'Laravel\Ai\Attributes\UseCheapestModel';

    private const SMARTEST_ATTRIBUTE = 'Laravel\Ai\Attributes\UseSmartestModel';

    public function __construct(
        private readonly ClassIndex $index,
        private readonly ValueEvaluator $evaluator,
        private readonly ProviderDefaults $defaults,
    ) {}

    /**
     * @param  ClassInfo|null  $agent  The agent class, or null for an anonymous agent that declares nothing.
     * @param  Evaluation|null  $providerArg  A provider passed to the call, if any.
     * @param  Evaluation|null  $modelArg  A model passed to the call, if any.
     * @param  int  $fallbackLine  The line to report when the choice is made implicitly.
     * @return list<Pick>
     */
    public function resolve(?ClassInfo $agent, ?Evaluation $providerArg, ?Evaluation $modelArg, int $fallbackLine): array
    {
        [$provider, $providerSource] = $this->provider($agent, $providerArg, $fallbackLine);

        if (! $provider->isReadable()) {
            return [new Pick(null, null, 'provider: '.$provider->reason, $providerSource, $provider->line, $provider->file)];
        }

        if (is_array($provider->value)) {
            return $this->failoverPicks($agent, $provider, $providerSource);
        }

        if (! is_string($provider->value) || $provider->value === '') {
            return [new Pick(null, null, 'provider: the value is not a provider name', $providerSource, $provider->line, $provider->file)];
        }

        return [$this->singlePick($agent, $provider->value, $modelArg, $fallbackLine)];
    }

    /**
     * @return array{0: Evaluation, 1: 'method'|'attribute'|'argument'|'default'}
     */
    private function provider(?ClassInfo $agent, ?Evaluation $argument, int $fallbackLine): array
    {
        if ($argument !== null && ! ($argument->isReadable() && $argument->value === null)) {
            return [$argument, 'argument'];
        }

        if ($agent !== null) {
            $fromMethod = $this->methodReturn($agent, 'provider');

            if ($fromMethod !== null) {
                return [$fromMethod, 'method'];
            }

            $fromAttribute = $this->attributeValue($agent, self::PROVIDER_ATTRIBUTE);

            if ($fromAttribute !== null) {
                return [$fromAttribute, 'attribute'];
            }
        }

        $default = $this->defaults->defaultProvider();

        return [
            $default === null
                ? Evaluation::unreadable('"ai.default" is not set to a provider name', $fallbackLine)
                : Evaluation::value($default, $fallbackLine),
            'default',
        ];
    }

    /**
     * @param  'method'|'attribute'|'argument'|'default'  $source
     * @return list<Pick>
     */
    private function failoverPicks(?ClassInfo $agent, Evaluation $provider, string $source): array
    {
        $picks = [];

        foreach ((array) $provider->value as $key => $value) {
            if (is_int($key)) {
                $name = is_string($value) ? $value : null;

                if ($name === null || $name === '') {
                    $picks[] = new Pick(null, null, 'provider: a list entry is not a provider name', $source, $provider->line, $provider->file);

                    continue;
                }

                $picks[] = $this->tierPick($agent, $name, $provider->line, $provider->file, 'in the failover list');

                continue;
            }

            if (is_string($value) && $value !== '') {
                $picks[] = new Pick($key, $value, null, $source, $provider->line, $provider->file, 'in the failover list');
            } elseif ($value === null) {
                $picks[] = $this->tierPick($agent, $key, $provider->line, $provider->file, 'in the failover list');
            } else {
                $picks[] = new Pick($key, null, 'model: a failover entry is not a model name', $source, $provider->line, $provider->file);
            }
        }

        return $picks === [] ? [new Pick(null, null, 'provider: the failover list is empty', $source, $provider->line, $provider->file)] : $picks;
    }

    private function singlePick(?ClassInfo $agent, string $provider, ?Evaluation $argument, int $fallbackLine): Pick
    {
        $model = null;
        $source = 'default';

        if ($argument !== null && ! ($argument->isReadable() && $argument->value === null)) {
            [$model, $source] = [$argument, 'argument'];
        } elseif ($agent !== null) {
            $fromMethod = $this->methodReturn($agent, 'model');
            $fromAttribute = $fromMethod === null ? $this->attributeValue($agent, self::MODEL_ATTRIBUTE) : null;

            if ($fromMethod !== null) {
                [$model, $source] = [$fromMethod, 'method'];
            } elseif ($fromAttribute !== null) {
                [$model, $source] = [$fromAttribute, 'attribute'];
            }
        }

        if ($model !== null && ! $model->isReadable()) {
            return new Pick($provider, null, 'model: '.$model->reason, $source, $model->line, $model->file);
        }

        if ($model !== null && $model->value !== null) {
            return is_string($model->value) && $model->value !== ''
                ? new Pick($provider, $model->value, null, $source, $model->line, $model->file)
                : new Pick($provider, null, 'model: the value is not a model name', $source, $model->line, $model->file);
        }

        return $this->tierPick($agent, $provider, $agent->line ?? $fallbackLine, $agent?->file, null);
    }

    /**
     * The model a provider uses when no model is chosen. `#[UseSmartestModel]` and
     * `#[UseCheapestModel]` pick the tier.
     */
    private function tierPick(?ClassInfo $agent, string $provider, int $line, ?string $file, ?string $where): Pick
    {
        $tier = match (true) {
            $agent !== null && $this->findAttribute($agent, self::SMARTEST_ATTRIBUTE) !== null => 'smartest',
            $agent !== null && $this->findAttribute($agent, self::CHEAPEST_ATTRIBUTE) !== null => 'cheapest',
            default => 'default',
        };

        $label = $tier === 'default' ? 'default model' : "{$tier} model";
        $note = trim("{$label} of provider {$provider} ".($where ?? ''));
        $model = $this->defaults->modelFor($provider, $tier);

        if ($model === null) {
            return new Pick($provider, null, "the {$label} of provider \"{$provider}\" could not be read from the SDK", 'default', $line, $file, $note);
        }

        return new Pick($provider, $model, null, 'default', $line, $file, $note);
    }

    /**
     * What the agent's `$method()` returns, or null if the agent has no such method.
     */
    private function methodReturn(ClassInfo $agent, string $method): ?Evaluation
    {
        $found = $this->index->findMethod($agent->fqcn, $method);

        if ($found === null) {
            return null;
        }

        [$owner, $node] = $found;

        if ($node->stmts === null) {
            return Evaluation::unreadable("{$method}() is abstract", $node->getStartLine())->inFile($owner->file);
        }

        $returns = $this->returnsOf($node);

        if ($returns === []) {
            return Evaluation::value(null, $node->getStartLine())->inFile($owner->file);
        }

        if (count($returns) > 1 || ! in_array($returns[0], $node->stmts, true)) {
            return Evaluation::unreadable("{$method}() has more than one way to return", $node->getStartLine())->inFile($owner->file);
        }

        if ($returns[0]->expr === null) {
            return Evaluation::value(null, $returns[0]->getStartLine())->inFile($owner->file);
        }

        return $this->evaluator->evaluate($returns[0]->expr, $owner->fqcn, $agent->fqcn)->inFile($owner->file);
    }

    /**
     * @return list<Return_>
     */
    private function returnsOf(ClassMethod $method): array
    {
        $visitor = new class extends NodeVisitorAbstract
        {
            /** @var list<Return_> */
            public array $returns = [];

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof FunctionLike) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                if ($node instanceof Return_) {
                    $this->returns[] = $node;
                }

                return null;
            }
        };

        (new NodeTraverser($visitor))->traverse($method->stmts ?? []);

        return $visitor->returns;
    }

    /**
     * The value of the first argument of one of the class's own attributes, or null if it has none.
     */
    private function attributeValue(ClassInfo $agent, string $attribute): ?Evaluation
    {
        $node = $this->findAttribute($agent, $attribute);

        if ($node === null) {
            return null;
        }

        $arg = $node->args[0] ?? null;

        if ($arg === null) {
            return Evaluation::unreadable('the attribute has no value', $node->getStartLine())->inFile($agent->file);
        }

        return $this->evaluator->evaluate($arg->value, $agent->fqcn, $agent->fqcn)->inFile($agent->file);
    }

    private function findAttribute(ClassInfo $agent, string $attribute): ?Attribute
    {
        foreach ($agent->attributes as $node) {
            if (strcasecmp($node->name->toString(), $attribute) === 0) {
                return $node;
            }
        }

        return null;
    }
}
