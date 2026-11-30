<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use Carbon\CarbonImmutable;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Laravel\Ai\Tools\AgentTool;
use Laravel\Ai\Tools\ToolNameResolver;
use Throwable;

/**
 * Reads a finished run from the SDK's `AgentPrompted` event.
 *
 * What is NOT available from the SDK, and what is done about it:
 *
 * - The instructions that were sent. The SDK passes them to the provider and keeps no copy where an
 *   outside listener can read them. For `AnonymousAgent` they are a plain property, so they are exactly what was
 *   sent (`sent`). For every other agent, `instructions()` is called a second time (`recomputed`). If it
 *   depends on state that has changed, the stored text can differ from what was sent. Replay warns about this.
 * - The tool list. Like the instructions, it is read again from the agent (`tools()`), unless the run
 *   was started with a tool override.
 * - The messages that were sent in the first step ARE available (`StartingStep`), and are used when they were seen.
 */
class SnapshotBuilder
{
    /**
     * Whether the run has attachments. Their content is never stored.
     *
     * @param  list<Message>|null  $sent  The messages the SDK reported for step 0.
     */
    public function hasAttachments(AgentPrompted $event, ?array $sent): bool
    {
        if ($event->prompt->attachments->isNotEmpty()) {
            return true;
        }

        foreach ($this->inputMessages($event, $sent) as $message) {
            if ($message instanceof UserMessage && $message->attachments->isNotEmpty()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read the run. The messages come from `$pending->sentMessages` when the SDK reported them.
     */
    public function build(AgentPrompted $event, PendingCapture $pending, ?string $subjectHash): CaptureSnapshot
    {
        $prompt = $event->prompt;
        $response = $event->response;
        $agent = $prompt->agent;

        [$instructions, $instructionsSource] = $this->instructions($agent);

        $calls = $response->toolCalls->map(fn (ToolCall $call): array => $this->call($call))->values()->all();
        $results = $response->toolResults->map(fn (ToolResult $result): array => $this->result($result))->values()->all();

        $output = $agent instanceof HasStructuredOutput ? $this->schemaOf($agent->schema(new JsonSchemaTypeFactory)) : null;

        return new CaptureSnapshot(
            invocationId: $event->invocationId,
            parentInvocationId: $prompt->parentInvocationId,
            agent: $agent::class,
            provider: $prompt->provider->name(),
            model: $prompt->model,
            resolvedModel: $response->meta->model,
            capturedAt: CarbonImmutable::now(),
            latencyMs: max(0, (int) round((CaptureState::now() - $pending->startedAt) * 1000)),
            inputTokens: $response->usage->inputTokens,
            outputTokens: $response->usage->outputTokens,
            cacheReadTokens: $response->usage->cacheReadInputTokens,
            subjectHash: $subjectHash,
            instructionsSource: $instructionsSource,
            toolCallCount: count($calls),
            hasStructuredOutput: $output !== null,
            content: [
                'instructions' => $instructions,
                'messages' => array_map(fn (Message $message): array => $this->message($message), $this->inputMessages($event, $pending->sentMessages)),
                'tools' => $this->tools($event),
                'tool_calls' => ['calls' => $calls, 'results' => $results],
                'output_schema' => $output,
                'response' => [
                    'text' => $response->text,
                    'structured' => $response instanceof StructuredAgentResponse ? $response->structured : null,
                ],
            ],
        );
    }

    /**
     * @return array{0: string|null, 1: 'sent'|'recomputed'|'none'}
     */
    private function instructions(Agent $agent): array
    {
        try {
            $text = (string) $agent->instructions();
        } catch (Throwable) {
            return [null, 'none'];
        }

        return [$text, $agent instanceof AnonymousAgent ? 'sent' : 'recomputed'];
    }

    /**
     * The messages that went into the run: the history and the prompt.
     *
     * @param  list<Message>|null  $sent
     * @return list<Message>
     */
    private function inputMessages(AgentPrompted $event, ?array $sent): array
    {
        if ($sent !== null) {
            return $sent;
        }

        $prompt = $event->prompt;
        $messages = [...($prompt->messages ?? [])];

        if ($prompt->agent instanceof Conversational) {
            foreach ($prompt->agent->messages() as $message) {
                $messages[] = Message::tryFrom($message);
            }
        }

        if (! $prompt->hasApprovalDecisions()) {
            $messages[] = new UserMessage($prompt->prompt, $prompt->attachments->all());
        }

        return $messages;
    }

    /**
     * @return array<string, mixed>
     */
    private function message(Message $message): array
    {
        $row = ['role' => $message->role->value, 'content' => $message->content];

        if ($message instanceof AssistantMessage && $message->toolCalls->isNotEmpty()) {
            $row['tool_calls'] = $message->toolCalls->map(fn (ToolCall $call): array => $this->call($call))->values()->all();
        }

        if ($message instanceof ToolResultMessage) {
            $row['tool_results'] = $message->toolResults->map(fn (ToolResult $result): array => $this->result($result))->values()->all();
        }

        return $row;
    }

    /**
     * A tool call, without the provider's reasoning data.
     *
     * @return array<string, mixed>
     */
    private function call(ToolCall $call): array
    {
        return ['id' => $call->id, 'name' => $call->name, 'arguments' => $call->arguments, 'result_id' => $call->resultId];
    }

    /**
     * @return array<string, mixed>
     */
    private function result(ToolResult $result): array
    {
        return [
            'id' => $result->id,
            'name' => $result->name,
            'arguments' => $result->arguments,
            'result' => $result->result,
            'result_id' => $result->resultId,
            'denied' => $result->denied,
            'failed' => $result->failed,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tools(AgentPrompted $event): array
    {
        $agent = $event->prompt->agent;

        try {
            $tools = $event->prompt->tools ?? ($agent instanceof HasTools ? [...$agent->tools()] : []);
        } catch (Throwable) {
            return [];
        }

        $definitions = [];

        foreach ($tools as $tool) {
            if ($tool instanceof Agent) {
                $tool = new AgentTool($tool);
            }

            $definitions[] = $tool instanceof Tool
                ? $this->definition($tool)
                : ['type' => 'provider', 'name' => class_basename($tool)];
        }

        return $definitions;
    }

    /**
     * @return array<string, mixed>
     */
    private function definition(Tool $tool): array
    {
        try {
            $schema = $this->schemaOf($tool->schema(new JsonSchemaTypeFactory));
        } catch (Throwable) {
            $schema = null;
        }

        try {
            $description = (string) $tool->description();
        } catch (Throwable) {
            $description = '';
        }

        return [
            'type' => 'function',
            'name' => ToolNameResolver::resolve($tool),
            'description' => $description,
            'schema' => $schema,
        ];
    }

    /**
     * The JSON schema of a set of properties, the way the SDK sends it to providers.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private function schemaOf(array $properties): array
    {
        return $properties === [] ? ['type' => 'object', 'properties' => []] : (new ObjectSchema($properties))->toSchema();
    }
}
