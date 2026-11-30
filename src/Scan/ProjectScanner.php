<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use DewaldHugo\Sunset\Catalog\ChainCatalog;
use DewaldHugo\Sunset\Contracts\CatalogSource;
use DewaldHugo\Sunset\Enums\ReferenceKind;
use DewaldHugo\Sunset\Enums\ResolutionOutcome;
use DewaldHugo\Sunset\Enums\RetirementStatus;
use Illuminate\Contracts\Config\Repository as Config;
use PhpParser\Error;
use PhpParser\Node\Scalar\String_;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * Finds every model a project refers to, and checks each one against the catalog.
 *
 * The scan reads files as text. It never includes, requires, autoloads or runs
 * any code from the project.
 */
final class ProjectScanner
{
    public function __construct(
        private readonly CatalogSource $catalog,
        private readonly PhpFileParser $parser,
        private readonly FileAnalyzer $analyzer,
        private readonly ConfigAiCollector $configCollector,
        private readonly ProviderDefaults $defaults,
        private readonly Config $config,
    ) {}

    /**
     * Run a scan.
     */
    public function scan(ScanOptions $options): ScanReport
    {
        $index = new ClassIndex;
        $warnings = [];
        $analyses = [];

        $files = $this->files($options);

        foreach ($files as $path => $relative) {
            $code = @file_get_contents($path);

            if ($code === false) {
                $warnings[] = "{$relative} could not be read.";

                continue;
            }

            try {
                $analyses[$relative] = $this->analyzer->analyze($relative, $this->parser->parse($code), $index);
            } catch (Error $error) {
                $warnings[] = "{$relative} could not be parsed and was skipped: ".$error->getMessage();
            } catch (Throwable $throwable) {
                $warnings[] = "{$relative} could not be parsed and was skipped: ".$throwable->getMessage();
            }
        }

        $evaluator = new ValueEvaluator($index, $this->config);
        $resolver = new AgentResolver($index, $evaluator, $this->defaults);

        $references = [
            ...$this->configCollector->collect($options),
            ...$this->agentReferences($index, $resolver),
            ...$this->callReferences($analyses, $index, $evaluator, $resolver),
        ];

        $findings = $this->check($this->unique($references), $options);

        return new ScanReport(
            findings: $findings,
            warnings: $warnings,
            filesScanned: count($analyses),
            nonTextCalls: array_sum(array_map(static fn (FileAnalysis $analysis): int => $analysis->nonTextCalls, $analyses)),
            catalogSources: $this->catalog instanceof ChainCatalog
                ? array_map(static fn (CatalogSource $source): string => $source->name(), $this->catalog->sources())
                : [$this->catalog->name()],
            paths: $options->paths,
            generatedAt: $options->now,
        );
    }

    /**
     * The PHP files to read, as absolute path => path relative to the project root.
     *
     * @return array<string, string>
     */
    private function files(ScanOptions $options): array
    {
        $base = rtrim(str_replace('\\', '/', $options->basePath), '/');
        $found = [];

        foreach ($options->paths as $path) {
            $absolute = $base.'/'.trim(str_replace('\\', '/', $path), '/');

            if (is_file($absolute)) {
                $found[$absolute] = $this->relativeTo($base, $absolute);

                continue;
            }

            if (! is_dir($absolute)) {
                continue;
            }

            $finder = Finder::create()->files()->in($absolute)->name('*.php')->ignoreDotFiles(true)->ignoreVCS(true);

            foreach ($finder as $file) {
                $normalized = str_replace('\\', '/', $file->getPathname());
                $relative = $this->relativeTo($base, $normalized);

                if (! $this->isExcluded($relative, $options->exclude)) {
                    $found[$normalized] = $relative;
                }
            }
        }

        ksort($found);

        return $found;
    }

    private function relativeTo(string $base, string $path): string
    {
        return str_starts_with($path, $base.'/') ? substr($path, strlen($base) + 1) : $path;
    }

    /**
     * @param  list<string>  $exclude
     */
    private function isExcluded(string $relative, array $exclude): bool
    {
        $segments = explode('/', $relative);

        foreach ($exclude as $entry) {
            $entry = trim(str_replace('\\', '/', $entry), '/');

            if ($entry === '') {
                continue;
            }

            if (str_contains($entry, '/')) {
                if ($relative === $entry || str_starts_with($relative, $entry.'/')) {
                    return true;
                }

                continue;
            }

            if (in_array($entry, array_slice($segments, 0, -1), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<ModelReference>
     */
    private function agentReferences(ClassIndex $index, AgentResolver $resolver): array
    {
        $references = [];

        foreach ($index->concreteAgents() as $agent) {
            foreach ($resolver->resolve($agent, null, null, $agent->line) as $pick) {
                $references[] = new ModelReference(
                    file: $pick->file ?? $agent->file,
                    line: $pick->line,
                    kind: match ($pick->source) {
                        'method' => ReferenceKind::AgentMethod,
                        'attribute' => ReferenceKind::AgentAttribute,
                        default => ReferenceKind::AgentDefault,
                    },
                    provider: $pick->provider,
                    model: $pick->model,
                    agent: $agent->fqcn,
                    reason: $pick->reason,
                    note: $pick->note,
                );
            }
        }

        return $references;
    }

    /**
     * @param  array<string, FileAnalysis>  $analyses
     * @return list<ModelReference>
     */
    private function callReferences(array $analyses, ClassIndex $index, ValueEvaluator $evaluator, AgentResolver $resolver): array
    {
        $references = [];

        foreach ($analyses as $analysis) {
            foreach ($analysis->candidates as $call) {
                $agent = null;
                $confidence = null;
                $receiver = $call->receiver;

                if ($receiver !== null && $receiver['kind'] === 'helper') {
                    $confidence = 'certain';
                } elseif ($receiver !== null && $receiver['class'] !== null) {
                    $class = $receiver['class'];

                    if ($index->isSdkAgent($class)) {
                        $confidence = 'certain';
                    } elseif ($index->get($class) !== null) {
                        if (! $index->isAgent($class)) {
                            continue;
                        }

                        $agent = $index->get($class);
                        $confidence = 'certain';
                    } elseif (strcasecmp($class, ClassIndex::AGENT_INTERFACE) === 0) {
                        $confidence = 'probable';
                    }
                }

                $context = $call->contextClass;
                $providerArg = $call->providerExpr === null ? null : $evaluator->evaluate($call->providerExpr, $context);
                $modelArg = $call->modelExpr === null ? null : $evaluator->evaluate($call->modelExpr, $context);

                if ($confidence === null) {
                    // Without proof that the receiver is an agent, only a model written as a plain string counts.
                    $isLiteral = $call->modelExpr instanceof String_ && $call->modelExpr->value !== '';

                    if (! $isLiteral || ! $this->mentionsSdk($analysis, $index)) {
                        continue;
                    }

                    $confidence = 'probable';
                }

                if ($call->unpacked) {
                    $references[] = new ModelReference(
                        file: $call->file,
                        line: $call->line,
                        kind: ReferenceKind::CallSite,
                        provider: null,
                        model: null,
                        confidence: $confidence,
                        agent: $agent?->fqcn,
                        reason: 'the arguments of ->'.$call->method.'() are spread with ..., so their positions are unknown',
                    );

                    continue;
                }

                foreach ($resolver->resolve($agent, $providerArg, $modelArg, $call->line) as $pick) {
                    $references[] = new ModelReference(
                        file: $call->file,
                        line: $call->line,
                        kind: ReferenceKind::CallSite,
                        provider: $pick->provider,
                        model: $pick->model,
                        confidence: $confidence,
                        agent: $agent?->fqcn,
                        reason: $pick->reason,
                        note: $confidence === 'probable' ? 'The receiver was not proven to be an agent.' : $pick->note,
                    );
                }
            }
        }

        return $references;
    }

    private function mentionsSdk(FileAnalysis $analysis, ClassIndex $index): bool
    {
        foreach (array_keys($analysis->names) as $name) {
            if (str_starts_with($name, 'Laravel\Ai\\') || $index->isAgent($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<ModelReference>  $references
     * @return list<ModelReference>
     */
    private function unique(array $references): array
    {
        $unique = [];

        foreach ($references as $reference) {
            $key = implode('|', [$reference->file, $reference->line, $reference->kind->value, $reference->provider, $reference->model, $reference->reason]);
            $unique[$key] ??= $reference;
        }

        return array_values($unique);
    }

    /**
     * @param  list<ModelReference>  $references
     * @return list<Finding>
     */
    private function check(array $references, ScanOptions $options): array
    {
        $findings = [];

        foreach ($references as $reference) {
            if (! $reference->isReadable() || $reference->provider === null || $reference->model === null) {
                $findings[] = new Finding($reference, RetirementStatus::Unknown, null, null, null, 'dynamic');

                continue;
            }

            $driver = $this->defaults->driverFor($reference->provider);
            $resolution = $this->catalog->resolve($driver, $reference->model);

            if ($resolution->outcome === ResolutionOutcome::Found && $resolution->record !== null) {
                $findings[] = new Finding(
                    $reference,
                    $resolution->record->status($options->now, $options->warnWithinDays),
                    $resolution->record,
                    $resolution->record->daysRemaining($options->now),
                    $driver,
                );

                continue;
            }

            $findings[] = new Finding(
                $reference,
                RetirementStatus::Unknown,
                null,
                null,
                $driver,
                $resolution->outcome === ResolutionOutcome::Ambiguous ? 'ambiguous' : 'not_in_catalog',
                $resolution->candidates,
            );
        }

        usort($findings, static function (Finding $a, Finding $b): int {
            $rank = static fn (Finding $finding): int => match ($finding->status) {
                RetirementStatus::Retired => 0,
                RetirementStatus::Retiring => 1,
                RetirementStatus::Ok => 2,
                RetirementStatus::Unknown => 3,
            };

            return [$rank($a), $a->daysRemaining ?? PHP_INT_MAX, $a->reference->file, $a->reference->line ?? 0]
                <=> [$rank($b), $b->daysRemaining ?? PHP_INT_MAX, $b->reference->file, $b->reference->line ?? 0];
        });

        return $findings;
    }
}
