<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Models\People\Person;

/**
 * Whether a person may be sent texts now, and at which number (docs/design.md MSG-9): the one reader of
 * consent that every part which texts asks, a blast's recipients among them. A person may be texted only
 * while they hold a consent not withdrawn, at the number that is their own number for messages, and that
 * number was confirmed as theirs. It is derived when asked, and nothing stores it.
 */
interface TextConsents
{
    /**
     * The number the person may be texted at now, as its digits with its leading plus; null when they may
     * not be texted.
     *
     * @param  Person  $person  The person.
     */
    public function numberFor(Person $person): ?string;
}
