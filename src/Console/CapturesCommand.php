<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Console;

use DewaldHugo\Sunset\Capture\CapturedRequest;
use DewaldHugo\Sunset\Capture\CaptureKeys;
use DewaldHugo\Sunset\Capture\CaptureTable;
use DewaldHugo\Sunset\Capture\Sampler;
use DewaldHugo\Sunset\Capture\SkipTable;
use DewaldHugo\Sunset\Enums\SkipReason;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Shows what capture has stored, and what it skipped. `--show` prints one capture, decrypted.
 *
 * What it prints is the REDACTED content, as it is stored. Pattern redaction does not find names, addresses or
 * free-text details about people, so read a capture before you trust the redaction for your data.
 */
class CapturesCommand extends Command
{
    protected $signature = 'sunset:captures
        {--days=14 : How many days back to look}
        {--agent= : Only this agent class}
        {--limit=10 : How many recent captures to list}
        {--show= : Print one capture in full, by its id}
        {--force : In production, do not ask before printing a capture}';

    protected $description = 'Show captured requests, skipped ones, and the capture settings';

    public function handle(): int
    {
        $days = $this->whole('days', 1);
        $limit = $this->whole('limit', 1);

        if ($days === false || $limit === false) {
            $this->components->error('--days and --limit must be whole numbers of 1 or more.');

            return 2;
        }

        $table = $this->laravel->make(CaptureTable::class);

        if (! $table->exists()) {
            $this->components->error('The "'.CapturedRequest::TABLE.'" table does not exist.');
            $this->line('Run these two commands, then turn capture on with SUNSET_CAPTURE_SAMPLE_RATE:');
            $this->line('  php artisan vendor:publish --tag=sunset-migrations');
            $this->line('  php artisan migrate');

            return 2;
        }

        if (is_string($this->option('show')) && $this->option('show') !== '') {
            return $this->show((string) $this->option('show'));
        }

        $this->settings();
        $this->summary($days);
        $this->skipped($days);
        $this->recent($days, $limit);

        return self::SUCCESS;
    }

    private function settings(): void
    {
        $sampler = $this->laravel->make(Sampler::class);
        $keys = $this->laravel->make(CaptureKeys::class);

        $this->line($sampler->isEnabled()
            ? '<fg=yellow>Capture is ON.</> Sample rate '.(float) config('sunset.capture.sample_rate', 0).', daily cap per agent '.(config('sunset.capture.max_per_agent_per_day') ?? 'none').'.'
            : '<fg=green>Capture is OFF.</> Set SUNSET_CAPTURE_SAMPLE_RATE above 0 to turn it on.');
        $this->line('Content is encrypted with '.($keys->usesDedicatedKey() ? 'the capture key (SUNSET_CAPTURE_KEY).' : 'the app key (APP_KEY).').' Retention: '.(int) config('sunset.capture.retention_days', 14).' days.');
        $this->newLine();
    }

    private function summary(int $days): void
    {
        $query = $this->laravel->make(CaptureTable::class)->connection()->table(CapturedRequest::TABLE)
            ->where('captured_at', '>=', Carbon::now()->subDays($days)->format('Y-m-d H:i:s'))
            ->selectRaw('agent, count(*) as captures, sum(case when truncated then 1 else 0 end) as truncated, sum(redaction_count) as redactions, max(captured_at) as last_at')
            ->groupBy('agent')
            ->orderByDesc('captures');

        if (is_string($this->option('agent')) && $this->option('agent') !== '') {
            $query->where('agent', ltrim((string) $this->option('agent'), '\\'));
        }

        $rows = $query->get();

        if ($rows->isEmpty()) {
            $this->components->info("No captures in the last {$days} day(s).");

            return;
        }

        $this->line("Captured in the last {$days} day(s):");
        $this->table(
            ['Agent', 'Captures', 'Truncated', 'Values redacted', 'Last captured'],
            $rows->map(fn (object $row): array => [OutputFormatter::escape((string) $row->agent), (int) $row->captures, (int) $row->truncated, (int) $row->redactions, (string) $row->last_at])->all(),
        );
    }

    private function skipped(int $days): void
    {
        $skips = $this->laravel->make(SkipTable::class);

        if (! $skips->exists()) {
            return;
        }

        $query = $skips->connection()->table(SkipTable::NAME)
            ->where('day', '>=', Carbon::now('UTC')->subDays($days - 1)->format('Y-m-d'))
            ->selectRaw('agent, reason, sum(skipped) as skipped')
            ->groupBy('agent', 'reason')
            ->orderBy('agent')
            ->orderByDesc('skipped');

        if (is_string($this->option('agent')) && $this->option('agent') !== '') {
            $query->where('agent', ltrim((string) $this->option('agent'), '\\'));
        }

        $rows = $query->get();

        if ($rows->isEmpty()) {
            return;
        }

        $this->newLine();
        $this->line('Picked for capture, but not saved (requests that the sampler did not pick are not counted):');
        $this->table(
            ['Agent', 'Reason', 'Requests'],
            $rows->map(fn (object $row): array => [
                OutputFormatter::escape((string) $row->agent),
                (SkipReason::tryFrom((string) $row->reason)?->describe() ?? (string) $row->reason).' ('.$row->reason.')',
                (int) $row->skipped,
            ])->all(),
        );
    }

    private function recent(int $days, int $limit): void
    {
        $query = CapturedRequest::query()
            ->select(['id', 'captured_at', 'agent', 'provider', 'model', 'input_tokens', 'output_tokens', 'tool_call_count', 'redaction_count', 'truncated', 'instructions_source'])
            ->where('captured_at', '>=', Carbon::now()->subDays($days))
            ->orderByDesc('captured_at')
            ->limit($limit);

        if (is_string($this->option('agent')) && $this->option('agent') !== '') {
            $query->where('agent', ltrim((string) $this->option('agent'), '\\'));
        }

        $captures = $query->get();

        if ($captures->isEmpty()) {
            return;
        }

        $this->newLine();
        $this->line('Most recent. Print one in full with: php artisan sunset:captures --show=ID');
        $this->table(
            ['Id', 'Captured', 'Agent', 'Model', 'Tokens in/out', 'Tools', 'Redacted', 'Truncated', 'Instructions'],
            $captures->map(fn (CapturedRequest $capture): array => [
                $capture->id,
                $capture->captured_at->format('Y-m-d H:i:s'),
                OutputFormatter::escape(class_basename($capture->agent)),
                OutputFormatter::escape($capture->provider.' / '.$capture->model),
                $capture->input_tokens.' / '.$capture->output_tokens,
                $capture->tool_call_count,
                $capture->redaction_count,
                $capture->truncated ? 'yes' : 'no',
                $capture->instructions_source,
            ])->all(),
        );
    }

    private function show(string $id): int
    {
        if (app()->isProduction() && ! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->components->error('This is a production environment. Add --force to print a capture without being asked.');

                return self::FAILURE;
            }

            if (! $this->confirm('This is a production environment. The capture holds redacted request content, and redaction does not find every personal detail. Print it?')) {
                $this->line('Nothing was printed.');

                return self::FAILURE;
            }
        }

        $capture = CapturedRequest::query()->find($id);

        if ($capture === null) {
            $this->components->error("No capture has the id {$id}.");

            return self::FAILURE;
        }

        try {
            $data = [
                'id' => $capture->id,
                'invocation_id' => $capture->invocation_id,
                'parent_invocation_id' => $capture->parent_invocation_id,
                'captured_at' => $capture->captured_at->toIso8601String(),
                'agent' => $capture->agent,
                'provider' => $capture->provider,
                'model' => $capture->model,
                'resolved_model' => $capture->resolved_model,
                'latency_ms' => $capture->latency_ms,
                'usage' => ['input_tokens' => $capture->input_tokens, 'output_tokens' => $capture->output_tokens, 'cache_read_tokens' => $capture->cache_read_tokens],
                'truncated' => $capture->truncated,
                'redaction_count' => $capture->redaction_count,
                'has_subject' => $capture->subject_hash !== null,
                'instructions_source' => $capture->instructions_source,
                'instructions' => $capture->instructions,
                'messages' => $capture->messages,
                'tools' => $capture->tools,
                'tool_calls' => $capture->tool_calls,
                'output_schema' => $capture->output_schema,
                'response' => $capture->response,
            ];
        } catch (Throwable $throwable) {
            $this->components->error('The capture could not be decrypted. The capture key or the app key may have been changed without keeping the old key. '.$throwable->getMessage());

            return self::FAILURE;
        }

        $this->output->writeln((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return self::SUCCESS;
    }

    private function whole(string $option, int $minimum): int|false
    {
        $value = $this->option($option);

        return is_string($value) && ctype_digit($value) && (int) $value >= $minimum ? (int) $value : false;
    }
}
