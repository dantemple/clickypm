<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    // The GitHub App that workspaces install for the GitHub module. See
    // .env.example for how to create one.
    'github' => [
        'app_slug' => env('GITHUB_APP_SLUG'),
        'webhook_secret' => env('GITHUB_WEBHOOK_SECRET'),
    ],

    // Claude answers the questions on the Ask page. Without a key the page
    // says answers aren't set up.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
        // How hard the model works on each answer: low, medium or high.
        'effort' => env('ANTHROPIC_EFFORT', 'medium'),
        // Questions each workspace may ask per day.
        'daily_questions' => env('ASK_DAILY_QUESTIONS', 200),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
