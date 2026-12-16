<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSignIn;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of asking for the one-time code of a signed-in browser (docs/design.md API-13, API-14): the
 * return address the exchange will name again, and the PKCE challenge made from the verifier the exchange
 * will send. The code is for the client the frontend's key names, so no client is sent.
 */
#[Describes('One of the return addresses the key\'s client registered, exactly as registered. The exchange at the token address names it again.', field: 'redirectUri')]
#[Describes('The PKCE challenge: the SHA-256 digest of the verifier the exchange will send, base64url-encoded with no padding. A value that is not such a digest is refused as invalidArgument, naming this field.', field: 'codeChallenge')]
#[Example(['redirectUri' => 'https://frontend.example.org/sign-in/return', 'codeChallenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM'])]
final class IssueSignInCodeRequest extends ApiRequest
{
    /**
     * The fields. Whether the challenge is truly a digest so encoded is judged where the code is issued,
     * which every caller of that service meets.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'redirectUri' => ['required', 'string', 'max:2000'],
            'codeChallenge' => ['required', 'string', 'size:43', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }

    /**
     * The return address.
     */
    public function redirectUri(): string
    {
        return (string) $this->validated('redirectUri');
    }

    /**
     * The challenge.
     */
    public function codeChallenge(): string
    {
        return (string) $this->validated('codeChallenge');
    }
}
