<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Scan\ClassIndex;
use DewaldHugo\Sunset\Scan\Evaluation;
use DewaldHugo\Sunset\Scan\FileAnalyzer;
use DewaldHugo\Sunset\Scan\PhpFileParser;
use DewaldHugo\Sunset\Scan\ValueEvaluator;
use Illuminate\Config\Repository;
use Laravel\Ai\Enums\Lab;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;

/**
 * Evaluate the expression in `return <expression>;` after reading some classes into an index.
 */
function evaluateExpression(string $expression, string $classes = '', ?string $self = null): Evaluation
{
    $parser = new PhpFileParser;
    $index = new ClassIndex;

    if ($classes !== '') {
        (new FileAnalyzer)->analyze('classes.php', $parser->parse("<?php\nnamespace App;\n{$classes}"), $index);
    }

    $statements = $parser->parse("<?php\nnamespace App;\nuse Laravel\\Ai\\Enums\\Lab;\nreturn {$expression};");
    $return = (new NodeFinder)->findFirstInstanceOf($statements, Return_::class);

    $config = new Repository(['x' => ['y' => 'from-config', 'lab' => Lab::Gemini, 'obj' => new stdClass]]);

    return (new ValueEvaluator($index, $config))->evaluate($return->expr, $self);
}

it('reads fixed values', function (string $expression, mixed $expected): void {
    $evaluation = evaluateExpression($expression);

    expect($evaluation->isReadable())->toBeTrue()->and($evaluation->value)->toBe($expected);
})->with([
    'string' => ["'gpt-4o'", 'gpt-4o'],
    'integer' => ['7', 7],
    'float' => ['1.5', 1.5],
    'null' => ['null', null],
    'true' => ['true', true],
    'list' => ["['openai', 'anthropic']", ['openai', 'anthropic']],
    'map' => ["['openai' => 'gpt-4o']", ['openai' => 'gpt-4o']],
    'joined strings' => ["'gpt-'.'4o'", 'gpt-4o'],
    'joined string and number' => ["'gpt-' . 4", 'gpt-4'],
    'Lab case' => ['Lab::Anthropic', 'anthropic'],
    'Lab case by full name' => ['\Laravel\Ai\Enums\Lab::OpenAI', 'openai'],
    'Lab case value' => ['Lab::Groq->value', 'groq'],
    'class name' => ['Foo::class', 'App\Foo'],
    'config with value' => ["config('x.y')", 'from-config'],
    'config with default' => ["config('x.missing', 'fallback')", 'fallback'],
    'config holding a Lab case' => ["config('x.lab')", 'gemini'],
    'env with default' => ["env('SUNSET_TEST_UNSET_VARIABLE', 'default-model')", 'default-model'],
]);

it('refuses what it cannot read', function (string $expression, string $reasonContains): void {
    $evaluation = evaluateExpression($expression);

    expect($evaluation->isReadable())->toBeFalse()->and($evaluation->reason)->toContain($reasonContains);
})->with([
    'variable' => ['$model', 'a variable ($model)'],
    'method call' => ['$this->model()', 'a method call'],
    'static call' => ['Foo::bar()', 'a method call'],
    'property' => ['$this->model', 'property'],
    'function' => ['strtoupper($x)', 'a call to strtoupper()'],
    'ternary' => ["\$a ? 'x' : 'y'", 'not a fixed value'],
    'unknown constant' => ['SOME_CONSTANT', 'a constant'],
    'config with a variable key' => ['config($key)', 'not a fixed string'],
    'config with a variable default' => ["config('x.y', \$d)", 'default that is not a fixed value'],
    'config holding an object' => ["config('x.obj')", 'not a plain value'],
    'joined with a variable' => ["'gpt-'.\$v", 'a part that is not a fixed value'],
    'array with a variable' => ["['a', \$b]", 'a variable'],
    'array with a spread' => ['[...$a]', 'spread'],
    'array with a computed key' => ["[\$k => 'a']", 'key that is not a fixed value'],
    'Lab case that does not exist' => ['Lab::Nonsense', 'does not exist'],
    'constant on a variable class' => ['$class::NAME', 'dynamic class'],
    'constant that was not scanned' => ['Missing::NAME', 'not found in the scanned files'],
    'spread call' => ["config(...['x'])", 'not a plain lookup'],
]);

it('reads class constants, including inherited ones and self/static/parent', function (): void {
    $classes = <<<'PHP'
    class Base { const FAMILY = 'claude-'; const MODEL = self::FAMILY.'base'; }
    class Child extends Base { const MODEL = parent::FAMILY.'child'; }
    interface HasName { const NAME = 'from-interface'; }
    class Impl implements HasName {}
    PHP;

    expect(evaluateExpression('Child::MODEL', $classes)->value)->toBe('claude-child')
        ->and(evaluateExpression('Base::MODEL', $classes)->value)->toBe('claude-base')
        ->and(evaluateExpression('Child::FAMILY', $classes)->value)->toBe('claude-')
        ->and(evaluateExpression('Impl::NAME', $classes)->value)->toBe('from-interface')
        ->and(evaluateExpression('self::MODEL', $classes, 'App\Child')->value)->toBe('claude-child')
        ->and(evaluateExpression('static::MODEL', $classes, 'App\Child')->value)->toBe('claude-child')
        ->and(evaluateExpression('parent::MODEL', $classes, 'App\Child')->value)->toBe('claude-base');
});

it('reads the value of a backed enum case from the scanned files', function (): void {
    $classes = <<<'PHP'
    enum Tier: string { case Fast = 'gpt-4o-mini'; case Slow = 'gpt-4o'.'-slow'; }
    enum Plain { case One; }
    PHP;

    expect(evaluateExpression('Tier::Fast->value', $classes)->value)->toBe('gpt-4o-mini')
        ->and(evaluateExpression('Tier::Slow->value', $classes)->value)->toBe('gpt-4o-slow')
        ->and(evaluateExpression('Plain::One->value', $classes)->reason)->toContain('has no values')
        ->and(evaluateExpression('Tier::Missing->value', $classes)->reason)->toContain('not found');
});

it('gives up cleanly on constants that point at each other', function (): void {
    $classes = 'class Loop { const A = self::B; const B = self::A; }';

    $evaluation = evaluateExpression('Loop::A', $classes);

    expect($evaluation->isReadable())->toBeFalse()->and($evaluation->reason)->toContain('refers to itself');
});

it('gives up cleanly on a constant that refers to itself', function (): void {
    $evaluation = evaluateExpression('Loop::A', 'class Loop { const A = self::A; }');

    expect($evaluation->isReadable())->toBeFalse();
});

it('tags the line of the expression', function (): void {
    expect(evaluateExpression("'gpt-4o'")->line)->toBe(4);
});
