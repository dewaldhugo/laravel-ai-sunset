<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Capture\CaptureState;
use DewaldHugo\Sunset\Tests\Support\ConversationalAgent;
use DewaldHugo\Sunset\Tests\Support\CountingAgent;
use DewaldHugo\Sunset\Tests\Support\StructuredAgent;
use DewaldHugo\Sunset\Tests\Support\ToolAgent;
use DewaldHugo\Sunset\Tests\Support\TrackedAgent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Laravel\Ai\AiManager;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StartingStep;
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
    config()->set('sunset.catalog.litellm.fetch', false);
    config()->set('sunset.usage.enabled', false);

    $this->migrateCaptureTables();
    CountingAgent::reset();
});

/**
 * Build the pieces of a run by hand, as the SDK would produce them.
 *
 * @param  list<mixed>  $attachments
 */
function aPrompt(object $agent, string $text = 'hello', string $model = 'claude-haiku-4-5', array $attachments = [], ?string $invocationId = 'inv-1', ?string $parent = null, ?array $messages = null): AgentPrompt
{
    return new AgentPrompt(
        $agent, $text, $attachments, app(AiManager::class)->textProvider('anthropic'), $model,
        invocationId: $invocationId, parentInvocationId: $parent, messages: $messages,
    );
}

function aResponse(string $text = 'ok', ?string $reportedModel = null): AgentResponse
{
    return new AgentResponse('inv-1', $text, new TextUsage(120, 30, 40), new Meta('anthropic', $reportedModel));
}

it('captures a completed request, with the content redacted', function (): void {
    TrackedAgent::fake(['Reply to jane@example.com']);
    TrackedAgent::make()->prompt('Hello from jane@example.com', provider: 'anthropic', model: 'claude-haiku-4-5');

    $captures = $this->captures();

    expect($captures)->toHaveCount(1);

    $capture = $captures[0];

    expect($capture->agent)->toBe(TrackedAgent::class)
        ->and($capture->provider)->toBe('anthropic')
        ->and($capture->model)->toBe('claude-haiku-4-5')
        ->and($capture->captured_at->format('Y-m-d H:i:s'))->toBe('2026-11-28 12:00:00')
        ->and($capture->instructions)->toBe('You are a test agent.')
        ->and($capture->instructions_source)->toBe('recomputed')
        ->and($capture->messages)->toBe([['role' => 'user', 'content' => 'Hello from [EMAIL_1]']])
        ->and($capture->response['text'])->toBe('Reply to [EMAIL_1]')
        ->and($capture->redaction_count)->toBe(2)
        ->and($capture->truncated)->toBeFalse()
        ->and($capture->tool_call_count)->toBe(0)
        ->and($capture->schema_version)->toBe(1);
});

it('captures nothing while the sample rate is 0, and does no extra work', function (): void {
    config()->set('sunset.capture.sample_rate', 0);

    CountingAgent::make();
    CountingAgent::fake(['ok']);
    CountingAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');

    expect($this->rawCaptures())->toBe([])
        ->and($this->skipCounts())->toBe([])
        ->and(CountingAgent::$instructionCalls)->toBe(1)   // only the SDK asked
        ->and(app(CaptureState::class)->count())->toBe(0);
});

it('asks for the instructions a second time only for a request that is captured', function (): void {
    CountingAgent::fake(['ok']);
    CountingAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');

    $capture = $this->captures()[0];

    expect(CountingAgent::$instructionCalls)->toBe(2)
        ->and($capture->instructions)->toBe('Instructions for call number 2.')
        ->and($capture->instructions_source)->toBe('recomputed');
});

it('says that anonymous instructions are the ones that were sent, because they are a plain property', function (): void {
    AnonymousAgent::fake(['ok']);
    (new AnonymousAgent('Be brief with ann@example.com.', [], []))->prompt('hi', provider: 'anthropic', model: 'claude-haiku-4-5');

    $capture = $this->captures()[0];

    expect($capture->instructions)->toBe('Be brief with [EMAIL_1].')->and($capture->instructions_source)->toBe('sent');
});

it('saves the capture without instructions, and says so, when asking again fails', function (): void {
    CountingAgent::$failAfterFirstCall = true;
    CountingAgent::fake(['ok']);
    CountingAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');

    $capture = $this->captures()[0];

    expect($capture->instructions)->toBeNull()->and($capture->instructions_source)->toBe('none')->and($capture->messages)->not->toBeNull();
});

it('uses the messages the SDK really sent, including history given to the call', function (): void {
    TrackedAgent::fake(['ok']);
    TrackedAgent::make()
        ->withMessages([new UserMessage('first question'), new AssistantMessage('first answer')])
        ->prompt('second question', provider: 'anthropic', model: 'claude-haiku-4-5');

    expect($this->captures()[0]->messages)->toBe([
        ['role' => 'user', 'content' => 'first question'],
        ['role' => 'assistant', 'content' => 'first answer'],
        ['role' => 'user', 'content' => 'second question'],
    ]);
});

it('uses the history of a conversational agent', function (): void {
    ConversationalAgent::fake(['ok']);
    ConversationalAgent::make()->prompt('and now?', provider: 'anthropic', model: 'claude-haiku-4-5');

    expect($this->captures()[0]->messages)->toBe([
        ['role' => 'user', 'content' => 'Earlier question from [EMAIL_1]'],
        ['role' => 'assistant', 'content' => 'Earlier answer'],
        ['role' => 'user', 'content' => 'and now?'],
    ]);
});

it('builds the messages itself when the SDK did not report step 0', function (): void {
    $agent = new ConversationalAgent;
    $prompt = aPrompt($agent, 'and now?');

    event(new PromptingAgent('inv-1', $prompt));
    event(new AgentPrompted('inv-1', $prompt, aResponse()));

    expect($this->captures()[0]->messages)->toBe([
        ['role' => 'user', 'content' => 'Earlier question from [EMAIL_1]'],
        ['role' => 'assistant', 'content' => 'Earlier answer'],
        ['role' => 'user', 'content' => 'and now?'],
    ]);
});

it('uses the messages of step 0, not of a later step', function (): void {
    $agent = new TrackedAgent;
    $prompt = aPrompt($agent, 'question');
    $provider = app(AiManager::class)->textProvider('anthropic');

    event(new PromptingAgent('inv-1', $prompt));
    event(new StartingStep('inv-1', 0, $agent, $provider, 'claude-haiku-4-5', false, [new UserMessage('step zero message')], null));
    event(new StartingStep('inv-1', 1, $agent, $provider, 'claude-haiku-4-5', true, [new UserMessage('step one message')], null));
    event(new AgentPrompted('inv-1', $prompt, aResponse()));

    expect($this->captures()[0]->messages)->toBe([['role' => 'user', 'content' => 'step zero message']]);
});

it('stores the model the provider reported when it differs, and the token usage', function (): void {
    $agent = new TrackedAgent;
    $prompt = aPrompt($agent);

    event(new PromptingAgent('inv-1', $prompt));
    event(new AgentPrompted('inv-1', $prompt, aResponse('ok', 'claude-haiku-4-5-20251001')));

    $capture = $this->captures()[0];

    expect($capture->resolved_model)->toBe('claude-haiku-4-5-20251001')
        ->and($capture->input_tokens)->toBe(120)
        ->and($capture->output_tokens)->toBe(30)
        ->and($capture->cache_read_tokens)->toBe(40);
});

it('measures how long the run took, from its start to its end', function (): void {
    $agent = new TrackedAgent;
    $prompt = aPrompt($agent);

    event(new PromptingAgent('inv-1', $prompt));

    Carbon::setTestNow('2026-11-28 12:00:01.500');

    event(new AgentPrompted('inv-1', $prompt, aResponse()));

    expect($this->captures()[0]->latency_ms)->toBe(1500);
});

it('measures only the last attempt when a failover list starts the run again, and makes one decision', function (): void {
    $agent = new TrackedAgent;
    $prompt = aPrompt($agent);

    event(new PromptingAgent('inv-1', $prompt));
    Carbon::setTestNow('2026-11-28 12:00:05');
    event(new PromptingAgent('inv-1', $prompt));   // the next provider
    expect(app(CaptureState::class)->count())->toBe(1);

    Carbon::setTestNow('2026-11-28 12:00:05.250');
    event(new AgentPrompted('inv-1', $prompt, aResponse()));

    $captures = $this->captures();

    expect($captures)->toHaveCount(1)->and($captures[0]->latency_ms)->toBe(250);
});

it('captures a streamed run', function (): void {
    TrackedAgent::fake(['streamed text for amy@example.com']);

    foreach (TrackedAgent::make()->stream('hello', provider: 'anthropic', model: 'claude-haiku-4-5') as $chunk) {
        // Read the whole stream. The completed event fires at its end.
    }

    $capture = $this->captures()[0];

    expect($capture->response['text'])->toBe('streamed text for [EMAIL_1]')->and($capture->messages)->toBe([['role' => 'user', 'content' => 'hello']]);
});

it('records the parent run of an agent that was called as a tool', function (): void {
    $agent = new TrackedAgent;
    $prompt = aPrompt($agent, 'sub task', invocationId: 'child-1', parent: 'parent-9');

    event(new PromptingAgent('child-1', $prompt));
    event(new AgentPrompted('child-1', $prompt, aResponse()));

    $capture = $this->captures()[0];

    expect($capture->invocation_id)->toBe('child-1')->and($capture->parent_invocation_id)->toBe('parent-9');
});

it('captures the tool definitions, without running a tool', function (): void {
    ToolAgent::fake(['ok']);
    ToolAgent::make()->prompt('weather?', provider: 'anthropic', model: 'claude-haiku-4-5');

    $tools = $this->captures()[0]->tools;

    expect($tools)->toHaveCount(1)
        ->and($tools[0]['type'])->toBe('function')
        ->and($tools[0]['name'])->toBe('WeatherTool')
        ->and($tools[0]['description'])->toBe('Get the weather for a city. Example contact: [EMAIL_1]')
        ->and($tools[0]['schema']['properties'])->toHaveKeys(['city', 'units'])
        ->and($tools[0]['schema']['properties']['city']['type'])->toBe('string')
        ->and($tools[0]['schema']['required'])->toBe(['city']);
});

it('captures tool calls with their arguments and real results, redacted', function (): void {
    $agent = new ToolAgent;
    $prompt = aPrompt($agent, 'weather in Cape Town?');

    $call = new ToolCall('call-1', 'WeatherTool', ['city' => 'Cape Town', 'notify' => 'me@example.com'], 'res-1');
    $result = new ToolResult('call-1', 'WeatherTool', ['city' => 'Cape Town'], '{"temp":24,"owner":"me@example.com","token":"abc"}', 'res-1');

    $response = aResponse('It is 24 degrees.');
    $response->withMessages(new Collection([
        new AssistantMessage('', new Collection([$call])),
        new ToolResultMessage(new Collection([$result])),
    ]));

    event(new PromptingAgent('inv-1', $prompt));
    event(new AgentPrompted('inv-1', $prompt, $response));

    $capture = $this->captures()[0];
    $calls = $capture->tool_calls;

    expect($capture->tool_call_count)->toBe(1)
        ->and($calls['calls'][0])->toBe(['id' => 'call-1', 'name' => 'WeatherTool', 'arguments' => ['city' => 'Cape Town', 'notify' => '[EMAIL_2]'], 'result_id' => 'res-1'])
        // The tool's own description holds weather@example.com, which was redacted first. me@example.com is the second address,
        // and it has the same placeholder in the call and in the result.
        ->and(json_decode($calls['results'][0]['result'], true))->toBe(['temp' => 24, 'owner' => '[EMAIL_2]', 'token' => '[REDACTED]'])
        ->and($calls['results'][0]['failed'])->toBeFalse();
});

it('captures a failed or denied tool result as it happened', function (): void {
    $agent = new ToolAgent;
    $prompt = aPrompt($agent);

    $response = aResponse();
    $response->withToolCallsAndResults(
        new Collection([new ToolCall('c', 'WeatherTool', [])]),
        new Collection([new ToolResult('c', 'WeatherTool', [], 'The service is down', failed: true), new ToolResult('d', 'WeatherTool', [], 'No', denied: true)]),
    );

    event(new PromptingAgent('inv-1', $prompt));
    event(new AgentPrompted('inv-1', $prompt, $response));

    $results = $this->captures()[0]->tool_calls['results'];

    expect($results[0])->toMatchArray(['failed' => true, 'denied' => false])->and($results[1])->toMatchArray(['failed' => false, 'denied' => true]);
});

it('captures the output schema and the structured response', function (): void {
    StructuredAgent::fake();
    StructuredAgent::make()->prompt('Invoice from billing@corp.com', provider: 'anthropic', model: 'claude-haiku-4-5');

    $capture = $this->captures()[0];

    expect($capture->has_structured_output)->toBeTrue()
        ->and($capture->output_schema['properties'])->toHaveKeys(['invoice_number', 'total'])
        ->and($capture->output_schema['properties']['total']['type'])->toBe('number')
        ->and($capture->response['structured'])->toHaveKeys(['invoice_number', 'total'])
        ->and($capture->messages[0]['content'])->toBe('Invoice from [EMAIL_1]');
});

it('has no schema and no structured response for a plain agent', function (): void {
    TrackedAgent::fake(['ok']);
    TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');

    $capture = $this->captures()[0];

    expect($capture->has_structured_output)->toBeFalse()->and($capture->output_schema)->toBeNull()->and($capture->response['structured'])->toBeNull()->and($capture->tools)->toBe([]);
});

it('stores reasoning, raw provider data and provider reasoning blocks nowhere', function (): void {
    $agent = new TrackedAgent;
    $prompt = aPrompt($agent);

    $response = aResponse('final answer');
    $response->withReasoning('SECRET-REASONING about jane@example.com');
    $call = new ToolCall('c1', 'WeatherTool', [], reasoningEncryptedContent: 'ENCRYPTED-REASONING-BLOB', thoughtSignature: 'SIG-123');
    $response->withToolCallsAndResults(new Collection([$call]), new Collection);

    event(new PromptingAgent('inv-1', $prompt));
    event(new AgentPrompted('inv-1', $prompt, $response));

    $stored = json_encode($this->captures()[0]->only(['instructions', 'messages', 'tools', 'tool_calls', 'output_schema', 'response']));

    expect($stored)->not->toContain('SECRET-REASONING')->not->toContain('ENCRYPTED-REASONING-BLOB')->not->toContain('SIG-123');
});

it('does not capture a run that was never started, and does not fail', function (): void {
    $agent = new TrackedAgent;

    event(new AgentPrompted('never-started', aPrompt($agent, invocationId: 'never-started'), aResponse()));

    expect($this->rawCaptures())->toBe([]);
});

it('keeps the capture of a nested run apart from the run that called it', function (): void {
    TrackedAgent::fake(['ok']);
    TrackedAgent::make()->prompt('one', provider: 'anthropic', model: 'claude-haiku-4-5');
    TrackedAgent::make()->prompt('two', provider: 'anthropic', model: 'claude-haiku-4-5');

    $captures = $this->captures();

    expect($captures)->toHaveCount(2)->and($captures[0]->invocation_id)->not->toBe($captures[1]->invocation_id)->and(app(CaptureState::class)->count())->toBe(0);
});
