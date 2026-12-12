<?php

declare(strict_types=1);

namespace App\Contracts\SignInPages;

use App\Models\People\Person;

/**
 * The set-up link a new person is sent, with which they choose a first password and sign in
 * (docs/design.md MEM-4, W-4, API-13): what joining calls for a new member, adding a person to a family
 * plan for the person added, and a visitor's recurring purchase for its buyer; and whether it still works,
 * which a recurring item's messages say.
 *
 * Asking pushes a job and does nothing else, so it may be asked inside any transaction, a payment's
 * among them: the job is a row of that transaction, so a change that rolls back sends nothing, and the
 * link and its secret are made in the worker, never in the job. The link goes to the person's sign-in
 * address, which the caller has given them first; a person with none when the worker runs is sent
 * nothing.
 */
interface SetUpLinks
{
    /**
     * Ask for a set-up link to be sent to a person.
     *
     * @param  Person  $person  The person, who has a sign-in address.
     */
    public function send(Person $person): void;

    /**
     * Whether a person's set-up link is still on its way or can still be used: none was made for them yet,
     * or one they were sent is neither used nor run out. False once every one made is used or has run out.
     *
     * @param  Person  $person  The person.
     */
    public function hasOutstandingLink(Person $person): bool;
}
