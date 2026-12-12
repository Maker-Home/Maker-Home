<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\Integrations\HttpMethod;
use App\Support\Integrations\OwnServiceResponse;
use App\Support\Refusal;

/**
 * The one way the server calls a service of the system's own arrangement, its search engine
 * (docs/design.md SEC-65, OPS-6): a service that runs beside the server on a network of the system's own
 * and reaches nothing else. A call to it is not a call out, and this is no way out.
 *
 * At every call it checks, and refuses with `addressRefused`, an address that is not http or https,
 * carries a user or a password, names a host the environment does not name as one of the system's own
 * (the search engine's, from `MH_SEARCH_HOSTNAME` and `MH_SEARCH_PORT`), or on another port than the
 * environment gives it, whose host does not resolve, or that resolves to any address that is global, so
 * that a service named by mistake as the system's own still reaches nothing outside. A name is compared, never an address: an address, or another name, that
 * leads to the same place as a service of the system's own is refused all the same. It then connects to
 * the address it checked and to no other, verifies the certificate of an https address, follows no
 * redirect, and gives up past the time it is given and past a size limit of its own.
 */
interface OwnServiceHttp
{
    /** The most bytes an answer may have: a page of what a service holds, never more. */
    public const int MAX_ANSWER_BYTES = 67_108_864;

    /**
     * Whether an address may be called now, as a call would check it.
     *
     * @param  string  $address  The address, as it was given.
     * @return true|Refusal A refusal with code `addressRefused`, saying why.
     */
    public function check(string $address): true|Refusal;

    /**
     * Make one call.
     *
     * @param  HttpMethod  $method  The method.
     * @param  string  $address  The address, as it was given.
     * @param  array<string, string>  $headers  The headers, by name.
     * @param  ?string  $body  The body, exactly as it is to be sent; null for none.
     * @param  int  $timeoutSeconds  The seconds the call may take, connecting included, from 1.
     * @return OwnServiceResponse|Refusal How the service answered, or that it gave no whole answer; a refusal
     *                                    with code `addressRefused` for an address it may not call, or for
     *                                    an answer that is a redirect, which is not followed.
     */
    public function send(HttpMethod $method, string $address, array $headers = [], ?string $body = null, int $timeoutSeconds = 10): OwnServiceResponse|Refusal;
}
