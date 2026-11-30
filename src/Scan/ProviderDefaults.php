<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Laravel\Ai\AiManager;
use Laravel\Ai\Enums\Lab;
use Throwable;

/**
 * Asks the installed laravel/ai SDK which model a provider uses when none is chosen.
 *
 * The SDK builds a provider object from your config without calling the network
 * or needing an API key, so the answers always match the installed SDK version
 * and your `ai.providers.<name>.models.text` settings.
 */
class ProviderDefaults
{
    public function __construct(private readonly Container $container, private readonly Config $config) {}

    /**
     * The provider used when an agent does not choose one: `ai.default`.
     */
    public function defaultProvider(): ?string
    {
        $default = $this->config->get('ai.default');

        if ($default instanceof Lab) {
            return $default->value;
        }

        return is_string($default) && $default !== '' ? $default : null;
    }

    /**
     * The text model a provider uses for the given tier, or null when it cannot be read.
     *
     * @param  'default'|'cheapest'|'smartest'  $tier
     */
    public function modelFor(string $provider, string $tier): ?string
    {
        try {
            $manager = $this->container->make(AiManager::class);
            $instance = $manager->textProvider($provider);

            $model = match ($tier) {
                'cheapest' => $instance->cheapestTextModel(),
                'smartest' => $instance->smartestTextModel(),
                default => $instance->defaultTextModel(),
            };
        } catch (Throwable) {
            return null;
        }

        return $model === '' ? null : $model;
    }

    /**
     * The driver behind a provider name, for example "openai" for a provider named "openai-eu".
     * The catalog is keyed by driver. Without config, the name is the driver.
     */
    public function driverFor(string $provider): string
    {
        $driver = $this->config->get("ai.providers.{$provider}.driver");

        if ($driver instanceof Lab) {
            return $driver->value;
        }

        return is_string($driver) && $driver !== '' ? $driver : $provider;
    }
}
