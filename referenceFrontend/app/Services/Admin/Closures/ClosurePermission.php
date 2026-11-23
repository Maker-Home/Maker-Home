<?php

declare(strict_types=1);

namespace App\Services\Admin\Closures;

use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Closures\ClosureWords;
use App\Support\Kit\NoPermission;

/**
 * Whether the person may declare or lift a closure (docs/design.md EVT-27), which asks two permissions,
 * both of them: the permission to declare a closure and the permission an announcement asks (MSG-12).
 * Declare a closure, Declare the closure and Lift the closure are drawn disabled with what this says.
 */
final readonly class ClosurePermission
{
    /**
     * @param  CurrentPerson  $person  What the person may do.
     */
    public function __construct(private CurrentPerson $person) {}

    /**
     * Why the person may not declare or lift a closure.
     *
     * @return ?string Null where they hold both permissions; that the permission to post announcements is
     *                 needed where they hold the closure's alone; the kit's words where they lack the closure's.
     */
    public function refused(): ?string
    {
        if (! $this->person->holds(PermissionKey::EventsClosureDeclare)) {
            return NoPermission::WORDS;
        }

        return $this->person->holds(PermissionKey::MessagesBroadcastSend) ? null : ClosureWords::NEEDS_ANNOUNCEMENTS;
    }
}
