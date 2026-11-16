<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Enums\SignInPages\LinkType;

/**
 * What a page or an operation says about a link a browser opened and has not pressed (docs/design.md
 * SEC-20, SEC-32, R96, R99): whose it is and what a press would do there. Opening a link never acts, so
 * these are read and nothing is changed.
 */
final readonly class LinkFacts
{
    /**
     * @param  LinkType  $type  The link's type.
     * @param  string  $name  The name of the person it is for.
     * @param  ?string  $signInAddress  Their sign-in address; null where they have none now.
     * @param  ?string  $replaces  The name of the person this browser is signed in as now, where a press
     *                             would replace that sign-in; null where it is signed in as nobody or as the
     *                             link's person.
     * @param  int  $minPasswordLength  The least length of a password for the person, in characters.
     * @param  ?int  $suggestedPasswordLength  The length suggested beside it; null where none is.
     * @param  ?string  $stepFirst  For a link that sets a password, the path of the second factor's step the
     *                              person gives first, in this browser, before the password is set; null
     *                              where none is asked, and for a sign-in link.
     */
    public function __construct(
        public LinkType $type,
        public string $name,
        public ?string $signInAddress,
        public ?string $replaces,
        public int $minPasswordLength,
        public ?int $suggestedPasswordLength,
        public ?string $stepFirst,
    ) {}
}
