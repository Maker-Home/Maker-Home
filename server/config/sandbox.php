<?php

/*
 * What the tests of the sandbox group (mh test sandbox) call the outside systems' own test systems with: for each
 * plugin, by its name, one JSON object holding its settings and what its test sends to, or null when
 * none is given, and that plugin's sandbox tests are skipped. Never set in a running server, which reads
 * no plugin's settings from here (docs/design.md INT-6); only for a person running those tests on
 * purpose, with an account of the outside system's own test system.
 */

declare(strict_types=1);

return [
    'AffiniPay' => env('MH_SANDBOX_AFFINI_PAY'),
    'GoogleCalendar' => env('MH_SANDBOX_GOOGLE_CALENDAR'),
    'PayPal' => env('MH_SANDBOX_PAY_PAL'),
    'SesEmail' => env('MH_SANDBOX_SES_EMAIL'),
    'Slack' => env('MH_SANDBOX_SLACK'),
    'Square' => env('MH_SANDBOX_SQUARE'),
    'QuickBooks' => env('MH_SANDBOX_QUICKBOOKS'),
    'Turnstile' => env('MH_SANDBOX_TURNSTILE'),
    'Twilio' => env('MH_SANDBOX_TWILIO'),
    'WildApricot' => env('MH_SANDBOX_WILD_APRICOT'),
];
