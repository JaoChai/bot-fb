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

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'openrouter' => [
        'api_key' => env('OPENROUTER_API_KEY'),
        // Singapore proxy (staging): when set, X-Proxy-Secret rides along on every
        // OpenRouter call via OpenRouterCredentials::authHeaders(). Unset (Railway)
        // = direct openrouter.ai, byte-identical headers.
        'proxy_secret' => env('OPENROUTER_PROXY_SECRET'),
        'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
        'site_url' => env('OPENROUTER_SITE_URL', env('APP_URL')),
        'site_name' => env('OPENROUTER_SITE_NAME', env('APP_NAME', 'BotFacebook')),
        'timeout' => env('OPENROUTER_TIMEOUT', 45),
        // Decisions API (Support Router / Luna Decisions): B1 sets config only; B2 consumes it.
        'decisions_url' => env('OPENROUTER_DECISIONS_URL', 'https://openrouter.ai/api/alpha/decisions'),
        'support_router_threshold' => (float) env('SUPPORT_ROUTER_THRESHOLD', 0.7),
        'support_router_timeout' => (int) env('SUPPORT_ROUTER_TIMEOUT', 5),
        // LK2 shadow measurement: when true, the Decisions pool asks the "does this
        // message need the knowledge base?" question in two variants (kb / kb_ctx)
        // and records kb_score / kb_ctx_score in messages.metadata.support_router.
        // Nothing reads them — reply path unchanged. Off (default) = two requests.
        'support_router_kb_shadow' => (bool) env('SUPPORT_ROUTER_KB_SHADOW', false),
        // medium=60 ให้ reasoning models (เช่น luna) มี headroom ใต้เพดาน LINE loading 60s; high=90 (LINE loading ตันที่ 60s อยู่แล้ว)
        'effort_timeouts' => [
            'low' => (int) env('OPENROUTER_TIMEOUT_LOW', 45),
            'medium' => (int) env('OPENROUTER_TIMEOUT_MEDIUM', 60),
            'high' => (int) env('OPENROUTER_TIMEOUT_HIGH', 90),
        ],
        'high_effort_max_tokens' => (int) env('OPENROUTER_HIGH_EFFORT_MAX_TOKENS', 8000),
        'intent_timeout' => (int) env('OPENROUTER_INTENT_TIMEOUT', 20),
        'max_tokens' => env('OPENROUTER_MAX_TOKENS', 4096),
        // Provider preferences for routing optimization (OpenRouter Best Practice)
        'provider_preferences' => [
            // Max acceptable latency in seconds (null = no preference)
            'preferred_max_latency' => env('OPENROUTER_MAX_LATENCY'),
            // Min tokens per second throughput (null = no preference)
            'preferred_min_throughput' => env('OPENROUTER_MIN_THROUGHPUT'),
            // Data collection policy: 'allow' or 'deny'
            'data_collection' => env('OPENROUTER_DATA_COLLECTION', 'deny'),
        ],
    ],

    'line' => [
        'channel_id' => env('LINE_CHANNEL_ID'),
        'channel_secret' => env('LINE_CHANNEL_SECRET'),
        'channel_access_token' => env('LINE_CHANNEL_ACCESS_TOKEN'),
    ],

    'facebook' => [
        'app_id' => env('FACEBOOK_APP_ID'),
        'app_secret' => env('FACEBOOK_APP_SECRET'),
        'graph_version' => env('FACEBOOK_GRAPH_VERSION', 'v21.0'),
    ],

    'embeddings' => [
        'model' => env('EMBEDDING_MODEL', 'openai/text-embedding-3-small'),
        'dimensions' => env('EMBEDDING_DIMENSIONS', 1536),
        'chunk_size' => env('EMBEDDING_CHUNK_SIZE', 500),
        'chunk_overlap' => env('EMBEDDING_CHUNK_OVERLAP', 50),
        'relevance_threshold' => env('EMBEDDING_RELEVANCE_THRESHOLD', 0.7),
    ],

    'telegram_alert' => [
        'secret' => env('TELEGRAM_ALERT_WEBHOOK_SECRET'),
    ],

    'jina' => [
        'api_key' => env('JINA_API_KEY'),
        'base_url' => env('JINA_BASE_URL', 'https://api.jina.ai/v1'),
        'rerank_model' => env('JINA_RERANK_MODEL', 'jina-reranker-v2-base-multilingual'),
        'timeout' => env('JINA_TIMEOUT', 30),
    ],

];
