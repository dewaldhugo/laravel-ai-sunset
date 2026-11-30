<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Catalog
    |--------------------------------------------------------------------------
    |
    | The catalog answers one question: when does a model retire, and what does
    | it cost? It is a chain of sources. Sunset asks each source in order and
    | uses the first answer.
    |
    */

    'catalog' => [

        // The sources to ask, in order. Use "config" for your own overrides below,
        // and "litellm" for the public LiteLLM list. You may also add the class name
        // of your own class that implements DewaldHugo\Sunset\Contracts\CatalogSource.
        // A source placed first has the final say.
        'chain' => ['config', 'litellm'],

        // Your own records. They replace the whole record from later sources.
        // Use this for private models, negotiated prices and internal retirement dates.
        // Each item may have these keys:
        //   'provider'                 Required. The laravel/ai provider name, for example 'openai'.
        //   'model'                    Required. The model id as your code writes it.
        //   'aliases'                  Other ids for the same model. A list of strings.
        //   'retires_on'               The retirement date as 'YYYY-MM-DD', or null.
        //   'replacement'              The model you plan to move to, for example 'openai:gpt-5'.
        //   'input_per_million'        Price in US dollars per 1 million input tokens.
        //   'output_per_million'       Price in US dollars per 1 million output tokens.
        //   'cached_input_per_million' Price in US dollars per 1 million cached input tokens.
        //   'url'                      A link to the source of this information.
        'overrides' => [
            // [
            //     'provider' => 'openai',
            //     'model' => 'my-fine-tune',
            //     'retires_on' => '2027-03-01',
            //     'replacement' => 'openai:gpt-5',
            // ],
        ],

        'litellm' => [

            // Download the list from the internet. When false, Sunset only uses the
            // snapshot bundled with the package. Turn this off on servers with no
            // internet access. The request is a plain GET of a public file and
            // sends no data about your app.
            'fetch' => (bool) env('SUNSET_CATALOG_FETCH', true),

            // The address of the public LiteLLM list.
            'url' => 'https://raw.githubusercontent.com/BerriAI/litellm/main/model_prices_and_context_window.json',

            // The cache store that holds the downloaded list. Null means the default store.
            'cache_store' => null,

            // How long, in seconds, a downloaded list is reused. The default is 24 hours.
            'cache_ttl' => 86400,

            // How long, in seconds, to wait for the download before giving up.
            'timeout' => 10,

            // After a failed download, wait this many seconds before trying again.
            // During this time the bundled snapshot is used.
            'failure_backoff' => 300,

            // Use a different snapshot file instead of the bundled one. Null means the bundled file.
            'snapshot_path' => null,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scan
    |--------------------------------------------------------------------------
    |
    | Settings for `php artisan sunset:scan`. The scan reads your PHP files as
    | text. It never runs your code.
    |
    */

    'scan' => [

        // The folders to search for agents and calls to the AI SDK. Paths are
        // relative to your project root. config/ai.php is always read.
        'paths' => ['app', 'routes', 'database'],

        // Folder names, or paths relative to your project root, to skip.
        'exclude' => ['vendor', 'node_modules', 'storage', 'tests'],

        // A model that retires within this many days is marked "retiring".
        // This changes the status label only. The CI gate is the --fail-within option.
        'warn_within_days' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cloud (reserved, not active)
    |--------------------------------------------------------------------------
    |
    | A hosted Sunset service may be offered later. Nothing in this package reads
    | this block, and no code in this package contacts any Sunset server. It is
    | here so the config shape can stay stable. Leave it commented out.
    |
    */

    // 'cloud' => [
    //     'enabled' => false,
    //     'api_key' => env('SUNSET_CLOUD_API_KEY'),
    // ],

];
