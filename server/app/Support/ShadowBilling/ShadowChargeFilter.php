<?php

declare(strict_types=1);

namespace App\Support\ShadowBilling;

use App\Enums\ShadowBilling\ShadowChargeDifference;

/**
 * What a list of shadow billing's comparison is kept to (docs/design.md MIG-15): a range of days, both
 * included, the differences a row must show one of, and one payer.
 */
final readonly class ShadowChargeFilter
{
    /**
     * @param  ?string  $from  The first day, `Y-m-d`; null for no first day.
     * @param  ?string  $until  The last day, `Y-m-d`; null for no last day.
     * @param  list<ShadowChargeDifference>  $differences  A row shows at least one of them; empty for every row.
     * @param  ?string  $payerPersonId  Only the rows of this payer, by public id; null for every payer.
     */
    public function __construct(
        public ?string $from = null,
        public ?string $until = null,
        public array $differences = [],
        public ?string $payerPersonId = null,
    ) {}

    /**
     * Whether a row of the comparison is kept, its payer apart.
     *
     * @param  ComparedCharge  $charge  The row.
     */
    public function keeps(ComparedCharge $charge): bool
    {
        if (($this->from !== null && $charge->onDay < $this->from) || ($this->until !== null && $charge->onDay > $this->until)) {
            return false;
        }

        return $this->differences === [] || array_intersect(
            array_map(static fn (ShadowChargeDifference $difference): string => $difference->value, $charge->differences),
            array_map(static fn (ShadowChargeDifference $difference): string => $difference->value, $this->differences),
        ) !== [];
    }
}
