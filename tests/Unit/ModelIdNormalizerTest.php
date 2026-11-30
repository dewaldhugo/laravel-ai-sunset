<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Catalog\ModelIdNormalizer;

dataset('model ids', [
    'plain id' => ['anthropic', 'claude-sonnet-4-5', 'claude-sonnet-4-5', 'claude-sonnet-4-5', null, false, null],
    'dated snapshot, 8 digits' => ['anthropic', 'claude-haiku-4-5-20251001', 'claude-haiku-4-5-20251001', 'claude-haiku-4-5', '2025-10-01', false, null],
    'dated snapshot, with hyphens' => ['openai', 'gpt-4o-2024-08-06', 'gpt-4o-2024-08-06', 'gpt-4o', '2024-08-06', false, null],
    'upper case is folded' => ['openai', 'GPT-4o-2024-08-06', 'gpt-4o-2024-08-06', 'gpt-4o', '2024-08-06', false, null],
    'surrounding space is trimmed' => ['openai', '  gpt-4o  ', 'gpt-4o', 'gpt-4o', null, false, null],
    'provider prefix is removed' => ['gemini', 'gemini/gemini-2.5-pro', 'gemini-2.5-pro', 'gemini-2.5-pro', null, false, null],
    'provider prefix, any case' => ['azure', 'Azure/gpt-4o', 'gpt-4o', 'gpt-4o', null, false, null],
    'gemini models/ prefix' => ['gemini', 'models/gemini-2.0-flash', 'gemini-2.0-flash', 'gemini-2.0-flash', null, false, null],
    'only the own provider prefix is removed' => ['openai', 'anthropic/claude-3', 'anthropic/claude-3', 'anthropic/claude-3', null, false, null],
    'openrouter keeps the vendor segment' => ['openrouter', 'openrouter/anthropic/claude-3.5-sonnet', 'anthropic/claude-3.5-sonnet', 'anthropic/claude-3.5-sonnet', null, false, null],
    'latest suffix is flagged, not removed' => ['anthropic', 'claude-3-5-haiku-latest', 'claude-3-5-haiku-latest', 'claude-3-5-haiku-latest', null, true, null],
    'ollama latest tag is flagged' => ['ollama', 'llama3.1:latest', 'llama3.1:latest', 'llama3.1:latest', null, true, null],
    'ollama size tag is not latest' => ['ollama', 'llama3.1:8b', 'llama3.1:8b', 'llama3.1:8b', null, false, null],
    'vertex style @date' => ['gemini', 'gemini-1.5-pro@20250101', 'gemini-1.5-pro@20250101', 'gemini-1.5-pro', '2025-01-01', false, null],
    'bedrock version suffix after the date' => ['bedrock', 'anthropic.claude-3-5-sonnet-20241022-v2:0', 'anthropic.claude-3-5-sonnet-20241022-v2:0', 'anthropic.claude-3-5-sonnet-v2:0', '2024-10-22', false, null],
    'bedrock region prefix' => ['bedrock', 'us.anthropic.claude-3-5-sonnet-20241022-v2:0', 'us.anthropic.claude-3-5-sonnet-20241022-v2:0', 'us.anthropic.claude-3-5-sonnet-v2:0', '2024-10-22', false, 'anthropic.claude-3-5-sonnet-20241022-v2:0'],
    'bedrock apac prefix' => ['bedrock', 'apac.amazon.nova-pro-v1:0', 'apac.amazon.nova-pro-v1:0', 'apac.amazon.nova-pro-v1:0', null, false, 'amazon.nova-pro-v1:0'],
    'bedrock provider prefix' => ['bedrock', 'bedrock/anthropic.claude-v2', 'anthropic.claude-v2', 'anthropic.claude-v2', null, false, null],
    'region prefix is ignored for other providers' => ['openai', 'us.gpt-4o', 'us.gpt-4o', 'us.gpt-4o', null, false, null],
    'litellm provider name is accepted' => ['bedrock_converse', 'anthropic.claude-v2', 'anthropic.claude-v2', 'anthropic.claude-v2', null, false, null],
    'month and day only is not a date' => ['openai', 'gpt-4-0613', 'gpt-4-0613', 'gpt-4-0613', null, false, null],
    'year and month only is not a date' => ['mistral', 'mistral-large-2411', 'mistral-large-2411', 'mistral-large-2411', null, false, null],
    'an impossible date is not a date' => ['openai', 'gpt-x-2024-13-45', 'gpt-x-2024-13-45', 'gpt-x-2024-13-45', null, false, null],
    'a date in the middle is not a snapshot' => ['openai', 'model-20240101-extra', 'model-20240101-extra', 'model-20240101-extra', null, false, null],
    'leap day is valid' => ['openai', 'gpt-x-2024-02-29', 'gpt-x-2024-02-29', 'gpt-x', '2024-02-29', false, null],
    'non-leap day is not valid' => ['openai', 'gpt-x-2023-02-29', 'gpt-x-2023-02-29', 'gpt-x-2023-02-29', null, false, null],
]);

it('describes a model id', function (string $provider, string $input, string $id, string $base, ?string $date, bool $latest, ?string $regionless): void {
    $normalized = (new ModelIdNormalizer)->normalize($provider, $input);

    expect($normalized->original)->toBe($input)
        ->and($normalized->id)->toBe($id)
        ->and($normalized->base)->toBe($base)
        ->and($normalized->date)->toBe($date)
        ->and($normalized->isLatest)->toBe($latest)
        ->and($normalized->regionless)->toBe($regionless);
})->with('model ids');

it('turns provider spellings into the laravel/ai name', function (): void {
    $normalizer = new ModelIdNormalizer;

    expect($normalizer->normalize('Anthropic', 'x')->provider)->toBe('anthropic')
        ->and($normalizer->normalize(' bedrock_converse ', 'x')->provider)->toBe('bedrock')
        ->and($normalizer->normalize('some-new-lab', 'x')->provider)->toBe('some-new-lab');
});

it('keeps the case of the id when only the prefix is stripped', function (): void {
    expect((new ModelIdNormalizer)->stripProviderPrefix('azure', 'azure/My-Deployment'))->toBe('My-Deployment');
});

it('does not return an empty id for an empty string', function (): void {
    $normalized = (new ModelIdNormalizer)->normalize('openai', '');

    expect($normalized->id)->toBe('')->and($normalized->date)->toBeNull();
});
