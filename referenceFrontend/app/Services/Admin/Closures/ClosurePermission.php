<?php

declare(strict_types=1);

namespace App\Services\Admin\Closures;

use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Closures\ClosureWords;
use App\Support\Kit\NoPermission;

/**
 * Whether the person may declare or lift a closure (docs/design.md EVT-27): the call itself,
 * declareClosure or liftClosure, and the permission each also asks, the one sendBroadcast asks, since
 * each posts an announcement (MSG-12). Declare a closure, Declare the closure and Lift the closure are
 * drawn disabled with what this says.
 */
final readonly class ClosurePermission
{
    /**
     * @param  CurrentPerson  $person  What the person may do.
     */
    public function __construct(private CurrentPerson $person) {}

    /**
     * Why the person may not make a call that declares or lifts a closure.
     *
     * @param  string  $operation  The call: declareClosure or liftClosure.
     * @return ?string Null where they may make it and may post announcements; that the permission to post
     *                 announcements is needed where they may make the call alone; the kit's words where they may not.
     */
    public function refused(string $operation): ?string
    {
        if (! $this->person->mayCall($operation)) {
            return NoPermission::WORDS;
        }

        return $this->person->mayCall('sendBroadcast') ? null : ClosureWords::NEEDS_ANNOUNCEMENTS;
    }
}
