<?php

declare(strict_types=1);

namespace App\Http\Resources\BillingSwitch;

use App\Enums\BillingSwitch\SourceRenewal;
use App\Enums\Memberships\MembershipBiller;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * One membership on the list of the move off the import source (MIG-16, MIG-17, MIG-14):
 * who bills it, how the source says it renews, the day it is paid through, whether its payer has a card
 * saved, whether it is ready to switch and why not, what a switch would lead to, when it was switched
 * and why, its first charge here, and any payment the source took after the switch. Everything is derived, and nothing of it is stored
 * apart (P6).
 */
#[Example(['billedBy' => 'importSource', 'paidThrough' => '2030-06-14', 'lastBroughtAt' => '2030-05-04T06:03:12Z', 'sourceRenewal' => 'automatic', 'renewsByInvoice' => false, 'savedMethod' => true, 'ready' => true, 'switchedOn' => null, 'billerReason' => null])]
final readonly class BillerSwitch
{
    /**
     * @param  MembershipSummary  $membership  The membership.
     * @param  Reference  $payer  Who pays for it: the household's payer for a household's membership.
     * @param  MembershipBiller  $billedBy  Who bills it now.
     * @param  ?string  $paidThrough  The last day it is paid for, `Y-m-d`; null for none.
     * @param  ?\DateTimeImmutable  $lastBroughtAt  When the source last brought it; null for never.
     * @param  SourceRenewal  $sourceRenewal  How the source's record says it renews there.
     * @param  bool  $renewsByInvoice  Whether it renews by invoice here, so no card is needed.
     * @param  bool  $savedMethod  Whether its payer holds a saved method here that can be charged now.
     * @param  bool  $ready  Whether it can be switched to this system now; false once it is billed here.
     * @param  list<BillerSwitchRefusal>  $notReadyReasons  Why it cannot be switched now, as a switch with no reason would be refused, in order; empty where it is ready or billed here already.
     * @param  ?string  $switchedOn  The day this system took charge of it, `Y-m-d`, while it bills it; null while the source bills it.
     * @param  ?string  $billerReason  Why its biller last changed: as the admin wrote it, or Switched automatically where the automatic switch changed it; null where none was given.
     * @param  ?BillerSwitchFirstCharge  $firstCharge  The first renewal invoice raised here after the switch; null before one, or while the source bills it.
     * @param  ?BillerSwitchFirstTerm  $firstTerm  While the source bills it, when its first term billed here would fall due, from what billing day, and how it would be paid; null once it is billed here, or where the source gives no last day it is paid through.
     * @param  list<BillerSwitchSourcePayment>  $sourcePaymentsSinceSwitch  The payments of its payer an import brought, received on or after the switch day, in the order received; empty while the source bills it.
     */
    public function __construct(
        public MembershipSummary $membership,
        #[References('person')] public Reference $payer,
        public MembershipBiller $billedBy,
        public ?string $paidThrough,
        public ?\DateTimeImmutable $lastBroughtAt,
        public SourceRenewal $sourceRenewal,
        public bool $renewsByInvoice,
        #[Derived] public bool $savedMethod,
        #[Derived] public bool $ready,
        #[Derived] public array $notReadyReasons,
        public ?string $switchedOn,
        public ?string $billerReason,
        public ?BillerSwitchFirstCharge $firstCharge,
        #[Derived] public ?BillerSwitchFirstTerm $firstTerm,
        public array $sourcePaymentsSinceSwitch,
    ) {}
}
