<?php

declare(strict_types=1);

namespace App\Support\BillingSwitch;

use App\Enums\BillingSwitch\BillerSwitchSort;
use App\Enums\BillingSwitch\SourceRenewal;
use App\Enums\Memberships\MembershipBiller;

/**
 * What the list of the move off the import source is kept to, and its order (docs/design.md MIG-16): who
 * bills each membership, whether it is ready to switch, and how the source says it renews.
 */
final readonly class BillerSwitchFilter
{
    /**
     * @param  ?MembershipBiller  $billedBy  Only those this biller bills; null for both.
     * @param  ?bool  $ready  Only those ready to switch, or only those not; null for every one.
     * @param  ?SourceRenewal  $sourceRenewal  Only those the source says renew this way; null for every one.
     * @param  ?BillerSwitchSort  $sort  The order; null for the member's name.
     */
    public function __construct(
        public ?MembershipBiller $billedBy = null,
        public ?bool $ready = null,
        public ?SourceRenewal $sourceRenewal = null,
        public ?BillerSwitchSort $sort = null,
    ) {}
}
