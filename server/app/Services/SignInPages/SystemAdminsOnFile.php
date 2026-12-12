<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Services\Permissions\RoleGrantReader;

/**
 * Whether anybody is a system admin now (docs/design.md OPS-31, PRM-7): what decides that the command
 * line may add one for nobody named, which only the first admin is. The permissions part answers it; a
 * test of the first admin's path gives a subclass that answers no.
 */
readonly class SystemAdminsOnFile
{
    /**
     * @param  RoleGrantReader  $holdings  The holdings that count now.
     */
    public function __construct(private RoleGrantReader $holdings) {}

    /**
     * Whether anybody holds the global admin permission through a holding with no end.
     */
    public function anyExists(): bool
    {
        return $this->holdings->lastingSystemAdmins() !== [];
    }
}
