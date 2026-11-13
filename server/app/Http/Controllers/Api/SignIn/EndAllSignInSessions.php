<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;

/**
 * Sign the person out everywhere (docs/design.md SEC-21, D177): every browser's sign-in session ends,
 * the one the call was made from included, and every token under each with it. Their personal tokens go
 * on; each is revoked by itself.
 */
final readonly class EndAllSignInSessions
{
    /**
     * @param  SignInSessions  $sessions  The sessions.
     */
    public function __construct(private SignInSessions $sessions) {}

    /**
     * End them.
     *
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     */
    public function __invoke(Person $personId): null
    {
        $this->sessions->endBrowserSessionsOf($personId, SignInSessionEnd::SignedOutEverywhere);

        return null;
    }
}
