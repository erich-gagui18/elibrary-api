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

    'ai' => [
        'providers' => env('AI_PROVIDERS', 'groq,gemini'), // tried in this order; only those with a key are used
    ],

    'groq' => [
        'key' => env('GROQ_API_KEY'),
        'model' => env('GROQ_MODEL', 'openai/gpt-oss-120b,openai/gpt-oss-20b'),
        'budget' => (int) env('GROQ_BUDGET', 25), // seconds for one whole question
    ],

    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.8-flash,gemini-3.6-flash'),
        'timeout' => (int) env('GEMINI_TIMEOUT', 35),   // seconds for one request to Google
        'budget' => (int) env('GEMINI_BUDGET', 50),     // seconds for one whole question (all steps)
        'force_ipv4' => (bool) env('GEMINI_FORCE_IPV4', false),
    ],

    'firebase' => [
        // The Web API key of the Firebase project (Project settings > General). It is a public
        // identifier, but keep it in .env anyway so it is easy to change.
        'api_key' => env('FIREBASE_API_KEY'),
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

];