<?php

declare(strict_types=1);

namespace App\Enums\Items;

use App\Enums\Memberships\PlanTerm;

/**
 * How an item's price is paid (docs/design.md D307, POR-20, SVC-1): once, or each month or each year
 * while it recurs.
 */
enum ItemPriceTerm: string
{
    /** Paid once; nothing recurs and nothing is held. */
    case Once = 'once';

    /** Paid each month while it recurs. */
    case Monthly = 'monthly';

    /** Paid each year while it recurs. */
    case Yearly = 'yearly';

    /**
     * The length of one term of it, for a price that recurs; null for a price paid once.
     */
    public function recurs(): ?PlanTerm
    {
        return match ($this) {
            self::Once => null,
            self::Monthly => PlanTerm::Monthly,
            self::Yearly => PlanTerm::Yearly,
        };
    }
}
