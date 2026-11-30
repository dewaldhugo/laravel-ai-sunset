<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

/**
 * What the scanner learned from one PHP file, besides the classes it added to the index.
 */
final readonly class FileAnalysis
{
    /**
     * @param  list<CallCandidate>  $candidates
     * @param  array<string, true>  $names  Every class or function name the file mentions, written in full.
     * @param  int  $nonTextCalls  Calls to SDK features that are not text generation (embeddings, images and so on).
     */
    public function __construct(
        public string $file,
        public array $candidates,
        public array $names,
        public int $nonTextCalls,
    ) {}
}
