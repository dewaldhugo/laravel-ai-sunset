<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Usage\ModelNotFoundClassifier;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\RateLimitedException;

/**
 * A request exception as the HTTP client throws it, with a faked provider answer.
 *
 * @param  array<string, mixed>|string  $body
 */
function providerError(int $status, array|string $body): RequestException
{
    $content = is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body;

    return new RequestException(new Response(new PsrResponse($status, ['Content-Type' => is_array($body) ? 'application/json' : 'text/html'], $content)));
}

dataset('model not found errors', [
    'OpenAI, HTTP 404 with model_not_found' => [fn () => providerError(404, ['error' => ['message' => 'The model `gpt-3.5-turbo-0301` does not exist.', 'type' => 'invalid_request_error', 'code' => 'model_not_found']])],
    'Anthropic, HTTP 404 not_found_error' => [fn () => providerError(404, ['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => 'model: claude-2.0']])],
    'Gemini, HTTP 404 NOT_FOUND' => [fn () => providerError(404, ['error' => ['code' => 404, 'message' => 'models/gemini-1.0-pro is not found for API version v1beta', 'status' => 'NOT_FOUND']])],
    'Ollama, HTTP 404 with a plain error string' => [fn () => providerError(404, ['error' => "model 'llama1' not found"])],
    'OpenRouter, HTTP 404' => [fn () => providerError(404, ['error' => ['message' => 'No endpoints found for x/y.', 'code' => 404]])],
    'Azure, DeploymentNotFound' => [fn () => providerError(404, ['error' => ['code' => 'DeploymentNotFound', 'message' => 'The API deployment for this resource does not exist.']])],
    'Groq, model_decommissioned with HTTP 400' => [fn () => providerError(400, ['error' => ['message' => 'The model has been decommissioned.', 'type' => 'invalid_request_error', 'code' => 'model_decommissioned']])],
    'Mistral, invalid_model at the top level, HTTP 400' => [fn () => providerError(400, ['object' => 'error', 'message' => 'Invalid model: x', 'type' => 'invalid_model', 'code' => 1500])],
    'the code in upper case' => [fn () => providerError(400, ['error' => ['code' => 'MODEL_NOT_FOUND']])],
    'wrapped inside another exception' => [fn () => new AiException('The provider failed.', previous: providerError(404, ['error' => ['code' => 'model_not_found']]))],
    'wrapped two levels deep' => [fn () => new RuntimeException('outer', 0, new AiException('inner', previous: providerError(404, ['error' => ['code' => 'model_not_found']])))],
    'AWS ResourceNotFoundException' => [fn () => new class('Could not find the model') extends Exception
    {
        public function getAwsErrorCode(): string
        {
            return 'ResourceNotFoundException';
        }
    }],
    'AWS error wrapped by the SDK' => [fn () => new AiException('AWS Bedrock error', previous: new class('x') extends Exception
    {
        public function getAwsErrorCode(): string
        {
            return 'ResourceNotFoundException';
        }
    })],
]);

dataset('other errors', [
    'a plain 404 page with no JSON' => [fn () => providerError(404, '<html><body>Not Found</body></html>')],
    'a 404 with an empty body' => [fn () => providerError(404, '')],
    'a 404 JSON answer from a proxy, with no error entry' => [fn () => providerError(404, ['message' => 'Not Found'])],
    'a 404 with an empty JSON object' => [fn () => providerError(404, [])],
    'rate limit' => [fn () => providerError(429, ['error' => ['code' => 'rate_limit_exceeded']])],
    'bad API key' => [fn () => providerError(401, ['error' => ['code' => 'invalid_api_key']])],
    'server error' => [fn () => providerError(500, ['error' => ['code' => 'server_error', 'message' => 'The model is overloaded.']])],
    'a 400 that only mentions the model in words' => [fn () => providerError(400, ['error' => ['message' => 'Model Not Exist', 'type' => 'invalid_request_error']])],
    'a 400 for a bad parameter' => [fn () => providerError(400, ['error' => ['code' => 'invalid_value', 'message' => 'model param is wrong']])],
    'a model_not_found code that is not a string' => [fn () => providerError(400, ['error' => ['code' => ['model_not_found']]])],
    'a non-JSON body that contains the code' => [fn () => providerError(400, 'model_not_found')],
    'a plain runtime error' => [fn () => new RuntimeException('model_not_found')],
    'a connection failure' => [fn () => new ConnectionException('Could not resolve host')],
    'an SDK rate limit' => [fn () => RateLimitedException::forProvider('openai', 429)],
    'AWS throttling' => [fn () => new class('Slow down') extends Exception
    {
        public function getAwsErrorCode(): string
        {
            return 'ThrottlingException';
        }
    }],
    'AWS code that is not a string' => [fn () => new class('x') extends Exception
    {
        public function getAwsErrorCode(): ?string
        {
            return null;
        }
    }],
]);

it('recognises an error that means the model is unknown or retired', function (Closure $make): void {
    expect((new ModelNotFoundClassifier)->isModelNotFound($make()))->toBeTrue();
})->with('model not found errors');

it('says no to every other error, even when it looks similar', function (Closure $make): void {
    expect((new ModelNotFoundClassifier)->isModelNotFound($make()))->toBeFalse();
})->with('other errors');

it('stops looking after a few levels of wrapped exceptions', function (): void {
    $exception = providerError(404, ['error' => ['code' => 'model_not_found']]);

    for ($level = 0; $level < 7; $level++) {
        $exception = new RuntimeException("level {$level}", 0, $exception);
    }

    expect((new ModelNotFoundClassifier)->isModelNotFound($exception))->toBeFalse();
});
