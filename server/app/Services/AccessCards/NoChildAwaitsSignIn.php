<?php

declare(strict_types=1);

namespace App\Services\AccessCards;

use App\Contracts\People\ChildrenPendingSignIn;
use App\Models\People\Person;

/**
 * The answer the access cards part binds until the people part answers whether a child awaits their own
 * sign-in (docs/design.md D273): nobody does, so no card is refused for that reason.
 */
final readonly class NoChildAwaitsSignIn implements ChildrenPendingSignIn
{
    /**
     * No.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isPendingSignIn(Person $person): bool
    {
        return false;
    }
}
