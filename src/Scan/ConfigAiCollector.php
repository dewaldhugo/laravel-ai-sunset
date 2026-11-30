<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use DewaldHugo\Sunset\Enums\ReferenceKind;
use Illuminate\Contracts\Config\Repository as Config;
use PhpParser\Error;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;

/**
 * Finds the models named in `config/ai.php`.
 *
 * Values come from the running app's config, so `env()` defaults are resolved the
 * way the SDK sees them. Line numbers come from reading the file as text.
 */
final class ConfigAiCollector
{
    private const TIERS = ['default', 'cheapest', 'smartest'];

    public function __construct(
        private readonly Config $config,
        private readonly ProviderDefaults $defaults,
        private readonly PhpFileParser $parser,
    ) {}

    /**
     * @return list<ModelReference>
     */
    public function collect(ScanOptions $options): array
    {
        $file = $this->relative($options);
        $lines = $this->lineNumbers($options->aiConfigPath);
        $references = [];
        $explicitDefaults = [];

        $providers = $this->config->get('ai.providers', []);

        foreach (is_array($providers) ? $providers : [] as $name => $settings) {
            if (! is_string($name) || ! is_array($settings)) {
                continue;
            }

            foreach (self::TIERS as $tier) {
                $model = $settings['models']['text'][$tier] ?? null;

                if (! is_string($model) || $model === '') {
                    continue;
                }

                if ($tier === 'default') {
                    $explicitDefaults[$name] = true;
                }

                $references[] = new ModelReference(
                    file: $file,
                    line: $lines["providers.{$name}.models.text.{$tier}"] ?? null,
                    kind: ReferenceKind::ConfigModel,
                    provider: $name,
                    model: $model,
                    note: "{$tier} text model of provider {$name}",
                );
            }
        }

        $default = $this->defaults->defaultProvider();

        if ($default !== null && ! isset($explicitDefaults[$default])) {
            $model = $this->defaults->modelFor($default, 'default');

            $references[] = new ModelReference(
                file: $file,
                line: $lines['default'] ?? null,
                kind: ReferenceKind::ConfigDefault,
                provider: $default,
                model: $model,
                reason: $model === null ? "the default model of provider \"{$default}\" could not be read from the SDK" : null,
                note: 'Default provider. Used by every agent that does not choose its own model.',
            );
        }

        return $references;
    }

    private function relative(ScanOptions $options): string
    {
        $base = rtrim(str_replace('\\', '/', $options->basePath), '/').'/';
        $path = str_replace('\\', '/', $options->aiConfigPath);

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : 'config/ai.php';
    }

    /**
     * Line numbers of the literal keys in the array that `config/ai.php` returns, as dotted paths.
     *
     * @return array<string, int>
     */
    private function lineNumbers(string $path): array
    {
        $code = is_file($path) ? file_get_contents($path) : false;

        if ($code === false) {
            return [];
        }

        try {
            $statements = $this->parser->parse($code);
        } catch (Error) {
            return [];
        }

        $lines = [];

        foreach ($statements as $statement) {
            if ($statement instanceof Return_ && $statement->expr instanceof Array_) {
                $this->walk($statement->expr, '', $lines);
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, int>  $lines
     */
    private function walk(Array_ $array, string $prefix, array &$lines): void
    {
        foreach ($array->items as $item) {
            if (! $item->key instanceof String_) {
                continue;
            }

            $path = $prefix === '' ? $item->key->value : $prefix.'.'.$item->key->value;
            $lines[$path] = $item->value->getStartLine();

            if ($item->value instanceof Array_) {
                $this->walk($item->value, $path, $lines);
            }
        }
    }
}
