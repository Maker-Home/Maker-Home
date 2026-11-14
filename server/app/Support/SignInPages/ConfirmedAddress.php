<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Models\People\Person;

/**
 * A new sign-in address confirmed from its link (docs/design.md MEM-21, R95): what is sent once the
 * change is committed. A person's own change that replaced an address comes with the undo's link, to go
 * to that address; any other confirmation with none.
 */
final readonly class ConfirmedAddress
{
    /**
     * @param  ?Person  $person  Whose address changed, for an own change with an undo.
     * @param  ?string  $oldAddress  The address it replaced, where the undo's link goes.
     * @param  ?IssuedLink  $undo  The undo's link, made in the change's transaction.
     */
    public function __construct(
        public ?Person $person = null,
        public ?string $oldAddress = null,
        public ?IssuedLink $undo = null,
    ) {}
}
