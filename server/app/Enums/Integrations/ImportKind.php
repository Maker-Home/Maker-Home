<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * A kind of record an import source reads (docs/design.md section 6.2, MIG-2).
 */
enum ImportKind: string
{
    case People = 'people';
    case Memberships = 'memberships';
    case Payments = 'payments';
    case Events = 'events';
    case Lists = 'lists';
    case Invoices = 'invoices';

    /**
     * The ability a source declares when it reads this kind.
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
        };
    }
}
