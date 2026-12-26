<?php

declare(strict_types=1);

namespace App\Http\Resources\ShadowBilling;

use App\Enums\ShadowBilling\ShadowChargeDifference;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * One term of a membership the import source bills, set beside what the source charged for it
 * (MIG-15, MIG-40): what this system would have charged, the source's renewal invoice paired
 * with it, and how they differ. A renewal invoice that this system did not expect is a row of its own,
 * with nothing expected.
 */
#[Example(['id' => 'Bs5kD8tL', 'onDay' => '2030-05-15', 'membershipId' => 'Jx4pS9mC', 'differences' => ['amount']])]
final readonly class ShadowCharge
{
    /**
     * @param  ?PublicId  $id  The shadow charge; null for a renewal invoice nothing here expected.
     * @param  string  $onDay  The day the term fell due here, `Y-m-d`; for a renewal invoice nothing here expected, the day the source raised it.
     * @param  Reference  $payer  Who pays.
     * @param  ?PublicId  $membershipId  The membership; null for a renewal invoice nothing here expected, which names none.
     * @param  ?ShadowChargeExpected  $expected  What this system would have charged; null for a renewal invoice nothing here expected.
     * @param  ?ShadowChargeCharged  $charged  The source's renewal invoice paired with it; null while there is none.
     * @param  list<ShadowChargeDifference>  $differences  How the two differ; empty where they agree, or where the source's invoice is not known to be missing.
     */
    public function __construct(
        public ?PublicId $id,
        public string $onDay,
        #[References('person')] public Reference $payer,
        public ?PublicId $membershipId,
        public ?ShadowChargeExpected $expected,
        public ?ShadowChargeCharged $charged,
        public array $differences,
    ) {}
}
