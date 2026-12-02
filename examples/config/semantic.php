<?php

/**
 * A complete config in which `content` is searched by meaning as well as by words. Copy it over
 * `config/typesense-sync.php`, or take the `semantic` and `presets` keys into your own `content`
 * collection, and copy `examples/formatters/ContentFormatter.php` into your site.
 *
 * With `semantic` declared, a search for "somewhere quiet to read" can find a page about the
 * library garden that never uses those words, while a search for a page's own title still puts
 * that page first. Every key `craft.typesense.searchConfig('content')` signs carries the blend, so
 * the site's search code does not change.
 *
 * Switching it on, or changing `from`, `model`, `url` or a prefix, needs a rebuild. After deploying:
 *
 *     php craft typesense-sync/collections/apply          # reports "meaning field added"
 *     php craft typesense-sync/collections/recreate --collection=content
 *
 * The rebuild first tries the model on one page, and builds nothing if the server or the provider
 * refuses it. Search stays on the old version until the new one is complete. Changing `weight` or
 * `distanceThreshold` needs no rebuild: the next key signed carries the new value. Removing
 * `semantic` needs only `collections/apply`. The README's "Search by meaning" section says what
 * each kind of model costs.
 */

use modules\search\formatters\ContentFormatter;

return [
    'collections' => [
        'content' => [
            'defaultSortingField' => 'priority',

            // A collection searched by meaning needs a preset with `query_by`: it is the word half
            // of the blend. The page's own `query_by` is ignored for this collection.
            'presets' => [
                'default' => ['query_by' => 'title,summary', 'query_by_weights' => '3,1'],
            ],
            'search' => ['preset' => 'default'],

            // A built-in model: the Typesense server runs it, so there is no outside service and no
            // fee per page, but the server needs more memory: the model adds about 160-190 MB once
            // loaded (the README has the figures).
            'semantic' => [
                // The text the meaning is read from, joined in this order. String or string[]
                // fields the formatters declare.
                'from' => ['title', 'summary'],
                'model' => 'ts/all-MiniLM-L12-v2',

                // How much meaning counts in the blend, 0 to 1. Word matches carry the rest.
                // 'weight' => 0.3,

                // How close a page's meaning must be to count as a match, 0 to 2 (lower is
                // stricter). A built-in model the plugin has tuned gets its own default (0.7 for
                // this one); set a number to change it, or null for none, when nonsense will find
                // something.
                // 'distanceThreshold' => null,
            ],

            // Or a provider: the server stays small, but every indexed page, every save and every
            // search is a call the provider charges for, on your account. Typesense makes the call,
            // so a provider outage fails this collection's searches. There is no tuned threshold
            // for a provider model: set one, or set null to say you have chosen none.
            // 'semantic' => [
            //     'from' => ['title', 'summary'],
            //     'model' => 'openai/text-embedding-3-small',
            //     'apiKey' => '$OPENAI_API_KEY',          // always an environment variable
            //     // 'url' => '$EMBEDDINGS_URL',           // an OpenAI-compatible address instead
            //     'distanceThreshold' => null,
            // ],
        ],
    ],
    'sources' => [
        [
            'kind' => 'section',
            'handle' => 'news',
            'collection' => 'content',
            'formatter' => ContentFormatter::class,
            'priority' => 100,
        ],
    ],
];
