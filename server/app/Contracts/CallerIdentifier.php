<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Who is calling (docs/design.md SSO-13, SSO-14, API-16, API-17): the API layer's first step after
 * routing, and the one place a credential is read.
 *
 * It reads a person's token from `Authorization: Bearer` and an integration key from
 * `MH-Integration-Key` (asking {@see IntegrationKeyVerifier}), either, both or neither, and builds one
 * {@see Caller}. A call with neither is {@see Caller::nobody()}, which is not a refusal: whether the
 * operation needs a credential is the permission step's question. A cookie is never a credential. A
 * provider's outside system calling in is nobody, and neither header is read for it: what it sends there
 * is its own proof, which its provider's code reads (INT-9, SEC-26).
 */
interface CallerIdentifier
{
    /**
     * Identify the caller of one request.
     *
     * @param  Request  $request  The request, as it arrived.
     * @return Caller|Refusal A refusal with code `noCredential` when a credential was sent and is unknown,
     *                        ended or run out.
     */
    public function identify(Request $request): Caller|Refusal;
}
