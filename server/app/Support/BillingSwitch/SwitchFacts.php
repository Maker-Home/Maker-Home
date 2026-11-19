<?php

declare(strict_types=1);

namespace App\Support\BillingSwitch;

use App\Models\Memberships\Membership;
use App\Models\People\Person;

/**
 * Everything a switch of one membership's biller is decided from, read once for a set (docs/design.md
 * MIG-14, MIG-7): who pays, the last day paid for, what the source says of it, and the ways its payer may
 * be switched with no card saved.
 */
final readonly class SwitchFacts
{
    /**
     * @param  Membership  $membership  The membership.
     * @param  Person  $payer  Who pays: the household's payer for a household's membership.
     * @param  ?string  $paidThrough  The last day it is paid for, as standing reads it, `Y-m-d`; null for none.
     * @param  bool  $hasLastPaidDay  Whether it has a paid span and every span has a last day, so a billing day can be counted from it.
     * @param  SourceStanding  $source  What the import source says of it.
     * @param  bool  $savedMethod  Whether its payer holds a saved method that can be charged now.
     * @param  bool  $renewsByInvoice  Whether it renews by invoice.
     * @param  bool  $legacyHeld  Whether a subscription its payment company runs itself holds its renewal.
     */
    public function __construct(
        public Membership $membership,
        public Person $payer,
        public ?string $paidThrough,
        public bool $hasLastPaidDay,
        public SourceStanding $source,
        public bool $savedMethod,
        public bool $renewsByInvoice,
        public bool $legacyHeld,
    ) {}
}
