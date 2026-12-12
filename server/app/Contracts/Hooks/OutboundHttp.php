<?php

declare(strict_types=1);

namespace App\Contracts\Hooks;

use App\Support\Hooks\OutboundResponse;
use App\Support\Refusal;

/**
 * The one way the server calls an address that came from a setting or from a person (docs/design.md
 * SEC-65): an outgoing webhook's address now, a plugin's settings later. No code calls such an address
 * around it.
 *
 * At every call it checks, and refuses with `addressRefused`, an address that is not HTTPS, carries a user
 * or a password, does not resolve, or resolves to any private, loopback, link-local, reserved or multicast
 * address, unless a setting names its host as an exception. It then connects to the address it checked
 * and to no other, verifies the certificate (nothing turns that off), follows no redirect, and gives up
 * past a time limit and a size limit, both settings.
 */
interface OutboundHttp
{
    /**
     * Whether an address may be called now, as a call would check it.
     *
     * @param  string  $address  The address, as it was given.
     * @return true|Refusal A refusal with code `addressRefused`, saying why.
     */
    public function check(string $address): true|Refusal;

    /**
     * Send a body by POST.
     *
     * @param  string  $address  The address, as it was given.
     * @param  string  $body  The body, exactly as it is to be sent.
     * @param  array<string, string>  $headers  The headers, by name.
     * @return OutboundResponse|Refusal How the address answered, or that it gave no answer in time; a refusal
     *                                  with code `addressRefused` for an address it may not call.
     */
    public function post(string $address, string $body, array $headers): OutboundResponse|Refusal;

    /**
     * Fetch by GET, with the same checks and limits as a POST.
     *
     * @param  string  $address  The address, as it was given.
     * @param  array<string, string>  $headers  The headers, by name.
     * @return OutboundResponse|Refusal How the address answered, with the body of a whole answer, or that it
     *                                  gave none in time or one past the size limit; a refusal with code
     *                                  `addressRefused` for an address it may not call.
     */
    public function get(string $address, array $headers = []): OutboundResponse|Refusal;
}
