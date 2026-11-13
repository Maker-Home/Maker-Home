<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

/**
 * A personal token just made (docs/design.md API-18): its record, and the token, shown this once and
 * never again.
 */
final readonly class MadePersonalToken
{
    /**
     * @param  PersonalToken  $personalToken  Its record.
     * @param  string  $token  The token.
     */
    public function __construct(
        public PersonalToken $personalToken,
        #[\SensitiveParameter] public string $token,
    ) {}
}
