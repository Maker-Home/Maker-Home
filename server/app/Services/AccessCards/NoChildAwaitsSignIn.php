<?php

declare(strict_types=1);

namespace App\Services\AccessCards;

use App\Contracts\People\ChildrenPendingSignIn;
use App\Models\People\Person;

/**
 * The answer the access cards part binds where the people part gives none to whether a child awaits their
 * own sign-in (ACC-18): nobody does, so no card is refused for that reason.
 */
final readonly class NoChildAwaitsSignIn implements ChildrenPendingSignIn
{
    /** No. */
    #[\Override]
    public function isPendingSignIn(Person $person): bool
    {
        return false;
    }
}
