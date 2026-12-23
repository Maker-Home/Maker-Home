<?php

declare(strict_types=1);

namespace App\Contracts\Hooks;

use App\Support\Hooks\OutboundResponse;
use App\Support\Refusal;

/**
 * The one way the server calls a piece of hardware inside the building over plain HTTP (SEC-65, HW-7,
 * HW-4): the hook that tells it to read its state, the question whether it is there and will take a key,
 * and the send of a key to a piece whose type says its key is sent.
 *
 * A plugin never holds it, and every other call out goes through {@see OutboundHttp}. It refuses with
 * `addressRefused`, when an address is saved and again at every call, an address that is not `http://`, an
 * IP address written as such, a port from 1024 to 65535 and the path `/hook` or `/setUp`, with no user,
 * password, query or fragment; whose IP address is loopback, link-local, multicast or unspecified; or that
 * is outside the setting `buildingNetworkRanges`, an empty list holding nothing. It follows no redirect,
 * gives up past half a second to connect and the seconds it is given in all, and past the size limit of
 * every call out.
 */
interface BuildingHttp
{
    /**
     * Whether an address may be called now, as a call would check it.
     *
     * @return true|Refusal A refusal with code `addressRefused`, saying why.
     */
    public function check(string $url): true|Refusal;

    /**
     * Send a body by POST.
     *
     * @param  string  $body  The body, exactly as it is to be sent.
     * @param  array<string, string>  $headers  By name.
     * @param  int  $seconds  How long the whole call may take: three for a hook, more for a piece that checks
     *                        what it was sent before it answers.
     * @return OutboundResponse|Refusal How the address answered, or that it gave no answer in time; a refusal
     *                                  with code `addressRefused` for an address it may not call.
     */
    public function post(string $url, #[\SensitiveParameter] string $body, array $headers, int $seconds = 3): OutboundResponse|Refusal;

    /**
     * Ask an address by GET, with no body.
     *
     * @param  int  $seconds  How long the whole call may take.
     * @return OutboundResponse|Refusal How the address answered, or that it gave no answer in time; a refusal
     *                                  with code `addressRefused` for an address it may not call.
     */
    public function get(string $url, int $seconds): OutboundResponse|Refusal;
}
