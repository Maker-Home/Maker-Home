<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Api\AuthorizedPerson;
use App\Support\Api\Caller;

/**
 * A rule of a part that gives a caller a person beside the visibility classes (docs/design.md API-4,
 * SEC-10), asked again before an answer kept for a repeat that named the person is served.
 */
interface PersonAuthorization
{
    /**
     * Whether the rule still gives the person to the caller, as it did when the answer was written. A
     * record that is gone, or names another person now, gives nobody.
     *
     * @param  Caller  $caller  Who repeats the call.
     * @param  AuthorizedPerson  $person  The person the kept answer named, and what the rule asks about.
     */
    public function isStillGranted(Caller $caller, AuthorizedPerson $person): bool;
}
