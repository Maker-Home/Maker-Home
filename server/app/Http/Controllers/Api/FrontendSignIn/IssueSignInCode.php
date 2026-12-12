<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignIn;

use App\Http\Requests\FrontendSignIn\IssueSignInCodeRequest;
use App\Http\Resources\FrontendSignIn\SignInCode;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\ClientService;
use App\Services\SignIn\FrontendCodes;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\SignIn\IssuedSignInCode;

/**
 * Give a signed-in browser its one-time code (docs/design.md API-13, API-14, D167, D199): the code the
 * authorization address would send back to a client, which the first-party frontend exchanges at the token
 * address, with the verifier of its challenge, for the person's token, as any client does.
 *
 * The browser is the one the stated handle names, and it must be signed in to a sign-in session that is
 * live now: after a password alone, where a second factor is still to be given, it is not. A person
 * suspended or merged away since is answered the same. The code is for the client the frontend's key
 * names, and for no other: no client is sent, and a return address that client did not register is
 * refused, as is every code for a client removed, whether it was removed before the call or while it was
 * answered. The challenge must be made with SHA-256. The answer says too whether the person is to be led
 * to set up a second factor first.
 */
final readonly class IssueSignInCode
{
    /**
     * @param  FrontendCodes  $codes  Issues the code for a signed-in browser.
     * @param  IntegrationKeyService  $keys  The key the call came through, with the client it names.
     * @param  ClientService  $clients  That client.
     */
    public function __construct(
        private FrontendCodes $codes,
        private IntegrationKeyService $keys,
        private ClientService $clients,
    ) {}

    /**
     * Issue it.
     *
     * @param  IssueSignInCodeRequest  $request  The return address and the challenge, on the browser's session.
     * @return SignInCode|Refusal A refusal with code `signInNeeded` when the browser is not signed in to a
     *                            live sign-in session; `returnAddressRefused` for an address the key's client
     *                            did not register, or a client removed; `invalidArgument` naming `codeChallenge` for a challenge that is
     *                            not one made with SHA-256.
     */
    public function __invoke(IssueSignInCodeRequest $request): SignInCode|Refusal
    {
        $client = $this->clientOf($request);
        if ($client === null) {
            return FrontendCodes::returnAddressRefused('The key\'s client is no longer registered.');
        }
        $issued = $this->codes->issue($client, $request->redirectUri(), $request->codeChallenge());

        return $issued instanceof IssuedSignInCode ? SignInCode::of($issued) : $issued;
    }

    /**
     * The client the frontend's key names, which the first-party step found registered for this call;
     * null where it, or the key, was removed since the step found it, which the answer treats as a client
     * that is removed.
     *
     * @param  IssueSignInCodeRequest  $request  The call.
     */
    private function clientOf(IssueSignInCodeRequest $request): ?Client
    {
        $keyId = Caller::of($request)->integrationKeyId;
        $clientId = $keyId === null ? null : $this->keys->find($keyId->value)?->client_id;

        return $clientId === null ? null : $this->clients->find($clientId);
    }
}
