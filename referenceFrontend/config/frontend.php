<?php

/*
 * What the frontend needs to reach the server, from its own short environment block (docs/design.md
 * OPS-20, OPS-21, API-17). Each value is read here and nowhere else; a value that is missing stops the
 * first request that needs it, never the process at start, so the public pages and the checks run
 * without the server's credentials (App\Support\FrontendWiring).
 *
 * - MH_API_URL: the API's address as the frontend reaches it.
 * - MH_FRONTEND_KEY: the frontend's integration key, sent on every call (API-17).
 * - MH_CLIENT_ID, MH_CLIENT_SECRET: the frontend as a registered client, shown only at the token address.
 * - MH_SOURCE_URL: the address of the source the footer of every page links to (POR-17).
 * - MH_FRONT_ADDRESS_HEADER: the header the front puts a person's address in, believed only on the
 *   connector's own listener; empty, no header is believed (SEC-54).
 * - MH_FRONT_SCHEME_HEADER: the header the front states the scheme a browser reached it by in, read only
 *   on the connector's own listener; a request it does not state came over HTTPS is sent to the https
 *   address (SEC-18). Empty, it is X-Forwarded-Proto.
 * - MH_FRONTEND_ORIGINS: the frontend's own addresses, separated by commas, such as
 *   https://members.example.org. A call that only a first-party frontend may make states the one the
 *   browser used where it is on the list, and otherwise the first, never the Host of a request (API-17).
 * - MH_ASK_REAUTHENTICATION: true where the server asks a reauthentication of the operations that
 *   declare one, so the dialog may be drawn ahead of its refusal; off where it is not set, by the project
 *   lead's word, for now (App\Services\Admin\Reauthentications).
 * - MH_DEV_BAR: `off` where no person's development bar is drawn until they turn it on in Preferences,
 *   whatever the environment's name, as the browser stage has it; anything else, or not set, leaves the
 *   start to the environment (docs/design.md section 5.4; App\Services\DevBar\DevBarChoice).
 * - MH_FRONTEND_CONCURRENCY: the most calls to the API a request has in flight at once when it sends
 *   several reads together (App\ApiClient\ApiPool): a round is sent as one sliding window of this many,
 *   each of the rest going as soon as one is answered. The install works it out from the server's number
 *   of workers (production/serverWorkers.sh); it has no built-in value, and one that is not a whole number
 *   above nought stops every request at boot (App\Providers\ApiServiceProvider).
 *
 * Four numbers of time, in seconds, which are wiring and not the environment's. The web server's limit
 * is how long it waits for the frontend's answer (`fastcgi_read_timeout` in dev/site.conf and
 * production/site.conf.template, which the server's tests of those files hold to this number); the lock
 * on a browser's session is reckoned from it (config/session.php). The request's deadline ends every
 * call a request makes to the server before the web server gives up, since PHP runs on after it has:
 * each call's wait is cut to the time left, and past it a call is answered as unavailable without being
 * made (App\Services\Api\RequestDeadline). The token address's wait is longer than the server lets a
 * request run (its `requestTimeLimitSeconds` setting, 30 by default; the server's tests hold this number
 * above that default), so a renewal is always answered with its tokens or with its rollback, never cut
 * off after the server has committed it: a renewal value kept after that would be presented again and
 * read as copied (API-15). A renewal is tried only while the request has that long left. A write to
 * the API (any method but GET) waits as long, for the same reason: it is never cut off by the deadline,
 * it is made only while the request has its whole wait left, and one sent and not answered is said to
 * have perhaps gone through, never to be tried again (App\Services\Api\HttpApiTransport).
 *
 * Three numbers bound what a development site keeps of its calls to the API for the development bar to
 * open (docs/design.md D275, R665; App\Services\Api\KeptApiCalls), and are wiring too: the most bytes of
 * a body that are kept, the most calls kept for one browser's session, the oldest dropped first, and the
 * minutes each is kept. A site that is not a development site keeps nothing, whatever they say.
 */

declare(strict_types=1);

$read = static function (string $variableName): string {
    $value = env($variableName);

    return is_string($value) ? $value : '';
};

return [
    'api_url' => $read('MH_API_URL'),
    'frontend_key' => $read('MH_FRONTEND_KEY'),
    'client_id' => $read('MH_CLIENT_ID'),
    'client_secret' => $read('MH_CLIENT_SECRET'),
    'source_url' => $read('MH_SOURCE_URL'),
    'front_address_header' => $read('MH_FRONT_ADDRESS_HEADER'),
    'front_scheme_header' => $read('MH_FRONT_SCHEME_HEADER'),
    'frontend_origins' => $read('MH_FRONTEND_ORIGINS'),
    'ask_reauthentication' => filter_var(env('MH_ASK_REAUTHENTICATION', false), FILTER_VALIDATE_BOOL),
    'dev_bar_off_from_the_start' => $read('MH_DEV_BAR') === 'off',
    'web_server_limit_seconds' => 60,
    'request_deadline_seconds' => 50,
    'token_address_wait_seconds' => 35,
    'write_wait_seconds' => 35,
    'api_pool_concurrency' => $read('MH_FRONTEND_CONCURRENCY'),
    'dev_bar_body_most_bytes' => 262_144,
    'dev_bar_calls_kept' => 100,
    'dev_bar_minutes_kept' => 30,
];
