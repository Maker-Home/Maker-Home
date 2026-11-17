<?php

declare(strict_types=1);

namespace App\Support\ShadowBilling;

use App\Enums\ShadowBilling\ShadowChargeDifference;

/**
 * A shadow charge set beside what the import source charged (docs/design.md MIG-15, MIG-40): the charge
 * and the source's renewal invoice paired with it, either alone where the other is missing, and how they
 * differ. Worked out when asked and never stored (P6).
 */
final readonly class ComparedCharge
{
    /**
     * @param  string  $onDay  The day the term fell due; for a renewal invoice that nothing here expected, the day the source raised it.
     * @param  int  $payerKey  The row key of the payer.
     * @param  ?ShadowChargeRow  $expected  What this system would have charged; null for an invoice nothing here expected.
     * @param  ?SourceRenewal  $charged  The source's renewal invoice paired with it; null for none yet.
     * @param  list<ShadowChargeDifference>  $differences  How the two differ, in the order of the cases; none where they agree.
     */
    public function __construct(
        public string $onDay,
        public int $payerKey,
        public ?ShadowChargeRow $expected,
        public ?SourceRenewal $charged,
        public array $differences,
    ) {}

    /**
     * Where it stands in the list, newest first: its day, then a charge expected before an invoice that
     * was not, then the newer row.
     *
     * @return array{0: string, 1: int, 2: int}
     */
    public function order(): array
    {
        return [$this->onDay, $this->expected === null ? 0 : 1, $this->expected->key ?? $this->charged->key ?? 0];
    }
}
