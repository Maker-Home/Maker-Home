<?php

declare(strict_types=1);

namespace App\Enums\MailingLists;

/**
 * How an address came to be subscribed to a mailing list (docs/design.md MSG-3, MSG-5, MSG-11): each is an
 * act of the address's own owner, or the import's record of one.
 */
enum ListSubscriptionWay: string
{
    /** Its owner confirmed a sign-up from the email it was sent. */
    case Confirmed = 'confirmed';

    /** Its owner chose it on the page a link sent to the address opens. */
    case Link = 'link';

    /** A person chose it for the address known to be theirs, signed in. */
    case Portal = 'portal';

    /** The import brought it from the system the list was kept in before. */
    case Import = 'import';
}
