<?php

declare(strict_types=1);

namespace App\Services\AccessCards;

use App\Contracts\People\ChildrenAwaitingSignIn;
use App\Models\People\Person;

/**
 * The answer the access cards part binds until the people part answers whether a child awaits their own
 * sign-in (docs/design.md D273): nobody does, so no card is refused for that reason.
 */
final readonly class NoChildAwaitsSignIn implements ChildrenAwaitingSignIn
{
    /**
     * No.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function awaitsSignIn(Person $person): bool
    {
        return false;
    }
}
