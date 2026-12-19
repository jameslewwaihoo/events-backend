<?php

return [
    'garden' => ['key' => env('GARDEN_KEY')],

    'invitation' => [
        'web_url' => env('INVITATION_WEB_URL'),
    ],

    'rsvp_resend' => [
        'api_key' => env('RESEND_API_KEY'),
        'from_address' => env('RSVP_EMAIL_FROM_ADDRESS'),
        'template_id' => env('RESEND_RSVP_TEMPLATE_ID'),
        'chinese_template_id' => env('RESEND_RSVP_CHINESE_TEMPLATE_ID'),
    ],

    'rsvp_whatsapp' => [
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'api_key' => env('TWILIO_API_KEY'),
        'api_secret' => env('TWILIO_API_SECRET'),
        'messaging_service_sid' => env('TWILIO_WHATSAPP_MESSAGING_SERVICE_SID'),
        'content_sid' => env('TWILIO_RSVP_CONTENT_SID'),
        'chinese_content_sid' => env('TWILIO_RSVP_CHINESE_CONTENT_SID'),
        'attending_content_sid' => env('TWILIO_RSVP_ATTENDING_CONTENT_SID'),
        'chinese_attending_content_sid' => env('TWILIO_RSVP_CHINESE_ATTENDING_CONTENT_SID'),
        'declined_content_sid' => env('TWILIO_RSVP_DECLINED_CONTENT_SID'),
        'chinese_declined_content_sid' => env('TWILIO_RSVP_CHINESE_DECLINED_CONTENT_SID'),
    ],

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

];
