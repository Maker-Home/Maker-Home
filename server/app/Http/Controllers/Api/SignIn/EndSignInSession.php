<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;

/**
 * End one sign-in session of the person (docs/design.md SEC-21, SEC-19): every token issued under it
 * ends at once, and the frontend's copy with it.
 */
final readonly class EndSignInSession
{
    /**
     * @param  SignInSessions  $sessions  The sessions.
     */
    public function __construct(private SignInSessions $sessions) {}

    /**
     * End it.
     *
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     * @param  SignInSession  $signInSessionId  A live session of that person.
     */
    public function __invoke(Person $personId, SignInSession $signInSessionId): null
    {
        $this->sessions->end($signInSessionId, SignInSessionEnd::EndedByPerson);

        return null;
    }
}
