<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Donations\DonationOffers;
use App\Contracts\Memberships\GraceExtensions;
use App\Contracts\Memberships\TermPlans;
use App\Contracts\Payments\CheckoutGuard;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Recovery\RecoveryCases;
use App\Contracts\Seams\SeamDefault;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\SignIn\SinglePurposeLinkKind;

/**
 * What still waits for the part that fulfils it: each seam still answered by its default
 * ({@see SeamDefault}), and each registry with nothing in it, or a kind of link nobody owns. It is given
 * every seam as the container binds it, so what it reads is what every caller is handed. `mh seams
 * waiting` prints it and fails while anything is listed.
 *
 * While the phase is being built most seams wait, and that is no fault. The change that closes the phase
 * sets {@see self::PHASE_WHOLE}, and from then on a test fails while anything is listed, naming it: a
 * fulfilling part that never bound its class, or bound it under another contract, is caught there and does
 * not leave a default serving for good.
 */
final readonly class WaitingSeams
{
    /** Whether the tree declares its phase whole, so that no seam may wait any longer. */
    public const bool PHASE_WHOLE = false;

    /**
     * @param  CheckoutGuard  $checkoutGuard  The checkout guard as bound.
     * @param  SinglePurposeLinks  $links  Single-purpose links as bound.
     * @param  PriceQuotes  $prices  The price quote as bound.
     * @param  RecoveryCases  $recovery  The cases of failed payments as bound.
     * @param  GraceExtensions  $grace  Grace extensions as bound.
     * @param  TermPlans  $termPlans  The plan of a term as bound.
     * @param  DonationOffers  $donations  Donations added to a purchase as bound.
     * @param  DueItemSources  $dueItems  The sources of things to bill.
     * @param  RenewalHolds  $holds  The reasons a renewal is held.
     * @param  SinglePurposeLinkKinds  $linkKinds  Who owns each kind of link.
     */
    public function __construct(
        private CheckoutGuard $checkoutGuard,
        private SinglePurposeLinks $links,
        private PriceQuotes $prices,
        private RecoveryCases $recovery,
        private GraceExtensions $grace,
        private TermPlans $termPlans,
        private DonationOffers $donations,
        private DueItemSources $dueItems,
        private RenewalHolds $holds,
        private SinglePurposeLinkKinds $linkKinds,
    ) {}

    /**
     * Each thing still waiting, one line each, in a fixed order: the seams by their contract, then the
     * registries. Empty when every seam is fulfilled and every registry holds what it is for.
     *
     * @return list<string>
     */
    public function waiting(): array
    {
        $waiting = [];
        foreach ([
            CheckoutGuard::class => $this->checkoutGuard,
            SinglePurposeLinks::class => $this->links,
            PriceQuotes::class => $this->prices,
            RecoveryCases::class => $this->recovery,
            GraceExtensions::class => $this->grace,
            TermPlans::class => $this->termPlans,
            DonationOffers::class => $this->donations,
        ] as $seam => $bound) {
            if ($bound instanceof SeamDefault) {
                $waiting[] = "The seam {$seam} is still answered by its default, ".$bound::class.'.';
            }
        }
        if ($this->dueItems->all() === []) {
            $waiting[] = 'No source of things to bill is registered, so the schedule bills nothing.';
        }
        if ($this->holds->names() === []) {
            $waiting[] = 'No reason a renewal is held is registered, so the schedule holds nothing.';
        }
        foreach (SinglePurposeLinkKind::cases() as $kind) {
            if (! $this->linkKinds->isOwned($kind)) {
                $waiting[] = "No part owns the kind of link {$kind->value}, so a link of it works for no record.";
            }
        }

        return $waiting;
    }
}
