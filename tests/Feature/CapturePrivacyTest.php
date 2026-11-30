<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Capture\CapturedRequest;
use DewaldHugo\Sunset\Capture\Truncator;
use DewaldHugo\Sunset\Tests\Support\ToolAgent;
use DewaldHugo\Sunset\Tests\Support\WeatherTool;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\AiManager;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;

pest()->group('database');

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00');
    config()->set('sunset.usage.enabled', false);

    $this->migrateCaptureTables();
});

/**
 * Values that must never reach the database as they are written.
 *
 * @return array<string, string>
 */
function sensitiveValues(): array
{
    return [
        'email' => 'jane.doe@example.com',
        'card' => '4111 1111 1111 1111',
        'card, compact' => '4111111111111111',
        'iban' => 'GB82 WEST 1234 5698 7654 32',
        'south african id' => '8001015009087',
        'phone' => '+27 82 123 4567',
        'phone, local' => '082 123 4567',
        'api key' => 'sk-ant-api03-abcdefghijklmnopqrstuvwxyz0123456789',
        'aws key' => 'AKIAIOSFODNN7EXAMPLE',
        'password' => 'hunter2-is-the-password',
        'bearer token' => 'abcdefghijklmnop1234567890',
    ];
}

/**
 * A capture that holds a sensitive value in every place the capture stores something.
 */
function captureWithSecrets(): void
{
    $v = sensitiveValues();

    $agent = new AnonymousAgent("Support desk for {$v['email']}. Internal key: {$v['api key']}", [], [new ToolAgentTool]);
    $prompt = new AgentPrompt(
        $agent,
        "My card is {$v['card']} and my id is {$v['south african id']}. Pay {$v['iban']}.",
        [],
        app(AiManager::class)->textProvider('anthropic'),
        'claude-haiku-4-5',
        invocationId: 'inv-1',
        messages: [new UserMessage("Earlier I said call {$v['phone']} or {$v['phone, local']}")],
    );

    $call = new ToolCall('call-1', 'lookup', ['email' => $v['email'], 'password' => $v['password'], 'aws' => $v['aws key']], 'res-1');
    $result = new ToolResult('call-1', 'lookup', ['email' => $v['email']], json_encode(['card' => $v['card, compact'], 'auth' => "Bearer {$v['bearer token']}", 'user' => ['email' => $v['email']]]), 'res-1');

    $response = new AgentResponse('inv-1', "Done. A receipt went to {$v['email']}.", new TextUsage(10, 5), new Meta('anthropic'));
    $response->withMessages(new Collection([new AssistantMessage('', new Collection([$call])), new ToolResultMessage(new Collection([$result]))]));

    event(new PromptingAgent('inv-1', $prompt));
    event(new AgentPrompted('inv-1', $prompt, $response));
}

class ToolAgentTool extends WeatherTool {}

it('never sends a sensitive value to the database', function (): void {
    $statements = [];

    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql.' '.json_encode($query->bindings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    });

    captureWithSecrets();

    $sent = implode("\n", $statements);

    // Databases quote names differently: "name" on SQLite and Postgres, `name` on MySQL.
    expect($this->rawCaptures())->toHaveCount(1)->and($sent)->toMatch('/insert into [`"\[]?sunset_captures[`"\]]? /i');

    foreach (sensitiveValues() as $kind => $value) {
        expect($sent)->not->toContain($value, "The {$kind} was sent to the database.");
    }
});

it('never stores a sensitive value, in any column of the table', function (): void {
    captureWithSecrets();

    $stored = json_encode($this->rawCaptures(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    foreach (sensitiveValues() as $kind => $value) {
        expect($stored)->not->toContain($value, "The {$kind} is in the table.");
    }
});

it('stores the content as ciphertext, and it decrypts to redacted content only', function (): void {
    captureWithSecrets();

    $row = $this->rawCaptures()[0];

    foreach (['instructions', 'messages', 'tools', 'tool_calls', 'output_schema', 'response'] as $column) {
        if ($row[$column] === null) {
            continue;
        }

        // Laravel's payload: base64 of JSON with iv, value, mac and tag.
        $payload = json_decode((string) base64_decode((string) $row[$column], true), true);

        expect($payload)->toHaveKeys(['iv', 'value', 'mac'], "{$column} is not an encrypted payload")
            ->and($row[$column])->not->toContain('[EMAIL_')->not->toContain('Support desk')->not->toContain('"role"');

        $plain = Crypt::decryptString($row[$column]);

        foreach (sensitiveValues() as $kind => $value) {
            expect($plain)->not->toContain($value, "The {$kind} is in {$column} after decrypting.");
        }
    }

    expect(Crypt::decryptString($row['instructions']))->toContain('[EMAIL_1]')->toContain('[SECRET_1]');
});

it('writes different ciphertext for the same content each time', function (): void {
    captureWithSecrets();
    $this->app->forgetScopedInstances();
    captureWithSecrets();

    $rows = $this->rawCaptures();

    expect($rows)->toHaveCount(2)->and($rows[0]['response'])->not->toBe($rows[1]['response'])
        ->and(Crypt::decryptString($rows[0]['response']))->toBe(Crypt::decryptString($rows[1]['response']));
});

it('keeps the metadata columns in plain text, and holds no content in them', function (): void {
    captureWithSecrets();

    $row = $this->rawCaptures()[0];

    expect($row)->toMatchArray(['agent' => AnonymousAgent::class, 'provider' => 'anthropic', 'model' => 'claude-haiku-4-5', 'input_tokens' => 10, 'output_tokens' => 5])
        ->and(array_keys($row))->toBe([
            'id', 'invocation_id', 'parent_invocation_id', 'agent', 'provider', 'model', 'resolved_model', 'captured_at', 'subject_hash',
            'latency_ms', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'tool_call_count', 'has_structured_output', 'truncated',
            'redaction_count', 'instructions_source', 'schema_version', 'instructions', 'messages', 'tools', 'tool_calls', 'output_schema', 'response',
        ]);
});

it('counts the values it replaced', function (): void {
    captureWithSecrets();

    expect($this->captures()[0]->redaction_count)->toBeGreaterThanOrEqual(count(sensitiveValues()));
});

it('has the redacted values at every place, with the same placeholder for the same value', function (): void {
    captureWithSecrets();

    $capture = $this->captures()[0];
    $everything = json_encode([$capture->instructions, $capture->messages, $capture->tools, $capture->tool_calls, $capture->response]);

    // The address appears in the instructions, the tool call, the tool result and the response. It is one placeholder everywhere.
    expect(substr_count($everything, '[EMAIL_1]'))->toBeGreaterThanOrEqual(4)->and($everything)->not->toContain('[EMAIL_3]');
});

describe('through the size limit', function (): void {
    /**
     * A run whose text is the given text, saved with a 1 kilobyte limit.
     */
    function captureText(string $instructions, string $response = 'ok', array $history = []): void
    {
        config()->set('sunset.capture.max_field_kb', 1);

        $agent = new AnonymousAgent($instructions, [], []);
        $prompt = new AgentPrompt($agent, 'hello', [], app(AiManager::class)->textProvider('anthropic'), 'claude-haiku-4-5', invocationId: 'inv-1', messages: $history ?: null);

        event(new PromptingAgent('inv-1', $prompt));
        event(new AgentPrompted('inv-1', $prompt, new AgentResponse('inv-1', $response, new TextUsage, new Meta('anthropic'))));
    }

    /**
     * Where a text is cut: the limit, less the marker and a space.
     */
    function cutAt(): int
    {
        return 1024 - strlen(Truncator::MARKER) - 1;
    }

    it('does not store half a card number that sits across the limit', function (): void {
        $text = str_repeat('x', cutAt() - 11).' 4111 1111 1111 1111 and then more words '.str_repeat('padding ', 60);

        captureText($text);

        $capture = $this->captures()[0];

        expect($capture->truncated)->toBeTrue()
            ->and(strlen($capture->instructions))->toBeLessThanOrEqual(1024)
            ->and($capture->instructions)->not->toContain('4111')->not->toContain('1111')->toEndWith(Truncator::MARKER);
    });

    it('does not store half an email address that sits across the limit', function (): void {
        $text = str_repeat('y', cutAt() - 12).' jane.doe@example.com wrote back '.str_repeat('padding ', 60);

        captureText('Be nice.', response: $text);

        $capture = $this->captures()[0];

        expect($capture->truncated)->toBeTrue()
            ->and($capture->response['text'])->not->toContain('jane')->not->toContain('doe')->not->toContain('@')->not->toContain('example')->toEndWith(Truncator::MARKER);
    });

    it('does the same for the messages, which are a list', function (): void {
        $history = [new UserMessage(str_repeat('earlier 4111 1111 1111 1111 mail jane.doe@example.com ', 80))];

        captureText('Be nice.', history: $history);

        $stored = json_encode($this->captures()[0]->messages);

        expect($this->captures()[0]->truncated)->toBeTrue()->and($stored)->not->toContain('4111')->not->toContain('jane')->not->toContain('example.com');
    });

    it('marks a capture that was not cut as not truncated', function (): void {
        captureText('Short instructions.');

        expect($this->captures()[0]->truncated)->toBeFalse();
    });

    it('applies the limit to each field on its own', function (): void {
        captureText(str_repeat('i', 5000), response: 'short reply');

        $capture = $this->captures()[0];

        expect(strlen($capture->instructions))->toBeLessThanOrEqual(1024)->and($capture->response['text'])->toBe('short reply');
    });

    it('turns a long secret into a short placeholder before it can be cut in half', function (): void {
        captureText(str_repeat('k', cutAt() - 20).' sk-ant-api03-abcdefghijklmnopqrstuvwxyz0123456789 '.str_repeat('padding ', 60));

        expect($this->captures()[0]->instructions)->not->toContain('sk-ant')->not->toContain('abcdefgh');
    });

    it('reads the limit from the config in kilobytes', function (): void {
        config()->set('sunset.capture.max_field_kb', 4);

        $agent = new AnonymousAgent(str_repeat('z', 3000), [], []);
        $prompt = new AgentPrompt($agent, 'hello', [], app(AiManager::class)->textProvider('anthropic'), 'claude-haiku-4-5', invocationId: 'inv-1');

        event(new PromptingAgent('inv-1', $prompt));
        event(new AgentPrompted('inv-1', $prompt, new AgentResponse('inv-1', 'ok', new TextUsage, new Meta('anthropic'))));

        expect(strlen($this->captures()[0]->instructions))->toBe(3000)->and($this->captures()[0]->truncated)->toBeFalse();
    });
});

it('can be read back only with the key that wrote it', function (): void {
    captureWithSecrets();

    $row = $this->rawCaptures()[0];

    expect(fn () => Crypt::decryptString(substr($row['response'], 0, -4).'AAAA'))->toThrow(DecryptException::class)
        ->and(CapturedRequest::query()->first()->response['text'])->toContain('[EMAIL_1]');
});

it('uses the tools of the agent only to read their definitions, and never runs one', function (): void {
    ToolAgent::fake(['ok']);
    ToolAgent::make()->prompt('weather?', provider: 'anthropic', model: 'claude-haiku-4-5');

    // WeatherTool::handle() throws if it is ever called.
    expect($this->captures())->toHaveCount(1);
});
