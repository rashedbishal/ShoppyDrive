<?php

/*
 * Groq as a minimal, understanding-only fallback for the rule-based Internal AI. These are the DEFAULTS; an admin
 * changes them (within safe bounds) in Admin > AI Assistant > Hybrid learning, and the fallback is OFF until an admin
 * switches it on there. Groq never answers a customer and never acts: it only explains what a message means.
 */
return [
    'endpoint' => 'https://api.groq.com/openai/v1/chat/completions',

    'defaults' => [
        'enabled' => false,
        // Budget: stop calling Groq (and keep answering locally) once either is used up for the day.
        'daily_requests' => 150,
        'daily_tokens' => 60000,
        // Size of one call. The input is refused/trimmed above max_input_tokens, the answer is cut at max_output_tokens.
        'max_input_tokens' => 350,
        'max_output_tokens' => 140,
        'timeout_seconds' => 6,
        'retries' => 0,
        // Seconds between two fallback calls from one visitor, and how long an identical unresolved message is remembered.
        'cooldown_seconds' => 3,
        'duplicate_window_minutes' => 1440,
        // How sure Groq must be, and how much evidence a learned pattern needs before it is permanent.
        'min_confidence' => 0.7,
        'promote_min_occurrences' => 3,
        'promote_min_days' => 2,
        // A pattern learned from one answer is trusted on trial for this long; unless it is seen again it lapses.
        'provisional_days' => 30,
    ],

    // Bounds an admin cannot step outside of: [min, max].
    'bounds' => [
        'daily_requests' => [0, 5000],
        'daily_tokens' => [0, 1000000],
        'max_input_tokens' => [100, 1500],
        'max_output_tokens' => [50, 400],
        'timeout_seconds' => [2, 15],
        'retries' => [0, 1],
        'cooldown_seconds' => [0, 60],
        'duplicate_window_minutes' => [1, 10080],
        'min_confidence' => [0.5, 0.95],
        'promote_min_occurrences' => [2, 20],
        'promote_min_days' => [1, 10],
        'provisional_days' => [1, 180],
    ],

    'schedule_time' => env('INTERNAL_AI_LEARNING_TIME', '05:00'),
];
