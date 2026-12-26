<?php

return [
    'huggingface' => [
        'token' => env('HF_TOKEN'),
        'url' => env('AI_URL', 'https://router.huggingface.co/v1/chat/completions'),
        // D17. The provider is pinned so price and data handling do not change under us.
        'model' => env('AI_MODEL', 'deepseek-ai/DeepSeek-V4.1-Flash'),
        'provider' => env('AI_PROVIDER', 'deepinfra'),
        'timeout' => 120,
        'max_output_tokens' => 8000,
    ],

    // US$ per million tokens for the model and provider above. Update together.
    'price' => [
        'input' => (float) env('AI_PRICE_INPUT', 0.14),
        'output' => (float) env('AI_PRICE_OUTPUT', 0.42),
    ],

    'max_characters' => 150_000,           // D8
    'daily_user_limit' => 10,              // D8, per UTC day
    'daily_spend_cap_usd' => (float) env('AI_DAILY_SPEND_CAP_USD', 5), // D18
    'keep_after_fetch_minutes' => 60,      // D19
    'keep_at_most_hours' => 24,            // D19
    'abandoned_after_minutes' => 15,
];
