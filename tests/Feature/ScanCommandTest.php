<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->prepareFixtureApp();
    config()->set('sunset.scan.paths', ['app', 'routes']);
});

/**
 * Run the command and return its decoded JSON output.
 *
 * @param  array<string, mixed>  $options
 * @return array{code: int, json: array<string, mixed>}
 */
function scanJson(array $options = []): array
{
    $code = Artisan::call('sunset:scan', ['--json' => true, ...$options]);
    $json = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    return ['code' => $code, 'json' => $json];
}

it('prints a table of known models, most urgent first', function (): void {
    Artisan::call('sunset:scan');
    $output = Artisan::output();

    expect($output)->toContain('Status', 'Location', 'Provider', 'Model', 'Retires', 'Days left', 'Replacement', 'Catalog')
        ->toContain('retired', 'retiring', 'config/ai.php:')
        ->toContain('claude-3-haiku-20240307', '2026-11-01', '-27')
        ->toContain('Scanned')
        ->and(strpos($output, 'claude-3-haiku-20240307'))->toBeLessThan(strpos($output, 'gpt-4o-mini'));
});

it('hides unknown models unless asked', function (): void {
    $this->artisan('sunset:scan')
        ->doesntExpectOutputToContain('DynamicAgent.php')
        ->expectsOutputToContain('(list them with --include-unknown)')
        ->assertExitCode(0);
});

it('lists unknown models, with the reason, when asked', function (): void {
    $this->artisan('sunset:scan', ['--include-unknown' => true])
        ->expectsOutputToContain('DynamicAgent.php')
        ->expectsOutputToContain('Why some models are unknown')
        ->expectsOutputToContain('cannot be read from code')
        ->assertExitCode(0);
});

it('is honest about what a static scan cannot see', function (): void {
    $this->artisan('sunset:scan')
        ->expectsOutputToContain('Blind spots')
        ->expectsOutputToContain('cannot be read from the code')
        ->expectsOutputToContain('2 call(s) to non-text features')
        ->expectsOutputToContain('built at runtime, read from a database, or passed through variables')
        ->expectsOutputToContain('To see the models your app really uses, run: php artisan sunset:usage')
        ->assertExitCode(0);
});

it('explains the star on probable calls', function (): void {
    $this->artisan('sunset:scan')
        ->expectsOutputToContain('means the call looks like an AI SDK call')
        ->assertExitCode(0);
});

it('warns about files it could not parse and carries on', function (): void {
    $this->artisan('sunset:scan')
        ->expectsOutputToContain('Broken.php could not be parsed')
        ->assertExitCode(0);
});

it('exits with 0 when no gate is set, even if models are retired', function (): void {
    $this->artisan('sunset:scan')->assertExitCode(0);
});

it('exits with 1 when a model retires within the window', function (): void {
    $this->artisan('sunset:scan', ['--fail-within' => '30'])
        ->expectsOutputToContain('retired or retire within 30 days')
        ->assertExitCode(1);
});

it('counts a model that is already retired as inside the window', function (): void {
    $this->artisan('sunset:scan', ['--fail-within' => '0'])->assertExitCode(1);
});

it('exits with 0 when nothing retires inside the window', function (): void {
    $this->prepareFixtureApp('2026-10-01 12:00:00');

    // On 2026-10-01 the soonest retirement is claude-3-haiku, 31 days away.
    $this->artisan('sunset:scan', ['--fail-within' => '20'])->assertExitCode(0);
    $this->artisan('sunset:scan', ['--fail-within' => '31'])->assertExitCode(1);
});

it('rejects a --fail-within value that is not a whole number', function (string $value): void {
    $this->artisan('sunset:scan', ['--fail-within' => $value])
        ->expectsOutputToContain('must be a whole number of days')
        ->assertExitCode(2);
})->with(['abc', '-5', '1.5', '']);

it('prints only JSON with --json', function (): void {
    ['code' => $code, 'json' => $json] = scanJson();

    expect($code)->toBe(0)
        ->and($json)->toHaveKeys(['generated_at', 'summary', 'findings', 'blind_spots', 'scan', 'warnings'])
        ->and($json['summary'])->toHaveKeys(['total', 'retired', 'retiring', 'ok', 'unknown'])
        ->and($json['generated_at'])->toStartWith('2026-11-28');
});

it('puts the catalog and scan facts in the JSON', function (): void {
    ['json' => $json] = scanJson();

    expect($json['scan']['catalog_sources'])->toBe(['config', 'litellm'])
        ->and($json['scan']['paths'])->toBe(['app', 'routes'])
        ->and($json['scan']['files_scanned'])->toBeGreaterThan(20)
        ->and($json['blind_spots']['non_text_calls'])->toBe(2)
        ->and($json['blind_spots']['dynamic_references'])->toBeGreaterThanOrEqual(4)
        ->and($json['blind_spots']['files_with_parse_errors'])->toBe(1)
        ->and($json['blind_spots']['note'])->toContain('cannot see');
});

it('describes each finding in the JSON', function (): void {
    ['json' => $json] = scanJson();

    $retired = collect($json['findings'])->firstWhere('model', 'claude-3-haiku-20240307');

    expect($retired)->toMatchArray([
        'status' => 'retired',
        'provider' => 'anthropic',
        'driver' => 'anthropic',
        'retires_on' => '2026-11-01',
        'days_remaining' => -27,
        'catalog_source' => 'litellm',
        'confidence' => 'certain',
    ])->and($retired)->toHaveKeys(['location', 'file', 'line', 'kind', 'agent', 'suggested_replacement', 'note']);
});

it('leaves unknown findings out of the JSON list unless asked, but still counts them', function (): void {
    ['json' => $without] = scanJson();
    ['json' => $with] = scanJson(['--include-unknown' => true]);

    $unknownWithout = collect($without['findings'])->where('status', 'unknown')->count();
    $unknownWith = collect($with['findings'])->where('status', 'unknown')->count();

    expect($unknownWithout)->toBe(0)
        ->and($unknownWith)->toBe($with['summary']['unknown'])
        ->and($without['summary']['unknown'])->toBe($with['summary']['unknown'])
        ->and($unknownWith)->toBeGreaterThan(0);
});

it('explains an unknown finding in the JSON', function (): void {
    ['json' => $json] = scanJson(['--include-unknown' => true]);

    $dynamic = collect($json['findings'])->firstWhere('unknown_reason', 'dynamic');
    $missing = collect($json['findings'])->firstWhere('unknown_reason', 'not_in_catalog');

    expect($dynamic['note'])->toContain('cannot be read from code')
        ->and($dynamic['model'])->toBeNull()
        ->and($missing['note'])->toBe('not in the catalog');
});

it('reports the --fail-within result in the JSON and uses the exit code', function (): void {
    ['code' => $code, 'json' => $json] = scanJson(['--fail-within' => '30']);

    expect($code)->toBe(1)
        ->and($json['fail_within']['days'])->toBe(30)
        ->and($json['fail_within']['exceeded'])->toBeTrue()
        ->and($json['fail_within']['count'])->toBeGreaterThan(0);
});

it('does not add a fail_within block when the gate is not set', function (): void {
    ['json' => $json] = scanJson();

    expect($json)->not->toHaveKey('fail_within');
});

it('searches only the paths given with --path', function (): void {
    ['json' => $json] = scanJson(['--path' => ['app/Ai/Agents/PlainAgent.php']]);

    $files = collect($json['findings'])->pluck('file')->unique()->values()->all();

    expect($json['scan']['files_scanned'])->toBe(1)
        ->and($files)->toContain('app/Ai/Agents/PlainAgent.php', 'config/ai.php')
        ->and($files)->not->toContain('app/Ai/Agents/MethodAgent.php');
});

it('reads the folders and exclusions from config', function (): void {
    config()->set('sunset.scan.paths', ['routes']);

    ['json' => $json] = scanJson();

    expect($json['scan']['paths'])->toBe(['routes'])->and($json['scan']['files_scanned'])->toBe(1);
});

it('says so when there is nothing to report', function (): void {
    config()->set('ai', []);

    $this->artisan('sunset:scan', ['--path' => ['nowhere']])
        ->expectsOutputToContain('No laravel/ai model references were found')
        ->assertExitCode(0);
});

it('uses the warn_within_days setting for the retiring label', function (): void {
    config()->set('sunset.scan.warn_within_days', 1);

    ['json' => $json] = scanJson();

    // claude-3-5-haiku retires in 12 days, so with a 1 day window it is "ok".
    $haiku = collect($json['findings'])->where('model', 'claude-3-5-haiku-20241022')->first();

    expect($haiku['status'])->toBe('ok');
});

it('exits with 2 and a clear message when the catalog is misconfigured', function (): void {
    config()->set('sunset.catalog.chain', ['nonsense']);

    $this->artisan('sunset:scan')
        ->expectsOutputToContain('The scan could not run')
        ->assertExitCode(2);
});

it('makes no network call', function (): void {
    Artisan::call('sunset:scan', ['--json' => true]);

    Http::assertNothingSent();
});
