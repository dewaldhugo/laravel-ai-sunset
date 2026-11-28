<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Catalog;

/**
 * Translates between laravel/ai provider names and the naming used by LiteLLM.
 *
 * laravel/ai calls a provider "gemini". LiteLLM calls the same thing "gemini"
 * in its `litellm_provider` field and also prefixes keys with "gemini/". Some
 * names differ more, for example Bedrock has two LiteLLM provider names.
 */
final class ProviderMap
{
    /**
     * laravel/ai provider name => LiteLLM `litellm_provider` values.
     *
     * @var array<string, list<string>>
     */
    private const LITELLM_PROVIDERS = [
        'anthropic' => ['anthropic'],
        'openai' => ['openai', 'text-completion-openai'],
        'gemini' => ['gemini'],
        'azure' => ['azure', 'azure_text'],
        'bedrock' => ['bedrock', 'bedrock_converse'],
        'deepseek' => ['deepseek'],
        'groq' => ['groq'],
        'mistral' => ['mistral'],
        'xai' => ['xai'],
        'cohere' => ['cohere', 'cohere_chat'],
        'ollama' => ['ollama', 'ollama_chat'],
        'openrouter' => ['openrouter'],
    ];

    /**
     * Bedrock inference profiles start with a region or geography prefix.
     *
     * @var list<string>
     */
    private const BEDROCK_REGION_PREFIXES = ['us', 'eu', 'apac', 'global', 'us-gov', 'jp', 'au', 'ca'];

    /**
     * Reverse lookup: LiteLLM provider => laravel/ai provider.
     *
     * @var array<string, string>|null
     */
    private ?array $reverse = null;

    /**
     * Turn any known provider spelling into the laravel/ai provider name.
     * Unknown names are returned lower-cased and trimmed.
     */
    public function canonical(string $provider): string
    {
        $provider = strtolower(trim($provider));

        return $this->reverse()[$provider] ?? $provider;
    }

    /**
     * The id prefixes that may be written in front of a model id for this provider, without the slash.
     *
     * @return list<string>
     */
    public function keyPrefixes(string $provider): array
    {
        $provider = $this->canonical($provider);

        return array_values(array_unique([$provider, ...(self::LITELLM_PROVIDERS[$provider] ?? [])]));
    }

    /**
     * Region prefixes (with the dot) that may sit in front of a model id for this provider.
     *
     * @return list<string>
     */
    public function regionPrefixes(string $provider): array
    {
        if ($this->canonical($provider) !== 'bedrock') {
            return [];
        }

        return array_map(static fn (string $region): string => $region.'.', self::BEDROCK_REGION_PREFIXES);
    }

    /**
     * @return array<string, string>
     */
    private function reverse(): array
    {
        if ($this->reverse !== null) {
            return $this->reverse;
        }

        $reverse = [];

        foreach (self::LITELLM_PROVIDERS as $sdk => $litellm) {
            foreach ($litellm as $name) {
                $reverse[$name] = $sdk;
            }
        }

        return $this->reverse = $reverse;
    }
}
