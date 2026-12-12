<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * End one sign-in session of the person (docs/design.md SEC-21, SEC-19): every token issued under it
 * ends at once, and the frontend's copy with it.
 *
 * Ending the session the call's own token belongs to is signing out (SEC-21): the session is recorded
 * as signed out, and the browser it was made in is no longer signed in at the sign-in pages, so the
 * authorization address sends it to sign in again. A client signs a person out by reading the current
 * token's session (readCurrentToken) and ending it here. Ending any other is recorded as ended by the
 * person, or, when the caller is not the person the path names, as ended by an admin (API-18).
 */
final readonly class EndSignInSession
{
    /**
     * @param  SignInSessionRepository  $sessions  The sessions.
     */
    public function __construct(private SignInSessionRepository $sessions) {}

    /**
     * End it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     * @param  SignInSession  $signInSessionId  A live session of that person.
     */
    public function __invoke(Request $request, Person $personId, SignInSession $signInSessionId): null
    {
        $caller = Caller::of($request);
        $reason = match (true) {
            $caller->signInSessionId?->value === $signInSessionId->public_id => SignInSessionEnd::SignedOut,
            $caller->personId?->value === $personId->public_id => SignInSessionEnd::EndedByPerson,
            default => SignInSessionEnd::EndedByAdmin,
        };
        $this->sessions->end($signInSessionId, $reason);

        return null;
    }
}
