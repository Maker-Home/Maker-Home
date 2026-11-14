<?php

/*
 * What the tests of the sandbox group (mh test sandbox) call providers' own test systems with: for each
 * provider, by its name, one JSON object holding its settings and what its test sends to, or null when
 * none is given, and that provider's sandbox tests are skipped. Never set in a running server, which reads
 * no provider's settings from here (docs/design.md INT-6); only for a person running those tests on
 * purpose, with an account of the provider's own test system.
 */

declare(strict_types=1);

return [
    'AffiniPay' => env('MH_SANDBOX_AFFINI_PAY'),
    'PayPal' => env('MH_SANDBOX_PAY_PAL'),
    'SesEmail' => env('MH_SANDBOX_SES_EMAIL'),
    'Slack' => env('MH_SANDBOX_SLACK'),
    'Square' => env('MH_SANDBOX_SQUARE'),
];
