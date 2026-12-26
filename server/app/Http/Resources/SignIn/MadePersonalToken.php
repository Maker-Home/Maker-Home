<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Support\Contract\Example;

/**
 * A personal token just made (API-18): its record, and the token, shown this once and
 * never again.
 */
#[Example(['token' => 'mh_pat_Kq7m8sHd3f9a1c2b7d4e5f6071829a3b4c5d6e7f'])]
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
