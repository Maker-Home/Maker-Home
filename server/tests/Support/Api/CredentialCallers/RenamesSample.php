<?php

declare(strict_types=1);

namespace Tests\Support\Api\CredentialCallers;

use App\Models\People\Person;
use App\Services\SignIn\PersonalTokenService;

/**
 * A caller of the census of credential changes that calls more often than its row says, for the census's
 * own test: it makes a personal token twice through a parameter. It is never run.
 */
final readonly class RenamesSample
{
    /**
     * Make two tokens for a person.
     *
     * @param  PersonalTokenService  $tokens  Makes personal tokens.
     * @param  Person  $person  The person.
     */
    public function rename(PersonalTokenService $tokens, Person $person): void
    {
        $tokens->make($person, 'first', '192.0.2.1');
        $tokens->make($person, 'second', '192.0.2.1');
    }
}
