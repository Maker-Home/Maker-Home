<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Enums\SignInPages\LinkType;

/**
 * What a page or an operation says about a link a browser opened and has not pressed (docs/design.md
 * SEC-14, SEC-20, SEC-32, MEM-21, R96, R99, R242): whose it is and what a press would do there. Opening a
 * link never acts, so these are read and nothing is changed. A link that undoes a change of sign-in
 * address, and one that confirms an address for messages, name nobody: the address it went to may be
 * somebody else's now.
 */
final readonly class LinkDetails
{
    /**
     * @param  LinkType  $type  The link's type.
     * @param  ?string  $name  The name of the person it is for; null for a link whose page names nobody.
     * @param  ?string  $signInAddress  Their sign-in address; null where they have none now, where the page
     *                                  names nobody, and for a link that confirms a new sign-in address, whose
     *                                  holder may be a stranger the address was mistyped for.
     * @param  ?string  $replaces  The name of the person this browser is signed in as now, where a press
     *                             would replace that sign-in; null where it is signed in as nobody or as the
     *                             link's person, and for a link whose press signs nobody in.
     * @param  ?int  $minPasswordLength  The least length of a password for the person, in characters; null
     *                                   for a link whose page names nobody.
     * @param  ?int  $suggestedPasswordLength  The length suggested beside it; null where none is.
     * @param  ?string  $stepFirst  For a link that sets a password, the path of the second factor's step the
     *                              person gives first, in this browser, before the password is set; null
     *                              where none is asked, and for any other link.
     * @param  ?string  $address  The address a confirming link names: the new sign-in address, or the
     *                            address for messages; null for any other link.
     * @param  bool  $messagesMove  For a link that confirms a new sign-in address, whether confirming moves
     *                              the person's messages there too; false for any other link.
     */
    public function __construct(
        public LinkType $type,
        public ?string $name,
        public ?string $signInAddress,
        public ?string $replaces,
        public ?int $minPasswordLength,
        public ?int $suggestedPasswordLength,
        public ?string $stepFirst,
        public ?string $address = null,
        public bool $messagesMove = false,
    ) {}
}
