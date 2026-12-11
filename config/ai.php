<?php

declare(strict_types=1);

return [
    'default' => env('AI_DRIVER', 'mock'),

    'default_monthly_token_limit' => (int) env('AI_DEFAULT_MONTHLY_TOKEN_LIMIT', 500000),

    'timeout' => (int) env('AI_TIMEOUT_SECONDS', 30),

    'drivers' => [
        'gemini' => [
            'api_key' => env('GEMINI_API_KEY'),
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
            'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        ],

        'openai_compatible' => [
            'api_key' => env('OPENAI_API_KEY'),
            'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
            'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        ],

        'mock' => [
            'model' => env('AI_MOCK_MODEL', 'mock-deterministic-v1'),
        ],
    ],

    'features' => [
        'fraud_scoring',
        'ocr_document',
        'command_bar',
        'policy_draft',
    ],
];
