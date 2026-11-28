<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Console;

use DewaldHugo\Sunset\Catalog\LiteLlmCatalog;
use DewaldHugo\Sunset\Exceptions\CatalogException;
use Illuminate\Console\Command;

/**
 * Downloads the LiteLLM model list now and replaces the cached copy.
 */
class RefreshCatalogCommand extends Command
{
    protected $signature = 'sunset:catalog:refresh';

    protected $description = 'Download the latest model retirement and price list and replace the cached copy';

    public function handle(LiteLlmCatalog $catalog): int
    {
        try {
            $count = $catalog->refresh();
        } catch (CatalogException $exception) {
            $this->components->error('The catalog was not refreshed. '.$exception->getMessage());
            $this->line('The cached copy or the bundled snapshot stays in use.');

            return self::FAILURE;
        }

        $this->components->info("Catalog refreshed. {$count} text models are now cached.");

        return self::SUCCESS;
    }
}
