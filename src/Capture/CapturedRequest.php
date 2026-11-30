<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One captured, redacted request. The content columns are encrypted.
 *
 * @property string $id
 * @property string $invocation_id
 * @property string|null $parent_invocation_id
 * @property string $agent
 * @property string $provider
 * @property string $model
 * @property string|null $resolved_model
 * @property Carbon $captured_at
 * @property string|null $subject_hash
 * @property int $latency_ms
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int|null $cache_read_tokens
 * @property int $tool_call_count
 * @property bool $has_structured_output
 * @property bool $truncated
 * @property int $redaction_count
 * @property string $instructions_source "sent", "recomputed" or "none".
 * @property int $schema_version
 * @property string|null $instructions
 * @property array<int, array<string, mixed>>|null $messages
 * @property array<int, array<string, mixed>>|null $tools
 * @property array<string, mixed>|null $tool_calls
 * @property array<string, mixed>|null $output_schema
 * @property array<string, mixed>|null $response
 */
class CapturedRequest extends Model
{
    use HasUlids;

    /** The table name. */
    public const TABLE = 'sunset_captures';

    /** The version of the layout of the stored content. */
    public const SCHEMA_VERSION = 1;

    public $timestamps = false;

    protected $table = self::TABLE;

    protected $guarded = [];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'captured_at' => 'datetime',
            'latency_ms' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'tool_call_count' => 'integer',
            'has_structured_output' => 'boolean',
            'truncated' => 'boolean',
            'redaction_count' => 'integer',
            'schema_version' => 'integer',
            'instructions' => EncryptedPayload::class,
            'messages' => EncryptedPayload::class,
            'tools' => EncryptedPayload::class,
            'tool_calls' => EncryptedPayload::class,
            'output_schema' => EncryptedPayload::class,
            'response' => EncryptedPayload::class,
        ];
    }

    public function getConnectionName(): ?string
    {
        $name = config('sunset.capture.connection');

        return is_string($name) ? $name : null;
    }
}
