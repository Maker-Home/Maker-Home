<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The answer to asking for an address to join a mailing list (MSG-3, SEC-14, SEC-16): the
 * same whatever is on file. An email that asks the address's owner to confirm is sent where it can be, and
 * nothing says whether it was, so nobody learns from it whose address it is or what it is on.
 */
#[Example(['mailingListId' => 'Hn6bT2sW'])]
final readonly class MailingListSignUpAsked
{
    /**
     * @param  PublicId  $mailingListId  The list asked for.
     */
    public function __construct(
        public PublicId $mailingListId,
    ) {}
}
