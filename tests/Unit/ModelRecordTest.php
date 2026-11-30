<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use DewaldHugo\Sunset\Catalog\ModelRecord;
use DewaldHugo\Sunset\Enums\RetirementStatus;

function recordRetiring(?string $date): ModelRecord
{
    return new ModelRecord(
        provider: 'openai',
        modelId: 'gpt-x',
        deprecationDate: $date === null ? null : ModelRecord::parseDate($date),
    );
}

it('counts whole days until retirement', function (string $now, int $days): void {
    $record = recordRetiring('2026-12-31');

    expect($record->daysRemaining(CarbonImmutable::parse($now, 'UTC')))->toBe($days);
})->with([
    'a month before' => ['2026-12-01 10:00:00', 30],
    'the day before' => ['2026-12-30 23:59:59', 1],
    'on the day, morning' => ['2026-12-31 00:00:01', 0],
    'on the day, evening' => ['2026-12-31 23:59:59', 0],
    'the day after' => ['2027-01-01 00:00:00', -1],
]);

it('uses the UTC calendar day, whatever the timezone of "now"', function (): void {
    $record = recordRetiring('2026-12-31');

    // 2026-12-31 23:30 in New York is already 2027-01-01 in UTC.
    $now = CarbonImmutable::parse('2026-12-31 23:30:00', 'America/New_York');

    expect($record->daysRemaining($now))->toBe(-1);
});

it('has no days remaining without a date', function (): void {
    expect(recordRetiring(null)->daysRemaining(CarbonImmutable::now()))->toBeNull();
});

it('works out the retirement status', function (string $now, RetirementStatus $status): void {
    expect(recordRetiring('2026-12-31')->status(CarbonImmutable::parse($now, 'UTC'), 30))->toBe($status);
})->with([
    'well before the window' => ['2026-06-01', RetirementStatus::Ok],
    'one day before the window' => ['2026-11-30', RetirementStatus::Ok],
    'the first day of the window' => ['2026-12-01', RetirementStatus::Retiring],
    'the day before retirement' => ['2026-12-30', RetirementStatus::Retiring],
    'the day of retirement' => ['2026-12-31', RetirementStatus::Retired],
    'after retirement' => ['2027-03-01', RetirementStatus::Retired],
]);

it('treats a known model without a date as ok', function (): void {
    expect(recordRetiring(null)->status(CarbonImmutable::now(), 30))->toBe(RetirementStatus::Ok);
});

it('parses a strict date', function (): void {
    expect(ModelRecord::parseDate('2026-02-28')->format('Y-m-d'))->toBe('2026-02-28');
});

it('rejects bad dates', function (string $value): void {
    ModelRecord::parseDate($value);
})->with(['2026-02-30', '2026-2-3', '31-12-2026', 'tomorrow', '', '2026-13-01'])->throws(InvalidArgumentException::class);

it('gives equal signatures to records with the same facts and different ids', function (): void {
    $a = new ModelRecord('openai', 'a', inputPerMillion: 1.0, deprecationDate: ModelRecord::parseDate('2027-01-01'));
    $b = new ModelRecord('openai', 'b', inputPerMillion: 1.0, deprecationDate: ModelRecord::parseDate('2027-01-01'));
    $c = new ModelRecord('openai', 'c', inputPerMillion: 2.0, deprecationDate: ModelRecord::parseDate('2027-01-01'));

    expect($a->signature())->toBe($b->signature())->and($a->signature())->not->toBe($c->signature());
});

it('exports to an array', function (): void {
    $record = new ModelRecord('openai', 'gpt-x', ['gpt'], ModelRecord::parseDate('2027-01-01'), 'openai:gpt-y', 1.5, 6.0, 0.15, 'https://example.test', 'config');

    expect($record->toArray())->toBe([
        'provider' => 'openai',
        'model' => 'gpt-x',
        'aliases' => ['gpt'],
        'retires_on' => '2027-01-01',
        'replacement' => 'openai:gpt-y',
        'input_per_million' => 1.5,
        'output_per_million' => 6.0,
        'cached_input_per_million' => 0.15,
        'url' => 'https://example.test',
        'source' => 'config',
    ]);
});
