<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\PersonalTokenService;

/**
 * Revoke a personal token (docs/design.md API-18, POR-16): it stops working at once.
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
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     * @param  SignInSession  $personalTokenId  A live personal token of that person.
     */
    public function __invoke(Person $personId, SignInSession $personalTokenId): null
    {
        $this->tokens->revoke($personalTokenId);

        return null;
    }
}
