<?php

declare(strict_types=1);

namespace App\Enums\MailingLists;

/**
 * Which system is in charge of a mailing list, its members and its unsubscribes (docs/design.md MIG-25):
 * exactly one at every moment. A list the import brought is in the source's charge, read-only here, and
 * each run of the import writes it again; once an admin takes it into this system's charge it stays there.
 */
enum MailingListCharge: string
{
    /** This system: the list is changed here, and the import leaves it alone. */
    case System = 'system';

    /** The import source: the list is read-only here, and nothing is sent to it from here. */
    case Source = 'source';
}
