<?php

declare(strict_types=1);

namespace App\Enums\MailingLists;

/**
 * How an address was unsubscribed (docs/design.md MSG-5, MSG-11): each is kept for ever.
 */
enum ListUnsubscribeWay: string
{
    /** A mail application's one-click unsubscribe, which acts with no press. */
    case OneClick = 'oneClick';

    /** Its owner chose it on the page a link sent to the address opens. */
    case Link = 'link';

    /** A person chose it for the address known to be theirs, signed in. */
    case Portal = 'portal';

    /** The import brought it from the system the list was kept in before. */
    case Import = 'import';
}
