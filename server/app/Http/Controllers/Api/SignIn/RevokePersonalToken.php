<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\PersonalTokenService;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Revoke a personal token (docs/design.md API-18, POR-16): it stops working at once, and its person is
 * told when the caller is not them, and whether a person or an integration key revoked it.
 */
final readonly class RevokePersonalToken
{
    /**
     * @param  PersonalTokenService  $tokens  The personal tokens.
     */
    public function __construct(private PersonalTokenService $tokens) {}

    /**
     * Revoke it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     * @param  SignInSession  $personalTokenId  A live personal token of that person.
     */
    public function __invoke(Request $request, Person $personId, SignInSession $personalTokenId): null
    {
        $this->tokens->revoke($personId, $personalTokenId, Caller::of($request)->personId);

        return null;
    }
}
