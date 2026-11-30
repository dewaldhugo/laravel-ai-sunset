<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use DewaldHugo\Sunset\Enums\SkipReason;
use DewaldHugo\Sunset\Support\CounterRow;
use DewaldHugo\Sunset\Support\WarnOnce;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Counts requests that were picked for capture and then not saved, per day, agent and reason.
 *
 * It holds no request content. It never throws.
 */
class SkipRecorder
{
    public function __construct(
        private readonly SkipTable $table,
        private readonly Config $config,
        private readonly WarnOnce $warnings,
    ) {}

    /**
     * Count one skipped request. The write waits until the response is sent, unless `capture.defer` is false.
     */
    public function record(string $agent, SkipReason $reason): void
    {
        $day = Carbon::now('UTC')->format('Y-m-d');
        $agent = Str::limit($agent, 255, '');

        if ($this->config->get('sunset.capture.defer', true) === true) {
            defer(fn () => $this->write($day, $agent, $reason))->always();

            return;
        }

        $this->write($day, $agent, $reason);
    }

    private function write(string $day, string $agent, SkipReason $reason): void
    {
        try {
            if (! $this->table->exists()) {
                return;
            }

            $hash = sha1(implode("\0", [$day, $agent, $reason->value]));
            $now = Carbon::now();

            CounterRow::add($this->table->connection(), SkipTable::NAME, $hash, ['skipped' => 1], [
                'key_hash' => $hash,
                'day' => $day,
                'agent' => $agent,
                'reason' => $reason->value,
                'skipped' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Throwable $throwable) {
            $this->warnings->warn('skip-write', 'Sunset could not count a skipped capture: '.$throwable->getMessage());
        }
    }
}
