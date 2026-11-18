<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Api\Caller;
use App\Support\Api\ReachedPerson;

/**
 * A rule of a part that gives a caller a person beside the visibility classes (docs/design.md API-4,
 * SEC-10), asked again before an answer kept for a repeat that named the person is served.
 */
interface PersonReach
{
    /**
     * Whether the rule still gives the person to the caller, as it did when the answer was written. A
     * record that is gone, or names another person now, gives nobody.
     *
     * @param  Caller  $caller  Who repeats the call.
     * @param  ReachedPerson  $person  The person the kept answer named, and what the rule asks about.
     */
    public function stillGives(Caller $caller, ReachedPerson $person): bool;
}
