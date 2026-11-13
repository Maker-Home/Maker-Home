<?php

/*
 * What the frontend needs to reach the server, from its own short environment block (docs/design.md
 * OPS-20, OPS-21, API-17). Each value is read here and nowhere else; a value that is missing stops the
 * first request that needs it, never the process at start, so the public pages and the checks run
 * without the server's credentials (App\Support\FrontendWiring).
 *
 * - MH_API_URL: the API's address as the frontend reaches it.
 * - MH_SIGN_IN_URL: the server's address as a person's browser reaches it, where the sign-in pages are.
 * - MH_FRONTEND_KEY: the frontend's integration key, sent on every call (API-17).
 * - MH_CLIENT_ID, MH_CLIENT_SECRET: the frontend as a registered client, shown only at the token address.
 * - MH_SOURCE_URL: the address of the source the footer of every page links to (POR-17).
 * - MH_FRONT_ADDRESS_HEADER: the header the front puts a person's address in, believed only on the
 *   connector's own listener; empty, no header is believed (SEC-54).
 */

declare(strict_types=1);

$read = static function (string $variableName): string {
    $value = env($variableName);

    return is_string($value) ? $value : '';
};

return [
    'api_url' => $read('MH_API_URL'),
    'sign_in_url' => $read('MH_SIGN_IN_URL'),
    'frontend_key' => $read('MH_FRONTEND_KEY'),
    'client_id' => $read('MH_CLIENT_ID'),
    'client_secret' => $read('MH_CLIENT_SECRET'),
    'source_url' => $read('MH_SOURCE_URL'),
    'front_address_header' => $read('MH_FRONT_ADDRESS_HEADER'),
];
