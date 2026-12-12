<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSecurity;

use App\Http\Requests\FrontendSecurity\ChangeOwnPasswordRequest;
use App\Models\People\Person;
use App\Services\SignInPages\PasswordChanges;
use App\Services\SignInPages\SignIns;

/**
 * Change your password (docs/design.md SEC-20, SEC-21, SEC-59, R94, R99). A person changes their own,
 * as the server's own security page changes it, and the first sentence alone is what a person reads in
 * the frontend's dialog that confirms it is them. The new password is judged before the reauthentication is looked at, and a
 * password refused is `invalidArgument` naming `password`, with the reauthentication left to be used. The change asks a
 * reauthentication each time, and for a person who has a password the reauthentication is given only with the password in
 * use beside it, so a signed-in browser and a recovery code never stand in for a password.
 *
 * The new password ends every other browser's sign-in session of the person and keeps this one, uses up
 * their unused links, and, where they had a password, announces `password.changed`, which tells them. Only
 * the person themselves changes it, from the browser signed in to the session their token names; any other
 * person's id is answered as not found by the layer, before the input or the reauthentication is looked at.
 */
final readonly class ChangeOwnPassword
{
    /**
     * @param  PasswordChanges  $changes  Sets the new password.
     * @param  SignIns  $signIns  The sign-in session the browser is signed in to, which is kept.
     */
    public function __construct(
        private PasswordChanges $changes,
        private SignIns $signIns,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeOwnPasswordRequest  $request  The new password, already judged.
     * @param  Person  $personId  The person the path named, whom the caller reaches: the person signed in,
     *                            since only the relationship `own` gives the permission and the first-party
     *                            step holds the browser to the session the token names.
     *
     * @throws \LogicException When no browser is signed in, which the first-party step never lets through.
     */
    public function __invoke(ChangeOwnPasswordRequest $request, Person $personId): null
    {
        $session = $this->signIns->current() ?? throw new \LogicException('The first-party step passes this operation only for a browser signed in to the session the token names.');
        $this->changes->change($personId, $request->password(), $session, $request);

        return null;
    }
}
