<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

/**
 * What callers hold, kept for the life of one caller (docs/design.md PRM-11, SEC-21), as another part
 * that changes a source of permissions reaches it: a grant, a renewal or a revocation of a certification
 * forgets what is kept, as a change of a role does, so the next question reads the change.
 */
interface HoldingsCache
{
    /**
     * Forget everything kept: a source of permissions has changed.
     */
    public function forget(): void;
}
