<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],
    'revenuecat' => [
        'webhook_secret' => env('REVENUECAT_WEBHOOK_SECRET'),
    ],

    // Make.com scenario that receives account and billing events (Event Webhook Spec v1).
    'make' => [
        'webhook_url' => env('MAKE_WEBHOOK_URL'),
        'timeout' => env('MAKE_WEBHOOK_TIMEOUT', 15),
        // Shared key header. Sent only when both the header name and the key are set.
        'key_header' => env('MAKE_WEBHOOK_KEY_HEADER') ?: 'x-make-apikey',
        'key' => env('MAKE_WEBHOOK_KEY'),
        // Sandbox / test-mode purchases are not reported unless this is on (@example.com always is).
        'send_sandbox' => env('MAKE_SEND_SANDBOX_EVENTS', false),
    ],

    'ezsubcontractor' => [
        'publish_url' => env('EZSUBCONTRACTOR_PUBLISH_URL'),
        'signup_url' => env('EZSUBCONTRACTOR_SIGNUP_URL'),
        'verify_account_url' => env('EZSUBCONTRACTOR_VERIFY_ACCOUNT_URL'),
        'check_email_url' => env('EZSUBCONTRACTOR_CHECK_EMAIL_URL'),
        'status_url' => env('EZSUBCONTRACTOR_STATUS_URL'),
        'sync_url' => env('EZSUBCONTRACTOR_SYNC_URL'),
        'desync_url' => env('EZSUBCONTRACTOR_DESYNC_URL'),
        'token' => env('EZSUBCONTRACTOR_API_TOKEN'),
        'timeout' => env('EZSUBCONTRACTOR_TIMEOUT', 20),
    ],

    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'takeoff_model' => env('OPENAI_TAKEOFF_MODEL', 'gpt-4o'),
        // cURL timeout of one HTTP call (seconds). With background mode on this only covers the
        // POST that uploads the PDF and each short status poll, not the generation itself.
        'timeout' => env('OPENAI_TIMEOUT', 300),
        // Background mode: the Responses API queues the generation and returns at once; the job
        // then polls GET /responses/{id} every background_poll_interval seconds for up to
        // background_max_wait seconds. Without it one HTTP request must stay open for the whole
        // generation, which reasoning models on a large drawing set exceed (cURL error 28).
        'background' => env('OPENAI_BACKGROUND', true),
        'background_poll_interval' => env('OPENAI_BACKGROUND_POLL_INTERVAL', 10),
        'background_max_wait' => env('OPENAI_BACKGROUND_MAX_WAIT', 1800),
        // Queue job timeout (seconds) for ProcessTakeoffProject / GenerateEstimateFromTakeoff.
        // Must cover pass 1 + review passes (2 x background_max_wait) and stay below
        // the queue connection's retry_after (QUEUE_RETRY_AFTER).
        'job_timeout' => env('TAKEOFF_JOB_TIMEOUT', 3600),
        // Attempts per request and base delay (seconds, multiplied by the attempt number)
        // for transient failures: connection reset / timeout, 429, 5xx.
        'retries' => env('OPENAI_RETRIES', 3),
        'retry_delay' => env('OPENAI_RETRY_DELAY', 5),
        // Explicit output budget for every model. Empty = pick from output_token_limits below.
        'max_output_tokens' => env('OPENAI_MAX_OUTPUT_TOKENS'),
        // Default output budget by model-name prefix (first matching prefix wins, then 'default').
        // gpt-4o rejects anything above 16384. Reasoning tokens count against this budget on
        // gpt-5 / o-series models, and a full takeoff with derivations needs 20k+.
        'output_token_limits' => [
            'gpt-4o' => 16000,
            'default' => 64000,
        ],
        // 'low' | 'medium' | 'high' for o-series / gpt-5 models. Empty = reasoning_effort_default on
        // reasoning models (gpt-5*, o*), nothing on gpt-4o (which rejects the parameter).
        'reasoning_effort' => env('OPENAI_REASONING_EFFORT', ''),
        'reasoning_effort_default' => env('OPENAI_REASONING_EFFORT_DEFAULT', 'high'),
        // Sampling temperature for non-reasoning models (gpt-4o, gpt-4.1). 0 = most repeatable takeoff.
        // Empty = omit. Reasoning models reject temperature, so it is never sent to them.
        'temperature' => env('OPENAI_TEMPERATURE', '0'),
        // Independent passes of the same PDF: 1 (default, the plain single-pass flow) or 3. With 3,
        // TakeoffConsensus merges the passes' FACTS (median geometry and traced totals, one base
        // item list, gap-fill lines, median EA counts); every pass is billed. Any value above 1 = 3.
        // Passes run concurrently unless consensus_parallel is false.
        'consensus_runs' => env('TAKEOFF_CONSENSUS_RUNS', 1),
        'consensus_parallel' => env('TAKEOFF_CONSENSUS_PARALLEL', true),
        // Extra OpenAI calls allowed to fix quantities that fail the geometry sanity checks.
        // Each pass re-reads the PDF (billed again) and can take as long as the first call. 0 disables.
        'review_passes' => env('TAKEOFF_REVIEW_PASSES', 1),
        // What the model is asked to take off.
        //   price_book (default): the contractor's price book IS the scope. One line per code the
        //                         drawings require, quantity in the code's unit, nothing a matched code
        //                         already includes (its description says what it bundles), no LS
        //                         allowances. Work with no code is listed unmatched for review only.
        //                         Falls back to "full" when the company has no codes.
        //   full:                 the exhaustive checklist takeoff (every scope, allowances, budgets).
        'takeoff_scope' => env('TAKEOFF_SCOPE', 'price_book'),
        // How many of the company's codes are shown to the model. 0 = none. The whole price book must
        // be visible or the model re-invents (and re-prices) the codes it cannot see.
        'max_codes_in_prompt' => env('TAKEOFF_MAX_CODES_IN_PROMPT', 2000),
        // Characters of each code's description sent with it ("what this code includes"). 0 = omit.
        'code_description_chars' => env('TAKEOFF_CODE_DESCRIPTION_CHARS', 200),
        // Codes that earlier AI transfers created (takeoff_items.code_generated) carry the AI's market
        // prices, not the contractor's. true (default) keeps them out of the prompt and of the matcher,
        // so a later run cannot "match" them as if they were the contractor's own codes.
        'hide_generated_codes' => env('TAKEOFF_HIDE_GENERATED_CODES', true),
        'fuzzy_match_threshold' => env('TAKEOFF_FUZZY_MATCH_THRESHOLD', 0.86),
        // Items at or above this confidence are auto-approved when auto_apply=1 and by
        // /generate-estimate. Allowances (is_assumption) are capped at 0.4, so they are held for review.
        'auto_apply_min_confidence' => env('TAKEOFF_AUTO_APPLY_MIN_CONFIDENCE', 0.5),
        // false (default): an item with no price-book code is NOT transferred and no code is created;
        // it is reported back (transfer.unmatched) and left pending so the contractor can map it to a
        // code or skip it. true: the old behaviour, a new code is created from the AI's suggested
        // name and market prices. Any transfer request can override with create_codes=1.
        'create_codes' => env('TAKEOFF_CREATE_CODES', false),
        'takeoff_disk' => env('TAKEOFF_DISK', 'local'),
        // false = analyze inside the HTTP request (no worker needed); true = push ProcessTakeoffProject on the queue.
        'use_queue' => env('TAKEOFF_USE_QUEUE', false),
        'store_raw_response' => env('TAKEOFF_STORE_RAW_RESPONSE', true),
        // Save every OpenAI call (prompt, raw answer, tokens, timing) to the openai_logs table.
        'log_calls' => env('OPENAI_LOG_CALLS', true),
        'log_max_body' => env('OPENAI_LOG_MAX_BODY', 1048576),
    ],

    // Request/response logging for routes carrying the "api.log" middleware (api_logs table).
    'api_log' => [
        'enabled' => env('API_LOG_ENABLED', true),
        // Max bytes stored per request/response body; larger bodies are truncated.
        'max_body' => env('API_LOG_MAX_BODY', 65536),
    ],

];
