<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Capture\CaptureKeys;
use DewaldHugo\Sunset\Tests\Support\OtherAgent;
use DewaldHugo\Sunset\Tests\Support\TrackedAgent;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\AiManager;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;

pest()->group('database');

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00');
    config()->set('sunset.usage.enabled', false);

    $this->migrateCaptureTables();
});

function captureRun(string $agent = TrackedAgent::class, string $text = 'hello from jane@example.com', array $attachments = []): void
{
    $agent::fake(['reply']);

    $prompt = new AgentPrompt(new $agent, $text, $attachments, app(AiManager::class)->textProvider('anthropic'), 'claude-haiku-4-5', invocationId: 'inv-'.uniqid());

    event(new PromptingAgent($prompt->invocationId, $prompt));
    event(new AgentPrompted($prompt->invocationId, $prompt, new AgentResponse($prompt->invocationId, 'reply', new TextUsage(10, 5), new Meta('anthropic'))));

    app()->forgetScopedInstances();
}

/**
 * @param  array<string, mixed>  $options
 * @return array{code: int, output: string}
 */
function captures(array $options = []): array
{
    $code = Artisan::call('sunset:captures', $options);

    return ['code' => $code, 'output' => Artisan::output()];
}

describe('the overview', function (): void {
    it('says that capture is off when the sample rate is 0', function (): void {
        config()->set('sunset.capture.sample_rate', 0);

        ['code' => $code, 'output' => $output] = captures();

        expect($code)->toBe(0)->and($output)->toContain('Capture is OFF.')->toContain('SUNSET_CAPTURE_SAMPLE_RATE');
    });

    it('says that capture is on, with the rate and the daily cap', function (): void {
        config()->set('sunset.capture.sample_rate', 0.25);
        config()->set('sunset.capture.max_per_agent_per_day', 40);

        ['output' => $output] = captures();

        expect($output)->toContain('Capture is ON.')->toContain('Sample rate 0.25')->toContain('daily cap per agent 40');
    });

    it('says which key protects the content, and the retention', function (): void {
        expect(captures()['output'])->toContain('the app key (APP_KEY)')->toContain('Retention: 14 days');

        config()->set('sunset.capture.key', 'base64:'.base64_encode(random_bytes(32)));
        config()->set('sunset.capture.retention_days', 30);
        $this->app->forgetInstance(CaptureKeys::class);

        expect(captures()['output'])->toContain('the capture key (SUNSET_CAPTURE_KEY)')->toContain('Retention: 30 days');
    });

    it('is on when only one agent has a rate', function (): void {
        config()->set('sunset.capture.sample_rate', 0);
        config()->set('sunset.capture.agents', [TrackedAgent::class => ['sample_rate' => 1]]);

        expect(captures()['output'])->toContain('Capture is ON.');
    });
});

describe('what was captured', function (): void {
    it('says so when there is nothing yet', function (): void {
        expect(captures()['output'])->toContain('No captures in the last 14 day(s).');
    });

    it('counts the captures of each agent, with redactions and the last capture', function (): void {
        captureRun();
        captureRun();
        captureRun(OtherAgent::class);

        $output = captures()['output'];

        expect($output)->toContain('Captured in the last 14 day(s):', 'Agent', 'Captures', 'Truncated', 'Values redacted', 'Last captured')
            ->toContain(TrackedAgent::class)->toContain(OtherAgent::class)->toContain('2026-11-28 12:00:00')
            ->and(preg_match('/'.preg_quote(TrackedAgent::class, '/').'\s*\|\s*2\s*\|\s*0\s*\|\s*2\s*\|/', $output))->toBe(1);
    });

    it('leaves out captures that are older than the window', function (): void {
        captureRun();
        $this->insertCapture(['agent' => 'App\OldAgent', 'captured_at' => '2026-10-01 10:00:00']);

        expect(captures()['output'])->not->toContain('App\OldAgent')
            ->and(captures(['--days' => '90'])['output'])->toContain('App\OldAgent');
    });

    it('lists the most recent captures, newest first, and says how to print one', function (): void {
        captureRun(text: 'first');
        Carbon::setTestNow('2026-11-28 12:30:00');
        captureRun(text: 'second');

        $output = captures()['output'];

        expect($output)->toContain('Most recent. Print one in full with: php artisan sunset:captures --show=ID')
            ->toContain('Tokens in/out', 'Instructions', 'recomputed')
            ->and(strpos($output, '12:30:00'))->toBeLessThan(strrpos($output, '12:00:00'));
    });

    it('shows only as many recent captures as --limit', function (): void {
        foreach (range(1, 4) as $minute) {
            Carbon::setTestNow("2026-11-28 12:0{$minute}:00");
            captureRun();
        }

        $ids = fn (string $output): int => preg_match_all('/\b01[0-9a-hjkmnp-tv-z]{24}\b/i', $output);

        expect($ids(captures(['--limit' => '2'])['output']))->toBe(2)->and($ids(captures()['output']))->toBe(4);
    });

    it('can be limited to one agent', function (): void {
        captureRun();
        captureRun(OtherAgent::class);

        $output = captures(['--agent' => OtherAgent::class])['output'];

        expect($output)->toContain(OtherAgent::class)->not->toContain('TrackedAgent');
    });

    it('does not decrypt anything to show the overview', function (): void {
        captureRun();

        // A wrong key would make decrypting fail. The overview must not need it.
        config()->set('sunset.capture.key', 'base64:'.base64_encode(random_bytes(32)));
        $this->app->forgetInstance(CaptureKeys::class);

        expect(captures()['code'])->toBe(0)->and(captures()['output'])->toContain(TrackedAgent::class);
    });
});

describe('what was skipped', function (): void {
    it('lists skipped requests by agent and reason, with a plain description', function (): void {
        captureRun(attachments: ['a.pdf']);
        captureRun(attachments: ['b.pdf']);
        captureRun(OtherAgent::class, attachments: ['c.pdf']);

        $output = captures()['output'];

        expect($output)->toContain('Picked for capture, but not saved')->toContain('requests that the sampler did not pick are not counted')
            ->toContain('request had attachments (attachments)')
            ->and(preg_match('/'.preg_quote(TrackedAgent::class, '/').'\s*\|\s*request had attachments \(attachments\)\s*\|\s*2\s*\|/', $output))->toBe(1);
    });

    it('describes each reason', function (): void {
        foreach (['daily_cap' => 'daily cap reached', 'opted_out' => 'agent opted out', 'store_not_atomic' => 'cache store cannot count atomically', 'failed' => 'run failed', 'pending_approval' => 'waiting for tool approval', 'capture_error' => 'capture failed with an error'] as $reason => $words) {
            DB::table('sunset_capture_skips')->insert(['key_hash' => sha1($reason), 'day' => '2026-11-28', 'agent' => 'A', 'reason' => $reason, 'skipped' => 3, 'created_at' => now(), 'updated_at' => now()]);
        }

        $output = captures()['output'];

        foreach (['daily_cap' => 'daily cap reached', 'opted_out' => 'agent opted out', 'store_not_atomic' => 'cache store cannot count atomically', 'failed' => 'run failed', 'pending_approval' => 'waiting for tool approval', 'capture_error' => 'capture failed with an error'] as $reason => $words) {
            expect($output)->toContain("{$words} ({$reason})");
        }
    });

    it('shows a reason it does not know as it is', function (): void {
        DB::table('sunset_capture_skips')->insert(['key_hash' => 'x', 'day' => '2026-11-28', 'agent' => 'A', 'reason' => 'from_a_newer_version', 'skipped' => 1, 'created_at' => now(), 'updated_at' => now()]);

        expect(captures()['output'])->toContain('from_a_newer_version (from_a_newer_version)');
    });

    it('counts days inside the window, counting today', function (): void {
        DB::table('sunset_capture_skips')->insert([
            ['key_hash' => 'a', 'day' => '2026-11-28', 'agent' => 'Today', 'reason' => 'attachments', 'skipped' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['key_hash' => 'b', 'day' => '2026-11-27', 'agent' => 'Yesterday', 'reason' => 'attachments', 'skipped' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $output = captures(['--days' => '1'])['output'];

        expect($output)->toContain('Today')->not->toContain('Yesterday');
    });

    it('has no skip section when nothing was skipped', function (): void {
        captureRun();

        expect(captures()['output'])->not->toContain('Picked for capture, but not saved');
    });
});

describe('--show', function (): void {
    it('prints one capture in full, decrypted, as redacted content', function (): void {
        captureRun(text: 'Mail jane@example.com now');
        $id = $this->captures()[0]->id;

        ['code' => $code, 'output' => $output] = captures(['--show' => $id]);

        $data = json_decode($output, true);

        expect($code)->toBe(0)
            ->and($data['id'])->toBe($id)
            ->and($data['agent'])->toBe(TrackedAgent::class)
            ->and($data['instructions'])->toBe('You are a test agent.')
            ->and($data['instructions_source'])->toBe('recomputed')
            ->and($data['messages'])->toBe([['role' => 'user', 'content' => 'Mail [EMAIL_1] now']])
            ->and($data['usage'])->toBe(['input_tokens' => 10, 'output_tokens' => 5, 'cache_read_tokens' => null])
            ->and($data)->toHaveKeys(['invocation_id', 'parent_invocation_id', 'captured_at', 'provider', 'model', 'resolved_model', 'latency_ms', 'truncated', 'redaction_count', 'has_subject', 'tools', 'tool_calls', 'output_schema', 'response'])
            ->and($output)->not->toContain('jane@example.com');
    });

    it('does not print the hash of the subject, only whether there is one', function (): void {
        $id = $this->insertCapture(['subject_hash' => str_repeat('a', 64)]);

        $data = json_decode(captures(['--show' => $id])['output'], true);

        expect($data['has_subject'])->toBeTrue()->and(json_encode($data))->not->toContain(str_repeat('a', 64));
    });

    it('says so when there is no capture with that id', function (): void {
        ['code' => $code, 'output' => $output] = captures(['--show' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']);

        expect($code)->toBe(1)->and($output)->toContain('No capture has the id 01ARZ3NDEKTSV4RRFFQ69G5FAV.');
    });

    it('says so when the capture cannot be decrypted, and what may have happened', function (): void {
        captureRun();
        $id = $this->captures()[0]->id;

        config()->set('sunset.capture.key', 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc')));
        $this->app->forgetInstance(CaptureKeys::class);

        ['code' => $code, 'output' => $output] = captures(['--show' => $id]);

        expect($code)->toBe(1)->and($output)->toContain('could not be decrypted')->toContain('without keeping the old key');
    });

    describe('in production', function (): void {
        beforeEach(function (): void {
            $this->app->detectEnvironment(fn (): string => 'production');
            captureRun();
            $this->id = $this->captures()[0]->id;
        });

        it('asks before it prints, and prints nothing when the answer is no', function (): void {
            $this->artisan('sunset:captures', ['--show' => $this->id])
                ->expectsConfirmation('This is a production environment. The capture holds redacted request content, and redaction does not find every personal detail. Print it?', 'no')
                ->expectsOutputToContain('Nothing was printed.')
                ->assertFailed();
        });

        it('prints when the answer is yes', function (): void {
            $this->artisan('sunset:captures', ['--show' => $this->id])
                ->expectsConfirmation('This is a production environment. The capture holds redacted request content, and redaction does not find every personal detail. Print it?', 'yes')
                ->expectsOutputToContain('"agent"')
                ->assertSuccessful();
        });

        it('prints without asking with --force', function (): void {
            ['code' => $code, 'output' => $output] = captures(['--show' => $this->id, '--force' => true]);

            expect($code)->toBe(0)->and(json_decode($output, true)['id'])->toBe($this->id);
        });

        it('refuses when it cannot ask and --force was not given', function (): void {
            $this->artisan('sunset:captures', ['--show' => $this->id, '--no-interaction' => true])
                ->expectsOutputToContain('Add --force to print a capture without being asked.')
                ->assertFailed();
        });

        it('does not ask for the overview, which prints no content', function (): void {
            expect(captures()['code'])->toBe(0)->and(captures()['output'])->toContain('Captured in the last');
        });
    });

    it('does not ask outside production', function (): void {
        $this->app->detectEnvironment(fn (): string => 'local');
        captureRun();

        expect(captures(['--show' => $this->captures()[0]->id])['code'])->toBe(0);
    });
});

describe('when it cannot run', function (): void {
    it('explains how to create the tables when they are missing, and exits with 2', function (): void {
        $this->dropCaptureTables();

        ['code' => $code, 'output' => $output] = captures();

        expect($code)->toBe(2)->and($output)->toContain('does not exist', 'vendor:publish --tag=sunset-migrations', 'php artisan migrate', 'SUNSET_CAPTURE_SAMPLE_RATE');
    });

    it('rejects options that are not whole numbers', function (array $options): void {
        expect(captures($options)['code'])->toBe(2);
    })->with([
        'days zero' => [['--days' => '0']],
        'days text' => [['--days' => 'week']],
        'limit zero' => [['--limit' => '0']],
        'limit negative' => [['--limit' => '-1']],
    ]);
});
