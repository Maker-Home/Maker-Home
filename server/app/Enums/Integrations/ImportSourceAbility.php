<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\ImportRecordLinks;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MembershipRollWriter;
use App\Contracts\Capabilities\PluginAbility;

/**
 * The optional abilities of an {@see ImportSourceInterface} (INT-4, MIG-2): which types of record
 * it reads, the groups people are in and the plans among them, whether it reads only what changed since a moment, whether it gives outlines of its
 * invoices, payments and sessions, whether it writes the source's member roll (MIG-42), and whether it gives the
 * address of a record in its admin screens (MIG-3).
 */
enum ImportSourceAbility: string implements PluginAbility
{
    /** It reads people. */
    case ReadsPeople = 'readsPeople';

    /** It reads memberships. */
    case ReadsMemberships = 'readsMemberships';

    /** It reads payments. */
    case ReadsPayments = 'readsPayments';

    /** It reads sessions. */
    case ReadsEvents = 'readsEvents';

    /** It reads mailing lists. */
    case ReadsLists = 'readsLists';

    /**
     * It reads what changed since a moment it is given: at least every record of a type changed since it, and
     * more where it cannot narrow a type by a moment, up to the whole list (MIG-6).
     */
    case ReadsChangesSince = 'readsChangesSince';

    /** It reads invoices, with their lines and the taxes on each. */
    case ReadsInvoices = 'readsInvoices';

    /**
     * It gives its invoices and payments as its lists show them, at no request for each: an outline,
     * which carries no line and nothing of what a payment pays. Where it reads sessions, it gives them as
     * outlines too: each session as its list shows it, without its description and its times.
     */
    case ReadsOutlines = 'readsOutlines';

    /**
     * It reads the groups people are in at the source, each with its id and its name, and its records of
     * people say which groups each person is in (CERT-12, MIG-21).
     */
    case ReadsGroups = 'readsGroups';

    /**
     * It reads the source's plans, in a membership system its membership levels, each with its name,
     * description, fee, period and how many people it covers (MIG-2).
     */
    case ReadsPlans = 'readsPlans';

    /**
     * It writes the source's member roll, in production alone (MIG-42, OPS-6): it makes one person's record
     * there in force, not in force, or added, by the calls of {@see MembershipRollWriter}.
     */
    case WritesMemberships = 'writesMemberships';

    /**
     * It gives the address of a record in the outside system's own admin screens, by the record's type and id,
     * from its settings and its own store alone, with no call to the outside system ({@see ImportRecordLinks}).
     */
    case LinksRecords = 'linksRecords';

    /**
     * The PHP interface of the calls this ability adds, which a plugin that declares it implements; null for
     * an ability that adds no call.
     *
     * @return ?class-string
     */
    public function interface(): ?string
    {
        return match ($this) {
            self::WritesMemberships => MembershipRollWriter::class,
            self::LinksRecords => ImportRecordLinks::class,
            self::ReadsPeople, self::ReadsMemberships, self::ReadsPayments, self::ReadsEvents, self::ReadsLists, self::ReadsChangesSince, self::ReadsInvoices, self::ReadsOutlines, self::ReadsGroups, self::ReadsPlans => null,
        };
    }
}
