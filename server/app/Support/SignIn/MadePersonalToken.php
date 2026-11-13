<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Models\SignIn\SignInSession;

/**
 * A personal token just made (docs/design.md API-18): its session, which is its record, and the token
 * itself, which is shown this once and kept nowhere.
 */
final readonly class MadePersonalToken
{
    /**
     * @param  SignInSession  $session  The personal token's session; its public id is the token's id.
     * @param  string  $token  The token.
     */
    public function __construct(
        public SignInSession $session,
        #[\SensitiveParameter] public string $token,
    ) {}
}
