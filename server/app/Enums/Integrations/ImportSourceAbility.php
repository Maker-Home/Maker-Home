<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\PluginAbility;

/**
 * The optional abilities of an {@see ImportSourceInterface} (docs/design.md INT-4, MIG-2): which types of record
 * it reads, the groups people are in among them, whether it reads only what changed since a moment, and whether it gives outlines of its
 * invoices and payments.
 */
enum ImportSourceAbility: string implements PluginAbility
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

    /**
     * It gives its invoices and payments as its lists show them, at no request for each: an outline,
     * which carries no line and nothing of what a payment pays. A source that gives outlines is never
     * asked for only what changed since a moment.
     */
    case ReadsOutlines = 'readsOutlines';

    /**
     * It reads the groups people are in at the source, each with its id and its name, and its records of
     * people say which groups each person is in (CERT-12, MIG-21).
     */
    case ReadsGroups = 'readsGroups';
}
