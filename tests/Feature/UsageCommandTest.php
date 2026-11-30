<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Tests\Support\OtherAgent;
use DewaldHugo\Sunset\Tests\Support\TrackedAgent;
use DewaldHugo\Sunset\Usage\DirectUsageWriter;
use DewaldHugo\Sunset\Usage\UsageEvent;
use DewaldHugo\Sunset\Usage\UsageWriter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

pest()->group('database');

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00');
    config()->set('sunset.catalog.litellm.fetch', false);
    config()->set('sunset.catalog.litellm.snapshot_path', $this->fixture('catalog/usage-snapshot.json'));

    $this->migrateUsageTable();
});

/**
 * Add usage rows to the table.
 */
function seedUsage(string $day, string $provider, string $model, ?string $resolved, string $agent, int $requests, int $failures = 0, int $notFound = 0): void
{
    app(DirectUsageWriter::class)->write(UsageEvent::make($day, $provider, $model, $resolved, $agent, $requests, $failures, $notFound));
}

function seedTypicalUsage(): void
{
    seedUsage('2026-11-28', 'openai', 'gpt-4o', 'gpt-4o-2024-05-13', TrackedAgent::class, 120, 2);
    seedUsage('2026-11-20', 'openai', 'gpt-4o', 'gpt-4o-2024-05-13', TrackedAgent::class, 80);
    seedUsage('2026-11-28', 'openai', 'gpt-4o', null, OtherAgent::class, 30);
    seedUsage('2026-11-28', 'anthropic', 'claude-3-haiku-20240307', null, TrackedAgent::class, 10, 4, 4);
    seedUsage('2026-11-28', 'anthropic', 'claude-haiku-4-5', 'claude-haiku-4-5-20251001', TrackedAgent::class, 500);
    seedUsage('2026-11-28', 'gemini', 'gemini-2.5-pro', null, OtherAgent::class, 7);
    seedUsage('2026-11-28', 'openai', 'my-private-model', null, OtherAgent::class, 3);
    seedUsage('2026-10-01', 'anthropic', 'claude-sonnet-old', null, TrackedAgent::class, 99);
}

/**
 * Run the command and return its text output.
 *
 * @param  array<string, mixed>  $options
 * @return array{code: int, output: string}
 */
function runUsage(array $options = []): array
{
    $code = Artisan::call('sunset:usage', $options);

    return ['code' => $code, 'output' => Artisan::output()];
}

/**
 * Run the command with --json and return the decoded document.
 *
 * @param  array<string, mixed>  $options
 * @return array{code: int, json: array<string, mixed>}
 */
function usageJson(array $options = []): array
{
    ['code' => $code, 'output' => $output] = runUsage(['--json' => true, ...$options]);

    return ['code' => $code, 'json' => json_decode($output, true, flags: JSON_THROW_ON_ERROR)];
}

it('lists the models that were really used, with request counts and retirement data', function (): void {
    seedTypicalUsage();

    ['code' => $code, 'output' => $output] = runUsage();

    expect($code)->toBe(0)
        ->and($output)->toContain('Status', 'Provider', 'Model', 'Requests', 'Failures', 'Not found', 'Agents', 'Last seen', 'Retires', 'Days left', 'Replacement', 'Catalog')
        ->toContain('gpt-4o -> gpt-4o-2024-05-13', '2026-12-20', 'claude-3-haiku-20240307', '2026-11-01', 'gemini-2.5-pro', 'my-private-model')
        ->toContain('Last 30 day(s), from 2026-10-30 (UTC)');
});

it('adds up days, and shows the last day a model was seen', function (): void {
    seedTypicalUsage();

    ['json' => $json] = usageJson();

    $gpt = collect($json['models'])->firstWhere('resolved_model', 'gpt-4o-2024-05-13');

    expect($gpt['requests'])->toBe(200)->and($gpt['failures'])->toBe(2)->and($gpt['last_seen'])->toBe('2026-11-28');
});

it('looks up the model the provider reported before the requested model', function (): void {
    seedTypicalUsage();

    ['json' => $json] = usageJson();

    $exact = collect($json['models'])->firstWhere('resolved_model', 'gpt-4o-2024-05-13');
    $alias = collect($json['models'])->first(fn (array $row): bool => $row['model'] === 'gpt-4o' && $row['resolved_model'] === null);

    // The alias "gpt-4o" matches two snapshots with different dates, so on its own it is unknown.
    // The model the provider reported is exact, so it has a date.
    expect($exact)->toMatchArray(['status' => 'retiring', 'retires_on' => '2026-12-20', 'days_remaining' => 22, 'matched_on' => 'resolved', 'catalog_model' => 'gpt-4o-2024-05-13'])
        ->and($alias)->toMatchArray(['status' => 'unknown', 'unknown_reason' => 'ambiguous', 'matched_on' => null, 'retires_on' => null]);
});

it('falls back to the requested model when the reported one is not in the catalog', function (): void {
    seedUsage('2026-11-28', 'anthropic', 'claude-3-haiku-20240307', 'claude-3-haiku-some-new-build', TrackedAgent::class, 5);

    ['json' => $json] = usageJson();

    expect($json['models'][0])->toMatchArray(['status' => 'retired', 'matched_on' => 'requested', 'catalog_model' => 'claude-3-haiku-20240307']);
});

it('puts the most urgent models first and unknown ones last', function (): void {
    seedTypicalUsage();

    ['json' => $json] = usageJson();

    $statuses = array_column($json['models'], 'status');

    expect($statuses[0])->toBe('retired')
        ->and($statuses)->toBe(['retired', 'retiring', 'retiring', 'ok', 'unknown', 'unknown'])
        ->and(array_column($json['models'], 'model'))->toBe(['claude-3-haiku-20240307', 'gemini-2.5-pro', 'gpt-4o', 'claude-haiku-4-5', 'gpt-4o', 'my-private-model']);
});

it('leaves out days before the window, and includes them when the window is wider', function (): void {
    seedTypicalUsage();

    $narrow = array_column(usageJson()['json']['models'], 'model');
    $wide = array_column(usageJson(['--days' => '60'])['json']['models'], 'model');

    expect($narrow)->not->toContain('claude-sonnet-old')->and($wide)->toContain('claude-sonnet-old');
});

it('counts the window including today', function (): void {
    seedUsage('2026-11-28', 'openai', 'today', null, TrackedAgent::class, 1);
    seedUsage('2026-11-27', 'openai', 'yesterday', null, TrackedAgent::class, 1);

    expect(array_column(usageJson(['--days' => '1'])['json']['models'], 'model'))->toBe(['today'])
        ->and(usageJson(['--days' => '1'])['json']['window'])->toBe(['days' => 1, 'from' => '2026-11-28', 'to' => '2026-11-28'])
        ->and(array_column(usageJson(['--days' => '2'])['json']['models'], 'model'))->toEqualCanonicalizing(['today', 'yesterday']);
});

it('splits each model by agent with --by-agent', function (): void {
    seedUsage('2026-11-28', 'anthropic', 'claude-haiku-4-5', 'claude-haiku-4-5-20251001', TrackedAgent::class, 5);
    seedUsage('2026-11-28', 'anthropic', 'claude-haiku-4-5', 'claude-haiku-4-5-20251001', OtherAgent::class, 7);

    $together = usageJson()['json']['models'];
    $split = usageJson(['--by-agent' => true])['json']['models'];

    expect($together)->toHaveCount(1)
        ->and($together[0])->toMatchArray(['requests' => 12, 'agents' => 2, 'agent' => null])
        ->and($split)->toHaveCount(2)
        ->and(array_column($split, 'agent'))->toEqualCanonicalizing([TrackedAgent::class, OtherAgent::class]);

    expect(runUsage(['--by-agent' => true])['output'])->toContain('Agent')->toContain(TrackedAgent::class);
});

it('prints a document of JSON and nothing else', function (): void {
    seedTypicalUsage();

    ['code' => $code, 'json' => $json] = usageJson();

    expect($code)->toBe(0)
        ->and($json)->toHaveKeys(['generated_at', 'window', 'summary', 'models'])
        ->and($json['summary'])->toMatchArray(['models' => 6, 'requests' => 750, 'failures' => 6, 'retired' => 1, 'retiring' => 2, 'ok' => 1, 'unknown' => 2])
        ->and($json['window'])->toBe(['days' => 30, 'from' => '2026-10-30', 'to' => '2026-11-28'])
        ->and($json['models'][0])->toHaveKeys(['status', 'provider', 'driver', 'model', 'resolved_model', 'agent', 'agents', 'requests', 'failures', 'not_found_failures', 'last_seen', 'retires_on', 'days_remaining', 'suggested_replacement', 'catalog_source', 'catalog_model', 'matched_on', 'unknown_reason']);
});

it('warns about models that returned model-not-found errors', function (): void {
    seedTypicalUsage();

    ['output' => $output] = runUsage();

    expect($output)->toContain('anthropic / claude-3-haiku-20240307 returned 4 "model not found" error(s)')
        ->and($output)->not->toContain('openai / gpt-4o returned');
});

it('says how many models are unknown and why', function (): void {
    seedTypicalUsage();

    expect(runUsage()['output'])->toContain('2 model(s) are unknown')->toContain('catalog.overrides');
});

it('tells the reader what the report cannot show', function (): void {
    seedTypicalUsage();

    expect(runUsage()['output'])->toContain('Only models that were called in this window are listed')->toContain('sunset:scan');
});

it('exits with 1 when a model in use is retired or retires within the window', function (): void {
    seedTypicalUsage();

    expect(runUsage(['--fail-within' => '30'])['code'])->toBe(1)
        ->and(runUsage(['--fail-within' => '0'])['code'])->toBe(1)
        ->and(runUsage(['--fail-within' => '30'])['output'])->toContain('in use are retired or retire within 30 days');
});

it('exits with 0 when nothing in use retires inside the window', function (): void {
    Carbon::setTestNow('2026-10-10 12:00:00');
    seedTypicalUsage();

    // On 10 October the soonest retirement is claude-3-haiku, 22 days away.
    expect(runUsage(['--fail-within' => '21'])['code'])->toBe(0)
        ->and(runUsage(['--fail-within' => '22'])['code'])->toBe(1);
});

it('reports the --fail-within result in the JSON', function (): void {
    seedTypicalUsage();

    ['code' => $code, 'json' => $json] = usageJson(['--fail-within' => '30']);

    expect($code)->toBe(1)->and($json['fail_within'])->toBe(['days' => 30, 'exceeded' => true, 'count' => 3]);
});

it('says so when nothing was recorded', function (): void {
    ['code' => $code, 'output' => $output] = runUsage();

    expect($code)->toBe(0)->and($output)->toContain('No model usage was recorded in the last 30 day(s)')->toContain('sunset.usage.enabled');
});

it('gives an empty JSON report when nothing was recorded', function (): void {
    ['json' => $json] = usageJson();

    expect($json['models'])->toBe([])->and($json['summary']['models'])->toBe(0);
});

it('explains how to create the table when it is missing, and exits with 2', function (): void {
    $this->dropUsageTable();

    ['code' => $code, 'output' => $output] = runUsage();

    expect($code)->toBe(2)->and($output)->toContain('does not exist', 'vendor:publish --tag=sunset-migrations', 'php artisan migrate');
});

it('rejects options that are not whole numbers', function (array $options): void {
    expect(runUsage($options)['code'])->toBe(2);
})->with([
    'days is zero' => [['--days' => '0']],
    'days is text' => [['--days' => 'abc']],
    'days is negative' => [['--days' => '-3']],
    'days has a decimal' => [['--days' => '1.5']],
    'fail-within is text' => [['--fail-within' => 'soon']],
    'fail-within is negative' => [['--fail-within' => '-1']],
]);

it('includes counts that are still waiting in the cache when the mode is buffered', function (): void {
    config()->set('sunset.usage.mode', 'buffered');
    $this->app->forgetInstance(UsageWriter::class);

    TrackedAgent::fake(['ok']);
    TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');
    TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');

    expect($this->usageRows())->toBe([]);

    ['json' => $json] = usageJson();

    expect($json['models'])->toHaveCount(1)->and($json['models'][0]['requests'])->toBe(2);
});

it('uses the warn_within_days setting for the retiring label', function (): void {
    seedTypicalUsage();
    config()->set('sunset.scan.warn_within_days', 1);

    $gemini = collect(usageJson()['json']['models'])->firstWhere('model', 'gemini-2.5-pro');

    expect($gemini['status'])->toBe('ok')->and($gemini['days_remaining'])->toBe(3);
});

it('makes no network call', function (): void {
    seedTypicalUsage();

    runUsage();

    Http::assertNothingSent();
});
