<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Enums;

/**
 * Why a request that was picked for capture was not saved.
 *
 * Requests that the sampler did not pick are not counted, because that is almost every request.
 */
enum SkipReason: string
{
    /** The agent already reached `max_per_agent_per_day` today. */
    case DailyCap = 'daily_cap';

    /** The request had attachments. Their content is never stored, so the request could not be replayed faithfully. */
    case Attachments = 'attachments';

    /** The run stopped to wait for tool approval. */
    case PendingApproval = 'pending_approval';

    /** The run failed, so there is no response to capture. */
    case Failed = 'failed';

    /** The agent has `#[WithoutCapture]`, or the code ran inside `Sunset::withoutCapture()`. */
    case OptedOut = 'opted_out';

    /** The cache store cannot count atomically across processes, so the daily cap cannot be kept. Nothing is captured. */
    case StoreNotAtomic = 'store_not_atomic';

    /** Something went wrong while building or saving the capture. */
    case CaptureError = 'capture_error';

    /**
     * A short sentence for reports.
     */
    public function describe(): string
    {
        return match ($this) {
            self::DailyCap => 'daily cap reached',
            self::Attachments => 'request had attachments',
            self::PendingApproval => 'waiting for tool approval',
            self::Failed => 'run failed',
            self::OptedOut => 'agent opted out',
            self::StoreNotAtomic => 'cache store cannot count atomically',
            self::CaptureError => 'capture failed with an error',
        };
    }
}
