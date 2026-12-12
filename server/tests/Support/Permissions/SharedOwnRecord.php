<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\RecordOfPerson;
use App\Contracts\Permissions\SharedRecord;
use App\Enums\Catalogue\Permission;

/**
 * A record of one person's own that a test says they share with the holders of a permission, as a saved
 * view is shared with those who may open its list.
 */
final readonly class SharedOwnRecord implements RecordOfPerson, SharedRecord
{
    /**
     * @param  int  $personKey  The row key of the person whose own it is.
     * @param  ?Permission  $sharedWith  The permission whose holders it is shared with; null for none.
     */
    public function __construct(
        private int $personKey,
        private ?Permission $sharedWith,
    ) {}

    /**
     * Whose it is.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->personKey;
    }

    /**
     * Whom it is shared with.
     */
    #[\Override]
    public function sharedPermission(): ?Permission
    {
        return $this->sharedWith;
    }
}
