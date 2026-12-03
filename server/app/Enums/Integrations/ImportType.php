<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * A type of record an import source reads (docs/design.md section 6.2, MIG-2).
 */
enum ImportType: string
{
    case People = 'people';
    case Memberships = 'memberships';
    case Payments = 'payments';
    case Events = 'events';
    case Lists = 'lists';
    case Invoices = 'invoices';

    /** The groups people are in at the source, each an id and a name (CERT-12). */
    case Groups = 'groups';

    /** The plans of the source, in a membership system its membership levels (MIG-2). */
    case Plans = 'plans';

    /**
     * The ability a source declares when it reads this type.
     */
    public function ability(): ImportSourceAbility
    {
        return match ($this) {
            self::People => ImportSourceAbility::ReadsPeople,
            self::Memberships => ImportSourceAbility::ReadsMemberships,
            self::Payments => ImportSourceAbility::ReadsPayments,
            self::Events => ImportSourceAbility::ReadsEvents,
            self::Lists => ImportSourceAbility::ReadsLists,
            self::Invoices => ImportSourceAbility::ReadsInvoices,
            self::Groups => ImportSourceAbility::ReadsGroups,
            self::Plans => ImportSourceAbility::ReadsPlans,
        };
    }
}
