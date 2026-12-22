<?php

/*
 * Vocabulary self-enrichment for the rule-based Internal AI. External sources only supply WORDS
 * (labels, aliases, translations); they never supply products, prices, specifications or instructions.
 */
return [
    // OFF unless explicitly enabled: a fresh deployment must not start contacting outside services by itself.
    'enabled' => (bool) env('INTERNAL_AI_ENRICHMENT_ENABLED', false),

    // Public, keyless APIs. Wikidata data is CC0; Wikipedia text is CC BY-SA (only titles are read).
    'sources' => [
        'wikidata' => ['url' => 'https://www.wikidata.org/w/api.php', 'license' => 'CC0 1.0'],
        'mediawiki' => ['url' => 'https://en.wikipedia.org/w/api.php', 'license' => 'CC BY-SA 4.0'],
    ],

    'user_agent' => 'ShoppyDriveVocabularyBot/1.0 (+shop vocabulary matching; low volume)',
    'timeout_seconds' => 6,
    'requests_per_minute' => 30,
    'cache_days' => 7,

    // A candidate is activated without review only at or above this confidence and with no warning.
    'auto_activate_confidence' => 0.8,

    // The daily run.
    'schedule_time' => env('INTERNAL_AI_ENRICHMENT_TIME', '04:30'),
    'daily_subject_limit' => 40,
    'refresh_after_days' => 30,
    // One queued job stops looking things up after this many seconds (the shared-hosting worker kills a job at 45).
    'job_budget_seconds' => 25,
    'job_tries' => 3,
    'job_backoff_seconds' => [60, 300, 900],

    // Customer-search learning: a never-understood word must be seen this many times before it is even suggested.
    'learning_min_count' => 3,
];
