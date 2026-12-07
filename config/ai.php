<?php

/*
| AI Business Assistant (OpenAI Responses API with function calling).
| The key lives only in .env (OPENAI_API_KEY) and is never sent to the browser.
*/

return [

    'enabled' => (bool) env('AI_ASSISTANT_ENABLED', true),

    'api_key' => env('OPENAI_API_KEY'),
    'base_url' => rtrim(env('OPENAI_BASE_URL', 'https://api.openai.com/v1'), '/'),
    'organization' => env('OPENAI_ORGANIZATION'),

    // A small, inexpensive model with reliable tool calling. Change in .env, e.g. OPENAI_MODEL=gpt-5-nano.
    'model' => env('OPENAI_MODEL', 'gpt-5-mini'),

    // For reasoning models (gpt-5*, o*): minimal | low | medium. Lower = cheaper and faster.
    'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),

    'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 2500),
    'timeout' => (int) env('AI_TIMEOUT', 60),

    // Tool calls the model may make while answering one message.
    'max_tool_rounds' => (int) env('AI_MAX_TOOL_ROUNDS', 8),

    // Conversation memory: the latest messages are sent as they are; older ones are summarised.
    'history_messages' => (int) env('AI_HISTORY_MESSAGES', 16),
    'max_message_chars' => 4000,

    // Rows a lookup tool may return to the model (keeps token use low).
    'max_rows' => 25,

    // Limits. Messages per user per minute and per day; total spend per calendar month (USD).
    'per_minute' => (int) env('AI_REQUESTS_PER_MINUTE', 8),
    'per_day' => (int) env('AI_REQUESTS_PER_DAY', 300),
    'monthly_budget_usd' => (float) env('AI_MONTHLY_BUDGET_USD', 10),

    // Who may use the assistant: "all" active users, or "admin" only.
    'allowed_roles' => env('AI_ALLOWED_ROLES', 'all'),

    // Voice messages: speech-to-text model, longest recording (seconds), and prices for the estimate:
    // [USD per 1M audio input tokens, USD per 1M text output tokens, USD per minute when only the duration is known].
    'voice' => (bool) env('AI_VOICE_ENABLED', true),
    'transcribe_model' => env('OPENAI_TRANSCRIBE_MODEL', 'gpt-4o-mini-transcribe'),
    'max_voice_seconds' => 120,
    'transcribe_prices' => [
        'gpt-4o-mini-transcribe' => [3.00, 5.00, 0.003],
        'gpt-4o-transcribe' => [6.00, 10.00, 0.006],
        'whisper-1' => [0, 0, 0.006],
    ],

    // Unconfirmed record cards expire after this many minutes.
    'action_ttl_minutes' => 120,

    // USD per 1M tokens [input, cached input, output], for the cost estimate.
    // Models not listed use AI_PRICE_INPUT / AI_PRICE_CACHED / AI_PRICE_OUTPUT.
    'prices' => [
        'gpt-5-mini' => [0.25, 0.025, 2.00],
        'gpt-5-nano' => [0.05, 0.005, 0.40],
        'gpt-5' => [1.25, 0.125, 10.00],
        'gpt-4.1-mini' => [0.40, 0.10, 1.60],
        'gpt-4.1-nano' => [0.10, 0.025, 0.40],
        'gpt-4o-mini' => [0.15, 0.075, 0.60],
    ],
    'default_price' => [
        (float) env('AI_PRICE_INPUT', 0.25),
        (float) env('AI_PRICE_CACHED', 0.025),
        (float) env('AI_PRICE_OUTPUT', 2.00),
    ],
];
