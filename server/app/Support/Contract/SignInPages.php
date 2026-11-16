<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\SignInPages\SecondFactor\AgainRequest;
use App\Providers\SignInServiceProvider;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignInPages\SignInPagesAddresses;

/**
 * The addresses a client sends a person to, which are not operations (docs/design.md API-13, API-14):
 * the two addresses of the OAuth 2 standard, where a client gets and renews a person's token, and the
 * server's own sign-in pages. The contract carries them as its root block `x-signInPages`, and this is
 * the one place they are declared. A page's `address` is a path, or the name of the field an operation
 * answers it in; its `returnsTo` is the name of the parameter that holds the address it returns to. Words
 * about either are in `note`, so rewording them changes no value a client depends on.
 */
final class SignInPages
{
    /** Each address, with what it is for, what it takes and what it gives back. */
    public const array PAGES = [
        'signIn' => [
            'address' => '/'.SignInServiceProvider::AUTHORIZATION_ADDRESS,
            'purpose' => 'A client sends the person\'s browser here to sign in (API-14, step 1). A browser that is not signed in at the server is shown the sign-in page first. A browser already signed in is not asked again.',
            'query' => [
                'response_type' => 'Always `code`.',
                'client_id' => 'The id of the registered client.',
                'redirect_uri' => 'The address to return to. It must be one the client registered, exactly.',
                'code_challenge' => 'The one-way fingerprint of the client\'s random secret: the base64url of its SHA-256 (RFC 7636).',
                'code_challenge_method' => 'Always `S256`.',
                'state' => 'A random value of the client\'s, which ties the answer to this request.',
                'scope' => '`'.TokenScope::Everything->value.'`.',
            ],
            'returnsTo' => 'redirect_uri',
            'returns' => [
                'code' => 'The one-time code. It works once, within ten minutes, and only for that client and that secret. The client exchanges it at the token address.',
                'state' => 'The value the client sent.',
            ],
        ],
        'token' => [
            'address' => '/'.SignInServiceProvider::TOKEN_ADDRESS,
            'purpose' => 'The client exchanges the code for the person\'s token, and later renews it, as OAuth 2 says (RFC 6749 sections 4.1.3 and 6, RFC 7636). The request is form-encoded: `grant_type` `authorization_code` with `code`, `redirect_uri`, `client_id`, `client_secret` and `code_verifier`; or `grant_type` `refresh_token` with `refresh_token`, `client_id` and `client_secret`. A frontend also sends its key in `MH-Integration-Key` and the browser\'s address in `MH-Caller-Address`, and the limit here is counted by the address stated, where that key may state one, and otherwise by the connection\'s (API-17, R109). A key that is not live is answered `invalid_client`. A refusal here is OAuth\'s (`error`, `error_description`), not this API\'s envelope. This address is not an operation of the API and carries none of an operation\'s declarations.',
            'returns' => [
                'token_type' => 'Always `Bearer`.',
                'expires_in' => 'Seconds until the token ends.',
                'access_token' => 'The person\'s token.',
                'refresh_token' => 'The renewal value. It is replaced at each renewal, and an old one presented again ends the sign-in session.',
            ],
        ],
        'signInAndSecurity' => [
            'address' => SignInPagesAddresses::SECURITY,
            'purpose' => 'A client sends a signed-in person here to change what touches how they sign in. A person changes their own password, second factor and sign-in address here and nowhere else (POR-16, MEM-21, SEC-2).',
            'query' => [
                'client' => 'The id of the registered client.',
                'returnAddress' => 'The address to return to. It must be one the client registered, exactly.',
            ],
            'returnsTo' => 'returnAddress',
        ],
        'reauthentication' => [
            'address' => 'reauthenticationAddress',
            'purpose' => 'A client sends the person here to give a reauthentication for one operation (SEC-59). The page says in the server\'s own words what is about to be done.',
            'returnsTo' => 'returnAddress',
            'note' => 'The address is the reauthenticationAddress that requestReauthentication answers, and the page returns to the returnAddress given to requestReauthentication, with its state. A browser that was not signed in at the server to the sign-in session that asked comes back with the state and `error=signInNeeded`, and no reauthentication is given: the client ends its own sign-in, signs the person in again and asks again.',
        ],
        'secondFactorAgain' => [
            'address' => SecondFactorPagesAddresses::AGAIN,
            'purpose' => 'A client sends a signed-in person here when a call was refused as `secondFactorNeeded` (SEC-21). The person gives their second factor, it is recorded on the sign-in session the browser holds, and the role\'s powers are live again. A person who holds a role and has no second factor sets one up first (SEC-2).',
            'query' => [
                'client' => 'The id of the registered client.',
                'returnAddress' => 'The address to return to. It must be one the client registered, exactly.',
                'state' => 'A random value of the client\'s, '.AgainRequest::LEAST_STATE.' to '.AgainRequest::GREATEST_STATE.' characters, sent back with the browser.',
            ],
            'returnsTo' => 'returnAddress',
            'note' => 'The page returns with the state. It returns with `error=signInNeeded` as well, and nothing proven, where the browser was not signed in at the sign-in pages.',
        ],
    ];
}
