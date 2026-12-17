<?php

return [

    'hero_sms' => [
        'base_url' => env('HERO_SMS_BASE_URL', 'https://hero-sms.com/stubs/handler_api.php'),
        'api_key' => env('HERO_SMS_API_KEY'),
        'mode' => env('HERO_SMS_MODE'),
        'use_mock' => env('HERO_SMS_USE_MOCK', true),
        'timeout' => env('HERO_SMS_TIMEOUT', 30),
        'retry_attempts' => env('HERO_SMS_RETRY_ATTEMPTS', 3),
        'reseller_enabled' => env('HERO_SMS_RESELLER_ENABLED', false),
        'reseller_param' => env('HERO_SMS_RESELLER_PARAM', 'userId'),
    ],

    'textverified' => [
        // TextVerified API v2 — REST/JSON, bearer auth. The bearer token
        // is generated from X-API-KEY + X-API-USERNAME (account email)
        // via POST /api/pub/v2/auth and cached for its documented life.
        'enabled' => env('TEXTVERIFIED_ENABLED', false),
        'api_key' => env('TEXTVERIFIED_API_KEY'),
        'username' => env('TEXTVERIFIED_EMAIL'),
        'base_url' => env('TEXTVERIFIED_BASE_URL', 'https://www.textverified.com'),
        'mode' => env('TEXTVERIFIED_MODE', 'production'), // mock | production
        'timeout' => env('TEXTVERIFIED_TIMEOUT', 30),
    ],

    'fapshi' => [
        // sandbox | live — maps to sandbox.fapshi.com / live.fapshi.com
        'mode' => env('FAPSHI_MODE', 'sandbox'),
        'api_user' => env('FAPSHI_API_USER'),
        'api_key' => env('FAPSHI_API_KEY'),
        'use_mock' => env('FAPSHI_USE_MOCK', true),
        'timeout' => env('FAPSHI_TIMEOUT', 30),
        // Mobile-money number that receives owner-authorized Njangi payouts
        'payout_phone' => env('FAPSHI_PAYOUT_PHONE'),
    ],

    'whatsapp' => [
        // Floating "chat with us" button target — the community group invite.
        'group_url' => env('WHATSAPP_GROUP_URL', 'https://chat.whatsapp.com/C8nH3ePfWV0AORciaxTuMD'),
    ],

    'webpush' => [
        // VAPID keys for browser push notifications.
        // Generate: php artisan tinker --execute="var_export(\Minishlink\WebPush\VAPID::createVapidKeys())"
        'subject' => env('VAPID_SUBJECT', env('APP_URL')),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
    ],

];