<?php

declare(strict_types=1);

namespace Tests\Support\AccessCards;

use App\Contracts\People\ChildrenPendingSignIn;
use App\Models\People\Person;

/**
 * The children a test says await their own sign-in, by public id: every other person does not.
 */
final class ScriptedChildrenPendingSignIn implements ChildrenPendingSignIn
{
    /** @var list<string> The public ids of the children who await it. */
    public array $awaiting = [];

    /**
     * Whether the test named the person.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isPendingSignIn(Person $person): bool
    {
        return in_array($person->public_id, $this->awaiting, true);
    }
}
