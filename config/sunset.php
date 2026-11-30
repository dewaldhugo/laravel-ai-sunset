<?php

declare(strict_types=1);
use DewaldHugo\Sunset\Capture\AuthSubjectResolver;
use DewaldHugo\Sunset\Redaction\Redactors\ApiKeyRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\CardRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\EmailRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\IbanRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\PhoneRedactor;
use DewaldHugo\Sunset\Redaction\Redactors\SouthAfricanIdRedactor;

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
    | Usage tracking
    |--------------------------------------------------------------------------
    |
    | Sunset counts how many requests your app makes to each model, per day.
    | It stores only the day, provider, model, agent class and counts. It never
    | stores prompts, responses or user data. Run the migration first:
    |
    |     php artisan vendor:publish --tag=sunset-migrations
    |     php artisan migrate
    |
    */

    'usage' => [

        // Turn usage tracking on or off. Without the migration, tracking logs one
        // warning and does nothing, so it never breaks your app.
        'enabled' => (bool) env('SUNSET_USAGE_ENABLED', true),

        // "direct" writes each count to the database. "buffered" counts in the cache
        // and writes to the database when you run `php artisan sunset:usage:flush`
        // (schedule it every minute). Use "buffered" for high-traffic apps, with a
        // cache store that supports atomic counters and locks, such as Redis.
        'mode' => env('SUNSET_USAGE_MODE', 'direct'),

        // The database connection for the usage table. Null means the default connection.
        // A separate connection keeps usage writes out of your own transactions.
        'connection' => null,

        // In direct mode, write after the response is sent (using Laravel's defer
        // function) so the request is not slowed down. The write also runs after a
        // failed request, a failed job or a failed command. Set this to false to
        // write at once. Scripts that never finish through Laravel's kernel need false.
        'defer' => true,

        // How many days of usage rows to keep. `php artisan sunset:prune` deletes older rows.
        'retention_days' => 400,

        'buffer' => [

            // The cache store for buffered counters. Null means the default store.
            'store' => null,

            // How long, in seconds, a buffered counter lives. A counter is only used
            // during one UTC day, so this must be longer than one day plus the time
            // between flushes. Values below 90000 (25 hours) are raised to 90000.
            'ttl' => 172800,

            // How long, in seconds, to wait for the buffer lock before the count is
            // written to the database directly.
            'lock_wait' => 5,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Capture
    |--------------------------------------------------------------------------
    |
    | Capture saves a small sample of real requests, so they can be replayed on a
    | different model later. It is OFF until you set a sample rate above 0.
    |
    | What is saved: the instructions, the messages, the tool definitions, the tool
    | calls and their results, the output schema and the response. Before anything is
    | saved, all of it is redacted (emails, phone numbers, cards, IBANs, South African
    | ID numbers and keys or passwords are replaced), cut to a size limit, and then
    | encrypted. Redaction finds patterns only. It does NOT find names, addresses or other
    | personal details written in plain words. Read `docs/capture.md` before turning this on.
    |
    | Setup:
    |
    |     php artisan vendor:publish --tag=sunset-migrations
    |     php artisan migrate
    |
    */

    'capture' => [

        // The share of requests to capture, from 0 (none, the default) to 1 (all).
        'sample_rate' => (float) env('SUNSET_CAPTURE_SAMPLE_RATE', 0),

        // Settings for single agents, by class name. Each entry may have:
        //   'sample_rate'  The rate for this agent. Use 0 to keep an agent out of capture.
        //   'max_per_day'  The daily cap for this agent. Null means no cap.
        // You can also keep an agent out of capture with the #[WithoutCapture] attribute.
        'agents' => [
            // App\Ai\Agents\SupportAgent::class => ['sample_rate' => 0.05, 'max_per_day' => 20],
        ],

        // The most captures for one agent in one UTC day. Null means no limit.
        // The limit is counted in the cache, and it needs a store that counts atomically and is shared by
        // every server: Redis, Memcached, the database store or DynamoDB. With any other store (file, array,
        // null) nothing is captured, and one warning is logged. That is on purpose.
        'max_per_agent_per_day' => 100,

        // The cache store that holds the daily counters. Null means the default store.
        'cache_store' => null,

        // Extra cache store classes that count atomically and are shared. Only for custom stores.
        'atomic_cache_stores' => [],

        // How many days a capture is kept. `php artisan sunset:prune` deletes older ones.
        'retention_days' => 14,

        // The database connection for the capture tables. Null means the default connection.
        'connection' => null,

        // Redact and save after the response is sent, so the request is not slowed down.
        // The save also runs after a failed request. Set to false to save at once.
        'defer' => true,

        // The size limit of each stored field, in kilobytes. A longer field is cut, after redaction,
        // and the capture is marked as truncated.
        'max_field_kb' => 64,

        // A separate key for captured content, instead of APP_KEY. Create one with
        // `php artisan key:generate --show`. If you change this key and do not move the old one to
        // `previous_keys`, every existing capture becomes unreadable. That is by design, and it is
        // also how you destroy captures for good. Null means APP_KEY is used, with APP_PREVIOUS_KEYS.
        'key' => env('SUNSET_CAPTURE_KEY'),

        // Old capture keys that can still read existing captures. Comma separated in the environment.
        'previous_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('SUNSET_CAPTURE_PREVIOUS_KEYS', ''))))),

        // The cipher for the capture key. Null means the cipher of your app.
        'cipher' => null,

        // Link each capture to the user it was made for, so `php artisan sunset:forget {userId}` can
        // delete that user's captures. Only a keyed hash of the id is saved, never the id itself.
        // 'resolver' is a class that implements DewaldHugo\Sunset\Contracts\ResolvesCaptureSubject.
        // The default resolver uses the signed-in user.
        'subject' => [
            'enabled' => true,
            'resolver' => AuthSubjectResolver::class,
        ],

        // The redactors, in the order they run. Specific patterns come first, so that a card number is not
        // taken for a phone number. Add your own classes (they must implement
        // DewaldHugo\Sunset\Contracts\Redactor). Removing one stops that kind of redaction.
        'redactors' => [
            ApiKeyRedactor::class,
            IbanRedactor::class,
            SouthAfricanIdRedactor::class,
            CardRedactor::class,
            EmailRedactor::class,
            PhoneRedactor::class,
        ],

        // A value under a key that contains one of these words is always replaced, whatever it holds.
        // The match ignores letter case and looks inside the key, so "User_Password" matches "password".
        // Only text and lists are replaced. Numbers are kept.
        'redact_keys' => ['password', 'passwd', 'secret', 'token', 'api_key', 'api-key', 'apikey', 'authorization', 'cookie', 'credential', 'private_key'],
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
