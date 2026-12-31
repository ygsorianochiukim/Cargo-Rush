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

    'discord' => [
        'finance_reports' => env('DISCORD_FINANCE_REPORTS', false),
        'manual_daily_funds' => env('DISCORD_MANUAL_DAILY_FUNDS', true),
    ],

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

    'invoice_email' => [
        'webhook_url' => env('INVOICE_EMAIL_WEBHOOK_URL', 'https://n8n.cargorush-logistics.com/webhook/cargomail'),
        'webhook_token' => env('INVOICE_EMAIL_WEBHOOK_TOKEN'),
    ],

    'owner_email' => [
        'transport' => env('OWNER_EMAIL_TRANSPORT', 'mail'),
    ],

    'owner_push' => [
        'access_token' => env('OWNER_EXPO_ACCESS_TOKEN'),
    ],

    'google_maps' => [
        'browser_key' => env('GOOGLE_MAPS_BROWSER_KEY'),
        'map_id' => env('GOOGLE_MAPS_MAP_ID'),
    ],

    'marketing' => [
        'pdftoppm' => env('MARKETING_PDFTOPPM'),
        'ffmpeg' => env('MARKETING_FFMPEG'),
        'facebook_test_page_id' => env('MARKETING_FACEBOOK_TEST_PAGE_ID'),
        'facebook_test_page_token' => env('MARKETING_FACEBOOK_TEST_PAGE_TOKEN'),
        'facebook_test_company_id' => env('MARKETING_FACEBOOK_TEST_COMPANY_ID'),
        'discord_reviewer_id' => env('MARKETING_DISCORD_REVIEWER_ID'),
        'publish_time' => env('MARKETING_PUBLISH_TIME', '09:00'),
        'leads_company_id' => env('MARKETING_LEADS_COMPANY_ID'),
        'quote_url' => env('MARKETING_QUOTE_URL', 'https://www.cargorush-logistics.com/quote'),
        'quote_webhook_token' => env('MARKETING_QUOTE_WEBHOOK_TOKEN'),
        'website_quotation_mailer' => env('MARKETING_WEBSITE_QUOTATION_MAILER'),
        'website_quotation_bounds' => env('MARKETING_WEBSITE_QUOTATION_BOUNDS'),
        'messenger_app_secret' => env('MARKETING_MESSENGER_APP_SECRET'),
        'messenger_verify_token' => env('MARKETING_MESSENGER_VERIFY_TOKEN'),
        'brave_search_key' => env('MARKETING_BRAVE_SEARCH_KEY'),
        'google_places_key' => env('MARKETING_GOOGLE_PLACES_API_KEY'),
        'osm_geocoder_url' => env('MARKETING_OSM_GEOCODER_URL', 'https://nominatim.openstreetmap.org/search'),
        'osm_overpass_url' => env('MARKETING_OSM_OVERPASS_URL', 'https://overpass.private.coffee/api/interpreter'),
        'osm_photon_url' => env('MARKETING_OSM_PHOTON_URL', 'https://photon.komoot.io/api/'),
        'gmail_sent_client_id' => env('MARKETING_GMAIL_SENT_CLIENT_ID'),
        'gmail_sent_client_secret' => env('MARKETING_GMAIL_SENT_CLIENT_SECRET'),
        'gmail_sent_refresh_token' => env('MARKETING_GMAIL_SENT_REFRESH_TOKEN'),
        'outreach_company_id' => env('MARKETING_OUTREACH_COMPANY_ID'),
        'outreach_mailer' => env('MARKETING_OUTREACH_MAILER'),
    ],

    'odometer' => [
        'key' => env('ODOMETER_OPENAI_API_KEY'),
        'model' => env('ODOMETER_OPENAI_MODEL', 'gpt-4.1-mini'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
