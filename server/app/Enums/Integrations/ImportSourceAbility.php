<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\ImportSource;
use App\Contracts\Capabilities\ProviderAbility;

/**
 * The optional abilities of an {@see ImportSource} (docs/design.md INT-4, MIG-2): which kinds of record
 * it reads, and whether it reads only what changed since a moment.
 */
enum ImportSourceAbility: string implements ProviderAbility
{
    /** It reads people. */
    case ReadsPeople = 'readsPeople';

    /** It reads memberships. */
    case ReadsMemberships = 'readsMemberships';

    /** It reads payments. */
    case ReadsPayments = 'readsPayments';

    /** It reads events. */
    case ReadsEvents = 'readsEvents';

    /** It reads mailing lists. */
    case ReadsLists = 'readsLists';

    /** It reads only the records changed since a moment it is given. */
    case ReadsChangesSince = 'readsChangesSince';

    /** It reads invoices, with their lines and the taxes on each. */
    case ReadsInvoices = 'readsInvoices';
}
