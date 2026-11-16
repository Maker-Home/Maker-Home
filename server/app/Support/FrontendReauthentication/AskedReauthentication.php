<?php

declare(strict_types=1);

namespace App\Support\FrontendReauthentication;

use App\Contracts\Permissions\RecordOfPerson;
use App\Models\SignIn\Reauthentication;

/**
 * A reauthentication as a path names it (docs/design.md SEC-10, SEC-59): the reauthentication, and the person whose
 * sign-in session asked for it, whose record it is. So the step for records answers another person's
 * reauthentication exactly as one that does not exist, and the reauthentication's own flow decides the rest.
 */
final readonly class AskedReauthentication implements RecordOfPerson
{
    /**
     * @param  Reauthentication  $reauthentication  The reauthentication, as stored.
     * @param  int  $ownerKey  The row key of the person whose sign-in session asked for it.
     */
    public function __construct(
        public Reauthentication $reauthentication,
        private int $ownerKey,
    ) {}

    /**
     * The row key of the person whose sign-in session asked for the reauthentication.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->ownerKey;
    }
}
