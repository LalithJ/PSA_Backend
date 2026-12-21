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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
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

    'deepseek' => [
        'api_key' => env('DEEPSEEK_API_KEY'),
        'base_url' => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'),
        'model' => env('DEEPSEEK_MODEL', 'deepseek-v4-flash'),
        'timeout' => env('DEEPSEEK_TIMEOUT', 60),
        'max_tokens' => env('DEEPSEEK_MAX_TOKENS', 500),
        // 0 = thinking disabled (default, cheap plain text), 1 = thinking enabled.
        // NOTE (N15): reasoning tokens count against max_tokens; with thinking on,
        // the 500-token default can truncate the JSON answer and fail parsing.
        'thinking' => filter_var(env('DEEPSEEK_THINKING', 0), FILTER_VALIDATE_BOOLEAN),
    ],

    'ai' => [
        // Selects the concrete AIProvider implementation. Defaults to DeepSeek.
        'provider' => env('AI_PROVIDER', 'deepseek'),
    ],

];
