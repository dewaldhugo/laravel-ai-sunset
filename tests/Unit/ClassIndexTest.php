<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Scan\ClassIndex;
use DewaldHugo\Sunset\Scan\FileAnalyzer;
use DewaldHugo\Sunset\Scan\PhpFileParser;

function indexFrom(string $code): ClassIndex
{
    $parser = new PhpFileParser;
    $index = new ClassIndex;

    (new FileAnalyzer)->analyze('code.php', $parser->parse("<?php\nnamespace App;\n".$code), $index);

    return $index;
}

it('knows a class is an agent when it implements the Agent contract', function (): void {
    $index = indexFrom('class A implements \Laravel\Ai\Contracts\Agent {}');

    expect($index->isAgent('App\A'))->toBeTrue();
});

it('knows a class is an agent when it uses the Promptable trait', function (): void {
    $index = indexFrom('class A { use \Laravel\Ai\Promptable; }');

    expect($index->isAgent('App\A'))->toBeTrue();
});

it('follows parents and traits', function (): void {
    $index = indexFrom(<<<'PHP'
    class Base implements \Laravel\Ai\Contracts\Agent {}
    class Middle extends Base {}
    class Leaf extends Middle {}
    trait MakesAgents { use \Laravel\Ai\Promptable; }
    class ViaTrait { use MakesAgents; }
    interface MyAgent extends \Laravel\Ai\Contracts\Agent {}
    class ViaInterface implements MyAgent {}
    PHP);

    expect($index->isAgent('App\Leaf'))->toBeTrue()
        ->and($index->isAgent('App\ViaTrait'))->toBeTrue()
        ->and($index->isAgent('App\ViaInterface'))->toBeTrue();
});

it('does not treat ordinary classes as agents', function (): void {
    $index = indexFrom(<<<'PHP'
    class Plain {}
    class Child extends Plain {}
    class FromVendor extends \Vendor\Package\Something {}
    PHP);

    expect($index->isAgent('App\Plain'))->toBeFalse()
        ->and($index->isAgent('App\Child'))->toBeFalse()
        ->and($index->isAgent('App\FromVendor'))->toBeFalse()
        ->and($index->isAgent('App\NotScanned'))->toBeFalse();
});

it('knows the SDK anonymous agents', function (): void {
    $index = new ClassIndex;

    expect($index->isAgent('Laravel\Ai\AnonymousAgent'))->toBeTrue()
        ->and($index->isSdkAgent('\laravel\ai\structuredanonymousagent'))->toBeTrue()
        ->and($index->isSdkAgent('App\Other'))->toBeFalse();
});

it('ignores letter case in class names', function (): void {
    $index = indexFrom('class Summary implements \Laravel\Ai\Contracts\Agent {}');

    expect($index->isAgent('app\SUMMARY'))->toBeTrue()->and($index->get('\App\summary'))->not->toBeNull();
});

it('survives classes that extend each other in a circle', function (): void {
    $index = indexFrom(<<<'PHP'
    class A extends B {}
    class B extends A {}
    PHP);

    expect($index->isAgent('App\A'))->toBeFalse()
        ->and($index->findMethod('App\A', 'model'))->toBeNull()
        ->and($index->findConstant('App\A', 'X'))->toBeNull();
});

it('finds methods on the class, then its traits, then its parent', function (): void {
    $index = indexFrom(<<<'PHP'
    class Base { public function model() { return 'base'; } public function only() { return 1; } }
    trait Tr { public function model() { return 'trait'; } public function traitOnly() { return 2; } }
    class Child extends Base { use Tr; public function own() { return 3; } }
    class Own extends Base { use Tr; public function model() { return 'own'; } }
    PHP);

    expect($index->findMethod('App\Child', 'model')[0]->fqcn)->toBe('App\Tr')
        ->and($index->findMethod('App\Own', 'model')[0]->fqcn)->toBe('App\Own')
        ->and($index->findMethod('App\Child', 'only')[0]->fqcn)->toBe('App\Base')
        ->and($index->findMethod('App\Child', 'TRAITONLY')[0]->fqcn)->toBe('App\Tr')
        ->and($index->findMethod('App\Child', 'missing'))->toBeNull();
});

it('lists only concrete agents', function (): void {
    $index = indexFrom(<<<'PHP'
    abstract class Base implements \Laravel\Ai\Contracts\Agent {}
    class Concrete extends Base {}
    trait Tr { use \Laravel\Ai\Promptable; }
    interface I extends \Laravel\Ai\Contracts\Agent {}
    enum E: string implements I { case A = 'a'; }
    class NotAnAgent {}
    PHP);

    $names = array_map(fn ($class): string => $class->fqcn, $index->concreteAgents());

    expect($names)->toBe(['App\Concrete']);
});

it('keeps only a class own attributes', function (): void {
    $index = indexFrom(<<<'PHP'
    #[\Laravel\Ai\Attributes\Model('x')]
    class Base implements \Laravel\Ai\Contracts\Agent {}
    class Child extends Base {}
    PHP);

    expect($index->get('App\Base')->attributes)->toHaveCount(1)
        ->and($index->get('App\Child')->attributes)->toBe([]);
});
