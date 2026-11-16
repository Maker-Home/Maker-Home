<?php

declare(strict_types=1);

namespace App\Enums\MailingLists;

/**
 * The two types of mailing list (docs/design.md MSG-3): one that follows the roll by itself, and one people
 * join and leave.
 */
enum MailingListType: string
{
    /** Follows the roll: everyone in a set of people, worked out when it is used, so never out of date. */
    case Computed = 'computed';

    /** People join and leave it: an address is on it only once its owner confirmed it from an email. */
    case Subscribed = 'subscribed';
}
