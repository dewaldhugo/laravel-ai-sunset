<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Enums\RetirementStatus;
use DewaldHugo\Sunset\Scan\Finding;
use DewaldHugo\Sunset\Scan\ProjectScanner;
use DewaldHugo\Sunset\Scan\ProviderDefaults;
use DewaldHugo\Sunset\Scan\ScanOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

it('reads the models named in config/ai.php, with line numbers', function (): void {
    $report = $this->scanFixture();

    $finding = $this->oneFinding($report, ['kind' => 'config-model', 'provider' => 'anthropic', 'model' => 'claude-3-5-haiku-20241022']);

    expect($finding->reference->file)->toBe('config/ai.php')
        ->and($finding->reference->line)->toBe($this->lineOf('scan-app/config/ai.php', "'default' => 'claude-3-5-haiku-20241022'"))
        ->and($finding->status)->toBe(RetirementStatus::Retiring)
        ->and($finding->daysRemaining)->toBe(12);
});

it('resolves env() defaults in config/ai.php', function (): void {
    $report = $this->scanFixture();

    $finding = $this->oneFinding($report, ['kind' => 'config-model', 'provider' => 'openai', 'model' => 'gpt-4o']);

    expect($finding->reference->line)->toBe($this->lineOf('scan-app/config/ai.php', "'smartest' => env("));
});

it('does not add a default-provider row when the default model is already listed', function (): void {
    $report = $this->scanFixture();

    expect($this->findings($report, ['kind' => 'config-default']))->toBe([]);
});

it('adds a default-provider row when the default provider has no explicit model', function (): void {
    $this->prepareFixtureApp();
    config()->set('ai.default', 'gemini');

    $report = app(ProjectScanner::class)->scan(new ScanOptions(
        $this->fixtureApp(), $this->fixtureApp().'/config/ai.php', ['routes'], [], 30, Carbon::now(),
    ));

    $row = $this->oneFinding($report, ['kind' => 'config-default']);

    expect($row->reference->provider)->toBe('gemini')
        ->and($row->reference->model)->toBe(app(ProviderDefaults::class)->modelFor('gemini', 'default'))
        ->and($row->reference->line)->toBe($this->lineOf('scan-app/config/ai.php', "'default' => env("));
});

it('reads a model from an attribute', function (): void {
    $finding = $this->oneFinding($this->scanFixture(), ['agent' => 'AttributeAgent']);

    expect($finding->reference->kind->value)->toBe('agent-attribute')
        ->and($finding->reference->provider)->toBe('anthropic')
        ->and($finding->reference->model)->toBe('claude-3-5-haiku-20241022')
        ->and($finding->reference->line)->toBe($this->lineOf('scan-app/app/Ai/Agents/AttributeAgent.php', '#[Model('))
        ->and($finding->reference->confidence)->toBe('certain');
});

it('reads a model from provider() and model() methods, including a Lab enum case', function (): void {
    $finding = $this->oneFinding($this->scanFixture(), ['kind' => 'agent-method', 'file' => 'app/Ai/Agents/MethodAgent.php']);

    expect($finding->reference->kind->value)->toBe('agent-method')
        ->and($finding->reference->provider)->toBe('openai')
        ->and($finding->reference->model)->toBe('gpt-4o')
        ->and($finding->reference->line)->toBe($this->lineOf('scan-app/app/Ai/Agents/MethodAgent.php', "return 'gpt-4o'"))
        ->and($finding->status)->toBe(RetirementStatus::Ok)
        ->and($finding->daysRemaining)->toBe(47);
});

it('resolves #[UseCheapestModel] through the SDK and config', function (): void {
    $finding = $this->oneFinding($this->scanFixture(), ['agent' => 'CheapestAgent']);

    expect($finding->reference->kind->value)->toBe('agent-default')
        ->and($finding->reference->provider)->toBe('anthropic')
        ->and($finding->reference->model)->toBe('claude-3-haiku-20240307')
        ->and($finding->reference->note)->toContain('cheapest model of provider anthropic')
        ->and($finding->status)->toBe(RetirementStatus::Retired)
        ->and($finding->daysRemaining)->toBe(-27);
});

it('resolves #[UseSmartestModel] for an explicit provider', function (): void {
    $finding = $this->oneFinding($this->scanFixture(), ['agent' => 'SmartestAgent']);

    expect($finding->reference->provider)->toBe('openai')->and($finding->reference->model)->toBe('gpt-4o');
});

it('uses the default model of the default provider when an agent declares nothing', function (): void {
    $finding = $this->oneFinding($this->scanFixture(), ['agent' => 'PlainAgent']);

    expect($finding->reference->kind->value)->toBe('agent-default')
        ->and($finding->reference->provider)->toBe('anthropic')
        ->and($finding->reference->model)->toBe('claude-3-5-haiku-20241022')
        ->and($finding->reference->line)->toBe($this->lineOf('scan-app/app/Ai/Agents/PlainAgent.php', 'class PlainAgent'));
});

it('follows the default provider when ai.default changes', function (): void {
    $this->prepareFixtureApp();
    config()->set('ai.default', 'openai');

    $report = app(ProjectScanner::class)->scan(new ScanOptions(
        $this->fixtureApp(), $this->fixtureApp().'/config/ai.php', ['app'], ['vendor'], 30, Carbon::now(),
    ));

    $finding = $this->oneFinding($report, ['agent' => 'PlainAgent']);

    expect($finding->reference->provider)->toBe('openai')->and($finding->reference->model)->toBe('gpt-4o-mini');
});

it('reports one finding for each provider in a failover list and ignores the model', function (): void {
    $report = $this->scanFixture();
    $findings = $this->findings($report, ['agent' => 'FailoverListAgent']);

    $pairs = array_map(fn (Finding $f): string => $f->reference->provider.':'.$f->reference->model, $findings);
    sort($pairs);

    expect($pairs)->toBe(['anthropic:claude-3-5-haiku-20241022', 'openai:gpt-4o-mini'])
        ->and($this->findings($report, ['model' => 'gpt-5-ignored']))->toBe([]);
});

it('reads provider and model pairs from a failover map', function (): void {
    $findings = $this->findings($this->scanFixture(), ['agent' => 'FailoverMapAgent']);

    $pairs = array_map(fn (Finding $f): string => $f->reference->provider.':'.$f->reference->model, $findings);
    sort($pairs);

    expect($pairs)->toBe(['anthropic:claude-3-5-haiku-20241022', 'openai:gpt-4o']);
});

it('does not inherit attributes from a parent class', function (): void {
    $finding = $this->oneFinding($this->scanFixture(), ['agent' => 'ChildAgent']);

    expect($finding->reference->kind->value)->toBe('agent-default')
        ->and($finding->reference->note)->toContain('default model of provider anthropic');
});

it('inherits methods from a parent class and reports the file that declares them', function (): void {
    $report = $this->scanFixture();

    // Both agents share one declaration, so it is listed once, at the place where it is written.
    $finding = $this->oneFinding($report, ['kind' => 'agent-method', 'model' => 'gpt-4o', 'file' => 'app/Ai/Agents/MethodAgent.php']);

    expect($finding->reference->provider)->toBe('openai')
        ->and($this->findings($report, ['file' => 'app/Ai/Agents/InheritsMethodAgent.php']))->toBe([]);
});

it('finds model() in a trait', function (): void {
    $finding = $this->oneFinding($this->scanFixture(), ['agent' => 'TraitAgent']);

    expect($finding->reference->model)->toBe('claude-sonnet-5-5')
        ->and($finding->reference->kind->value)->toBe('agent-method')
        ->and($finding->reference->file)->toEndWith('app/Ai/Concerns/ChoosesModel.php');
});

it('reads config() and constants inside model()', function (): void {
    $report = $this->scanFixture();

    expect($this->oneFinding($report, ['agent' => 'ConfigDrivenAgent'])->reference->model)->toBe('gpt-4o')
        ->and($this->oneFinding($report, ['agent' => 'ConstAgent'])->reference->model)->toBe('claude-sonnet-5-5');
});

it('reads an enum value used in an attribute', function (): void {
    $finding = $this->oneFinding($this->scanFixture(), ['agent' => 'EnumAgent']);

    expect($finding->reference->model)->toBe('gpt-4o')->and($finding->reference->provider)->toBe('openai');
});

it('reports a model() that returns a property as unreadable', function (): void {
    $finding = $this->oneFinding($this->scanFixture(), ['agent' => 'DynamicAgent']);

    expect($finding->status)->toBe(RetirementStatus::Unknown)
        ->and($finding->unknownReason)->toBe('dynamic')
        ->and($finding->reference->model)->toBeNull()
        ->and($finding->reference->provider)->toBe('anthropic')
        ->and($finding->unknownExplanation())->toContain('cannot be read from code');
});

it('reports a model() with several return paths as unreadable', function (): void {
    $finding = $this->oneFinding($this->scanFixture(), ['agent' => 'MultiReturnAgent']);

    expect($finding->unknownReason)->toBe('dynamic')->and($finding->reference->reason)->toContain('more than one way to return');
});

it('skips abstract agents and does not pass their attributes to children', function (): void {
    $report = $this->scanFixture();

    expect($this->findings($report, ['agent' => 'AbstractBaseAgent']))->toBe([])
        ->and($this->oneFinding($report, ['agent' => 'ChildOfAbstractAgent'])->reference->kind->value)->toBe('agent-default');
});

it('finds call sites with a literal model', function (): void {
    $report = $this->scanFixture();

    $sites = array_values(array_map(
        fn (Finding $f): string => basename($f->reference->file, '.php').'|'.$f->reference->provider.'|'.($f->reference->model ?? 'null').'|'.$f->reference->confidence,
        $this->findings($report, ['kind' => 'call-site']),
    ));
    sort($sites);

    $expected = [
        'ProbableController|openai|gpt-4o-mini|probable',
        'SummaryController|anthropic|claude-3-haiku-20240307|certain', // positional arguments
        'SummaryController|anthropic|claude-3-haiku-20240307|certain', // typed parameter, provider from the attribute
        'SummaryController|anthropic|gpt-4o|certain', // provider-only override, model from MethodAgent::model()
        'SummaryController|gemini|gemini-2.5-pro|certain', // variable assigned from FailoverListAgent::make()
        'SummaryController||null|certain', // spread arguments: neither provider nor model is known
        'SummaryController|openai|gpt-4o|certain', // helper call
        'SummaryController|openai|gpt-4o|certain', // broadcast()
        'SummaryController|openai|gpt-4o-mini|certain', // new MethodAgent
        'SummaryController|openai|gpt-4o-mini|certain', // broadcastNow()
        'SummaryController|openai|null|certain', // model passed as a variable
        'web|gemini|gemini-2.5-pro|certain',
    ];
    sort($expected);

    expect($sites)->toBe($expected);
});

it('uses the line of the call for a call-site finding', function (): void {
    $finding = $this->oneFinding($this->scanFixture(), ['kind' => 'call-site', 'model' => 'gpt-4o-mini', 'confidence' => 'probable']);

    expect($finding->reference->line)->toBe($this->lineOf('scan-app/app/Http/Controllers/ProbableController.php', "model: 'gpt-4o-mini'"));
});

it('does not report a call on a class that is not an agent', function (): void {
    expect($this->findings($this->scanFixture(), ['model' => 'claude-3-opus-20240229']))->toBe([]);
});

it('does not report a call in a file that never mentions the SDK', function (): void {
    expect($this->findings($this->scanFixture(), ['model' => 'gpt-4o-unrelated']))->toBe([]);
});

it('does not report a probable call whose model is not a plain string', function (): void {
    $probable = $this->findings($this->scanFixture(), ['confidence' => 'probable']);

    expect($probable)->toHaveCount(1);
});

it('counts calls to non-text SDK features without checking them', function (): void {
    expect($this->scanFixture()->nonTextCalls)->toBe(2);
});

it('skips excluded folders', function (): void {
    $report = $this->scanFixture();

    expect($this->findings($report, ['model' => 'gpt-3.5-turbo-excluded']))->toBe([]);

    $withVendor = $this->scanFixture(exclude: []);

    expect($this->findings($withVendor, ['model' => 'gpt-3.5-turbo-excluded']))->toHaveCount(1);
});

it('keeps going when a file cannot be parsed, and says so', function (): void {
    $report = $this->scanFixture();

    expect($report->warnings)->toHaveCount(1)
        ->and($report->warnings[0])->toContain('app/Console/Broken.php')->toContain('could not be parsed')
        ->and($this->oneFinding($report, ['agent' => 'PlainAgent']))->not->toBeNull();
});

it('never runs the code it scans', function (): void {
    $marker = $this->fixture('scan-app/app/Support/ran.marker');
    @unlink($marker);

    $this->scanFixture();

    expect(file_exists($marker))->toBeFalse()
        ->and(class_exists('App\Ai\Agents\PlainAgent', false))->toBeFalse();
});

it('orders findings with the most urgent first', function (): void {
    $findings = $this->scanFixture()->findings;

    expect($findings[0]->status)->toBe(RetirementStatus::Retired)
        ->and($findings[0]->daysRemaining)->toBe(-27)
        ->and($findings[array_key_last($findings)]->status)->toBe(RetirementStatus::Unknown);
});

it('counts findings by status', function (): void {
    $report = $this->scanFixture();

    expect($report->count(RetirementStatus::Retired) + $report->count(RetirementStatus::Retiring) + $report->count(RetirementStatus::Ok) + $report->count(RetirementStatus::Unknown))
        ->toBe(count($report->findings))
        ->and($report->count(RetirementStatus::Retired))->toBeGreaterThan(0)
        ->and($report->count(RetirementStatus::Retiring))->toBeGreaterThan(0)
        ->and($report->dynamicCount())->toBeGreaterThanOrEqual(4);
});

it('lists findings that retire within a number of days', function (): void {
    $report = $this->scanFixture();

    expect($report->retiringWithin(0))->not->toBeEmpty()
        ->and(array_unique(array_map(fn (Finding $f): ?string => $f->record?->modelId, $report->retiringWithin(0))))->toBe(['claude-3-haiku-20240307'])
        ->and(count($report->retiringWithin(30)))->toBeGreaterThan(count($report->retiringWithin(0)));
});

it('treats a model that the catalog does not know as unknown, not as an error', function (): void {
    $finding = $this->oneFinding($this->scanFixture(), ['kind' => 'call-site', 'provider' => 'anthropic', 'model' => 'gpt-4o']);

    expect($finding->status)->toBe(RetirementStatus::Unknown)->and($finding->unknownReason)->toBe('not_in_catalog');
});

it('makes no network call', function (): void {
    $this->scanFixture();

    Http::assertNothingSent();
});
