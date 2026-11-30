<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Capture\CapturedRequest;
use DewaldHugo\Sunset\Capture\SkipTable;
use DewaldHugo\Sunset\Usage\UsageTable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

pest()->group('database');

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00');

    $this->migrateCaptureTables();
    $this->migrateUsageTable();
});

function insertSkip(string $day, string $reason = 'attachments'): void
{
    DB::table(SkipTable::NAME)->insert(['key_hash' => sha1($day.$reason), 'day' => $day, 'agent' => 'A', 'reason' => $reason, 'skipped' => 1, 'created_at' => now(), 'updated_at' => now()]);
}

function insertUsage(string $day): void
{
    DB::table(UsageTable::NAME)->insert(['key_hash' => sha1($day), 'day' => $day, 'provider' => 'p', 'model' => 'm', 'requests' => 1, 'created_at' => now(), 'updated_at' => now()]);
}

function pruneOutput(array $options = []): array
{
    $code = Artisan::call('sunset:prune', $options);

    return ['code' => $code, 'output' => Artisan::output()];
}

it('has the retention defaults of 14 days for captures and 400 days for usage', function (): void {
    $config = require dirname(__DIR__, 2).'/config/sunset.php';

    expect($config['capture']['retention_days'])->toBe(14)->and($config['usage']['retention_days'])->toBe(400);
});

describe('captures', function (): void {
    it('deletes captures older than the retention period, and keeps the rest', function (): void {
        $old = $this->insertCapture(['captured_at' => '2026-11-01 08:00:00']);
        $recent = $this->insertCapture(['captured_at' => '2026-11-27 08:00:00']);
        $today = $this->insertCapture(['captured_at' => '2026-11-28 11:59:59']);

        ['code' => $code] = pruneOutput();

        expect($code)->toBe(0)->and(DB::table(CapturedRequest::TABLE)->pluck('id')->all())->toEqualCanonicalizing([$recent, $today])->and(DB::table(CapturedRequest::TABLE)->pluck('id')->all())->not->toContain($old);
    });

    it('keeps a capture that is exactly at the limit, and deletes one that is a second older', function (): void {
        // Now is 2026-11-28 12:00:00, so 14 days ago is 2026-11-14 12:00:00.
        $exact = $this->insertCapture(['captured_at' => '2026-11-14 12:00:00']);
        $older = $this->insertCapture(['captured_at' => '2026-11-14 11:59:59']);

        pruneOutput();

        expect(DB::table(CapturedRequest::TABLE)->pluck('id')->all())->toBe([$exact])->and(DB::table(CapturedRequest::TABLE)->pluck('id')->all())->not->toContain($older);
    });

    it('uses the retention period from the config', function (): void {
        config()->set('sunset.capture.retention_days', 3);

        $keep = $this->insertCapture(['captured_at' => '2026-11-26 00:00:00']);
        $this->insertCapture(['captured_at' => '2026-11-24 00:00:00']);

        pruneOutput();

        expect(DB::table(CapturedRequest::TABLE)->pluck('id')->all())->toBe([$keep]);
    });

    it('deletes more than one batch', function (): void {
        $rows = [];

        foreach (range(1, 2500) as $number) {
            $rows[] = ['id' => (string) Str::ulid(), 'invocation_id' => 'i'.$number, 'agent' => 'A', 'provider' => 'p', 'model' => 'm', 'captured_at' => '2026-01-01 00:00:00'];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table(CapturedRequest::TABLE)->insert($chunk);
        }

        $keep = $this->insertCapture();

        ['output' => $output] = pruneOutput();

        expect(DB::table(CapturedRequest::TABLE)->pluck('id')->all())->toBe([$keep])->and($output)->toContain('2500');
    });

    it('deletes a batch of exactly 1000 and ends, without looping for ever', function (): void {
        $rows = [];

        foreach (range(1, 1000) as $number) {
            $rows[] = ['id' => (string) Str::ulid(), 'invocation_id' => 'i'.$number, 'agent' => 'A', 'provider' => 'p', 'model' => 'm', 'captured_at' => '2026-01-01 00:00:00'];
        }

        DB::table(CapturedRequest::TABLE)->insert($rows);

        pruneOutput();

        expect(DB::table(CapturedRequest::TABLE)->count())->toBe(0);
    });
});

describe('skip counts', function (): void {
    it('deletes skip counts older than the capture retention period, by day', function (): void {
        // 14 days before 2026-11-28 is 2026-11-14. Days before that are deleted.
        insertSkip('2026-11-13');
        insertSkip('2026-11-14');
        insertSkip('2026-11-28');

        pruneOutput();

        expect(DB::table(SkipTable::NAME)->orderBy('day')->pluck('day')->all())->toBe(['2026-11-14', '2026-11-28']);
    });
});

describe('usage rows', function (): void {
    it('deletes usage rows older than the usage retention period, by day', function (): void {
        // 400 days before 2026-11-28 is 2025-10-24.
        insertUsage('2025-10-23');
        insertUsage('2025-10-24');
        insertUsage('2026-11-28');

        pruneOutput();

        expect(DB::table(UsageTable::NAME)->orderBy('day')->pluck('day')->all())->toBe(['2025-10-24', '2026-11-28']);
    });

    it('does not use the capture retention period for usage', function (): void {
        config()->set('sunset.capture.retention_days', 1);
        insertUsage('2026-06-01');

        pruneOutput();

        expect(DB::table(UsageTable::NAME)->count())->toBe(1);
    });

    it('uses the retention period from the config', function (): void {
        config()->set('sunset.usage.retention_days', 30);
        insertUsage('2026-10-01');
        insertUsage('2026-11-10');

        pruneOutput();

        expect(DB::table(UsageTable::NAME)->pluck('day')->all())->toBe(['2026-11-10']);
    });
});

describe('the report', function (): void {
    it('says how many rows it deleted from each table', function (): void {
        $this->insertCapture(['captured_at' => '2026-01-01 00:00:00']);
        $this->insertCapture(['captured_at' => '2026-01-02 00:00:00']);
        insertSkip('2026-01-01');
        insertUsage('2024-01-01');
        insertUsage('2024-01-02');
        insertUsage('2024-01-03');

        ['output' => $output] = pruneOutput();

        expect($output)->toContain('Captures', 'Capture skip counts', 'Usage rows', 'older than 14 days', 'older than 400 days', 'Deleted')
            ->and(preg_match('/Captures\s*\|\s*older than 14 days\s*\|\s*2\b/', $output))->toBe(1)
            ->and(preg_match('/Capture skip counts\s*\|\s*older than 14 days\s*\|\s*1\b/', $output))->toBe(1)
            ->and(preg_match('/Usage rows\s*\|\s*older than 400 days\s*\|\s*3\b/', $output))->toBe(1);
    });

    it('deletes nothing in a dry run, and says what it would delete', function (): void {
        $this->insertCapture(['captured_at' => '2026-01-01 00:00:00']);
        insertSkip('2026-01-01');
        insertUsage('2024-01-01');

        ['code' => $code, 'output' => $output] = pruneOutput(['--dry-run' => true]);

        expect($code)->toBe(0)->and($output)->toContain('Would delete')->toContain('Dry run. Nothing was deleted.')
            ->and(DB::table(CapturedRequest::TABLE)->count())->toBe(1)->and(DB::table(SkipTable::NAME)->count())->toBe(1)->and(DB::table(UsageTable::NAME)->count())->toBe(1);
    });

    it('reports a table that does not exist, and carries on with the others', function (): void {
        $this->dropCaptureTables();
        insertUsage('2024-01-01');

        ['code' => $code, 'output' => $output] = pruneOutput();

        expect($code)->toBe(0)->and($output)->toContain('table not found')->and(DB::table(UsageTable::NAME)->count())->toBe(0);
    });

    it('does nothing, and does not fail, when there is nothing old', function (): void {
        $this->insertCapture();

        ['code' => $code] = pruneOutput();

        expect($code)->toBe(0)->and(DB::table(CapturedRequest::TABLE)->count())->toBe(1);
    });
});

it('refuses a retention period that is not a whole number of 1 or more', function (string $key, mixed $value): void {
    config()->set($key, $value);
    $id = $this->insertCapture(['captured_at' => '2020-01-01 00:00:00']);

    ['code' => $code, 'output' => $output] = pruneOutput();

    expect($code)->toBe(2)->and($output)->toContain('must be whole numbers of 1 or more')->and(DB::table(CapturedRequest::TABLE)->pluck('id')->all())->toBe([$id]);
})->with([
    'capture, zero' => ['sunset.capture.retention_days', 0],
    'capture, negative' => ['sunset.capture.retention_days', -5],
    'capture, text' => ['sunset.capture.retention_days', 'forever'],
    'usage, zero' => ['sunset.usage.retention_days', 0],
    'usage, null' => ['sunset.usage.retention_days', null],
]);
