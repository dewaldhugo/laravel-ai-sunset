<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use DewaldHugo\Sunset\Contracts\ResolvesCaptureSubject;
use DewaldHugo\Sunset\Enums\SkipReason;
use DewaldHugo\Sunset\Support\WarnOnce;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StartingStep;
use Throwable;

/**
 * Connects laravel/ai events to capture.
 *
 * - `PromptingAgent` and `StreamingAgent` (a separate event class): the run starts. The sampler decides here.
 * - `StartingStep`: for a run that was picked, keep the messages the SDK really sent in step 0.
 * - `AgentPrompted` and `AgentStreamed` (a separate event class): the run completed. Read it, then save it.
 * - `AgentFailed`: the run failed. Forget it, and count it as skipped.
 *
 * With `capture.sample_rate` at 0 and no agent override, the start handler returns at once and
 * nothing else happens. This class never throws.
 *
 * It is a singleton, so it must not keep the scoped {@see CaptureState}. It asks the container for it each time.
 */
class CaptureListener
{
    public function __construct(
        private readonly Container $container,
        private readonly Config $config,
        private readonly Sampler $sampler,
        private readonly SnapshotBuilder $builder,
        private readonly CaptureRecorder $recorder,
        private readonly SkipRecorder $skips,
        private readonly CaptureKeys $keys,
        private readonly WarnOnce $warnings,
    ) {}

    /**
     * A run starts, or starts again on the next provider of a failover list.
     */
    public function handleStarting(PromptingAgent $event): void
    {
        $this->guard(function () use ($event): void {
            if (! $this->sampler->isEnabled()) {
                return;
            }

            $state = $this->state();
            $existing = $state->get($event->invocationId);

            if ($existing !== null) {
                // The same run on the next provider. One run gets one decision. Only the clock starts again.
                $existing->startedAt = CaptureState::now();

                return;
            }

            $decision = $this->sampler->decide($event->prompt, $state);

            if ($decision->skipped !== null) {
                $this->skips->record($event->prompt->agent::class, $decision->skipped);
            }

            $now = CaptureState::now();
            $state->begin($event->invocationId, new PendingCapture($event->prompt->agent::class, $decision->sampled, $now, $now));
        });
    }

    /**
     * A step starts. Keep the messages of step 0 for a run that was picked.
     */
    public function handleStep(StartingStep $event): void
    {
        $this->guard(function () use ($event): void {
            if ($event->stepNumber !== 0) {
                return;
            }

            $pending = $this->state()->get($event->invocationId);

            if ($pending !== null && $pending->sampled) {
                $pending->sentMessages = array_values($event->messages);
            }
        });
    }

    /**
     * A run completed. Also handles streamed runs, which fire `AgentStreamed`.
     */
    public function handleCompleted(AgentPrompted $event): void
    {
        $this->guard(function () use ($event): void {
            $pending = $this->state()->take($event->invocationId);

            if ($pending === null || ! $pending->sampled) {
                return;
            }

            if ($event->prompt->hasApprovalDecisions() || $event->response->hasPendingApprovals()) {
                $this->skips->record($pending->agent, SkipReason::PendingApproval);

                return;
            }

            if ($this->builder->hasAttachments($event, $pending->sentMessages)) {
                $this->skips->record($pending->agent, SkipReason::Attachments);

                return;
            }

            try {
                $snapshot = $this->builder->build($event, $pending, $this->subjectHash());
            } catch (Throwable $throwable) {
                $this->warnings->warn('capture-build', 'Sunset could not read a run for capture: '.$throwable->getMessage());
                $this->skips->record($pending->agent, SkipReason::CaptureError);

                return;
            }

            if ($this->config->get('sunset.capture.defer', true) === true) {
                defer(fn () => $this->recorder->persist($snapshot))->always();

                return;
            }

            $this->recorder->persist($snapshot);
        });
    }

    /**
     * A run failed for good. There is nothing to capture.
     */
    public function handleFailed(AgentFailed $event): void
    {
        $this->guard(function () use ($event): void {
            $pending = $this->state()->take($event->invocationId);

            if ($pending !== null && $pending->sampled) {
                $this->skips->record($pending->agent, SkipReason::Failed);
            }
        });
    }

    private function state(): CaptureState
    {
        return $this->container->make(CaptureState::class);
    }

    /**
     * The hash of the signed-in user, when attribution is on and there is a user.
     */
    private function subjectHash(): ?string
    {
        if ($this->config->get('sunset.capture.subject.enabled', true) !== true) {
            return null;
        }

        try {
            $class = $this->config->get('sunset.capture.subject.resolver', AuthSubjectResolver::class);
            $resolver = is_string($class) ? $this->container->make($class) : null;
            $id = $resolver instanceof ResolvesCaptureSubject ? $resolver->resolve() : null;

            return $id === null ? null : $this->keys->subjectHash($id);
        } catch (Throwable $throwable) {
            $this->warnings->warn('capture-subject', 'Sunset could not work out who a capture belongs to, so it was saved without a subject: '.$throwable->getMessage());

            return null;
        }
    }

    /**
     * @param  callable(): void  $callback
     */
    private function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $throwable) {
            $this->warnings->warn('capture-listener:'.$throwable::class, 'Sunset capture failed and was skipped: '.$throwable->getMessage());
        }
    }
}
