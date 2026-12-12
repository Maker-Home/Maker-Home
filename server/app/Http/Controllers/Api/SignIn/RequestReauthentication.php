<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Contracts\SignIn\ReauthenticationRepository;
use App\Http\Requests\SignIn\RequestReauthenticationRequest;
use App\Http\Resources\SignIn\ReauthenticationRequest;
use App\Support\Refusal;
use App\Support\SignIn\CurrentAccessToken;

/**
 * Ask for a reauthentication for one operation (docs/design.md SEC-59, API-13, API-15): the client names the
 * operation and the record, and is answered with the page on the sign-in pages to send the person to.
 * The reauthentication is recorded on the sign-in session of the token in use. A personal token needs none,
 * since it stands for one (API-18), and one asked with it can never be given: no browser signs in to its
 * session.
 *
 * The page says what is about to be done in the server's own words, the operation's summary and the
 * records named, and the client has no say in them. A reauthentication asked for an operation that asks each time
 * counts for one call of it, on exactly those records, once; one asked for an operation that asks for a
 * recent reauthentication counts for every such operation for as long as a setting allows.
 */
final readonly class RequestReauthentication
{
    /**
     * @param  ReauthenticationRepository  $reauthentications  The reauthentications.
     */
    public function __construct(private ReauthenticationRepository $reauthentications) {}

    /**
     * Ask for it.
     *
     * @param  RequestReauthenticationRequest  $request  The operation, its path parameters, the return address and the state.
     * @return ReauthenticationRequest|Refusal A refusal with code `noReauthenticationAsked`, `returnAddressRefused` or `invalidArgument`.
     *
     * @throws \LogicException When no token came, which the permission step never lets through.
     */
    public function __invoke(RequestReauthenticationRequest $request): ReauthenticationRequest|Refusal
    {
        $token = CurrentAccessToken::of($request) ?? throw new \LogicException('members.signIn.mine.requestReauthentication is for a person: the permission step refuses a call without a token.');
        $reauthentication = $this->reauthentications->request($token, $request->operationId(), $request->pathParameters(), $request->returnAddress(), $request->state());
        if ($reauthentication instanceof Refusal) {
            return $reauthentication;
        }

        return new ReauthenticationRequest($reauthentication->publicId(), $this->reauthentications->getReauthenticationUrl($reauthentication), $reauthentication->expires_at);
    }
}
