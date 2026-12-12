<?php

declare(strict_types=1);

namespace App\Support\Stubs;

use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Donations\DonationOffers;
use App\Contracts\Items\UnitOccupancy;
use App\Contracts\Memberships\GraceExtensions;
use App\Contracts\Memberships\TermPlans;
use App\Contracts\Payments\CheckoutGuard;
use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Contracts\Stubs\StubBinding;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TextNotice;
use App\Enums\Pricing\ClaimingOrderType;
use App\Enums\Purchases\PurchaseType;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Permissions\GrantLimitRecords;
use App\Support\Pricing\ClaimingOrders;
use App\Support\Purchases\PurchaseTypes;
use App\Support\Search\SearchSources;
use App\Support\SignIn\LinkSubjects;
use App\Support\Tasks\TaskListDeclarations;

/**
 * What still waits for the part that fulfils it: each contract still answered by its stub
 * ({@see StubBinding}), each default made that still answers behind a class that wraps it, each type of
 * line the schedule bills that no source answers, each reason a renewal is held that no hold is
 * registered for, each type of link nobody owns, each type of link whose records no part finds, each
 * type of order that claims discount codes no part answers for, each task list of the catalogue no part
 * declares, each type of record a holding can be limited to that no part answers for, each group of
 * search no part offers a source for, and each notice
 * of the phase in hand that may go by text and that no notification declares with the text channel. It is
 * given every contract as the container binds it, so what it reads is what every caller is handed; and since
 * every contract is resolved before it is made, every default made by then is in the record it reads. `mh
 * stubs waiting` prints it and fails while anything is listed.
 *
 * What must be there is named, never counted: a registry with one entry still lacks the others. Every
 * class that carries the mark of a default answers a contract this reads, and a test fails one that does
 * not.
 *
 * While the phase is being built most stubs wait, and that is no fault. The change that closes the phase
 * sets {@see self::PHASE_WHOLE}, and from then on a test fails while anything is listed, naming it, and
 * `mh update` shows the list: a fulfilling part that never bound its class, or bound it under another
 * contract, is caught there and does not leave a default serving for good.
 */
final readonly class WaitingStubs
{
    /** Whether the tree declares its phase whole, so that no stub may wait any longer. */
    public const bool PHASE_WHOLE = true;

    /**
     * The notices of the phase in hand that go by text (MSG-9, R170): each must be declared with the text
     * channel by the part that sends it. The other notices that may go by text belong to a later phase.
     *
     * @var list<TextNotice>
     */
    private const array TEXT_NOTICES_OF_PHASE = [TextNotice::PaymentProblem];

    /**
     * @param  CheckoutGuard  $checkoutGuard  The checkout guard as bound.
     * @param  SinglePurposeLinkRepository  $links  Single-purpose links as bound.
     * @param  PriceQuotes  $prices  The price quote as bound.
     * @param  RecoveryCaseRepository  $recovery  The cases of failed payments as bound.
     * @param  GraceExtensions  $grace  Grace extensions as bound.
     * @param  TermPlans  $termPlans  The plan of a term as bound.
     * @param  DonationOffers  $donations  Donations added to a purchase as bound.
     * @param  PaymentReports  $paymentReports  The taker of a payment plugin's reports as bound.
     * @param  SubscriptionReports  $subscriptionReports  The taker of reports of subscriptions a payment company runs, as bound.
     * @param  ScopeSubjectResolver  $scopeSubjects  The subjects of scoped tokens as bound.
     * @param  UnitOccupancy  $units  Which units of an extra service are held, as bound.
     * @param  DueItemSources  $dueItems  The sources of things to bill.
     * @param  RenewalHolds  $holds  The reasons a renewal is held.
     * @param  SinglePurposeLinkTypes  $linkTypes  Who owns each type of link.
     * @param  TaskListDeclarations  $taskLists  The task lists the parts declared.
     * @param  ClaimingOrders  $claimingOrders  Who answers whether each type of order that claims codes is live.
     * @param  GrantLimitRecords  $limitRecords  Who answers for each type of record a holding can be limited to.
     * @param  LinkSubjects  $linkSubjects  Who finds the records of each type of link.
     * @param  NotificationCatalogue  $notifications  The notifications the parts declared.
     * @param  SearchSources  $searchSources  The sources of search the parts added.
     * @param  PurchaseTypes  $purchaseTypes  The parts that answer each type of purchase.
     * @param  StubBindingsMade  $made  Every default made so far.
     * @param  bool  $whole  Whether the phase is declared whole: the tree's {@see self::PHASE_WHOLE}, which
     *                       only a test of what follows from it gives otherwise.
     */
    public function __construct(
        private CheckoutGuard $checkoutGuard,
        private SinglePurposeLinkRepository $links,
        private PriceQuotes $prices,
        private RecoveryCaseRepository $recovery,
        private GraceExtensions $grace,
        private TermPlans $termPlans,
        private DonationOffers $donations,
        private PaymentReports $paymentReports,
        private SubscriptionReports $subscriptionReports,
        private ScopeSubjectResolver $scopeSubjects,
        private UnitOccupancy $units,
        private DueItemSources $dueItems,
        private RenewalHolds $holds,
        private SinglePurposeLinkTypes $linkTypes,
        private TaskListDeclarations $taskLists,
        private ClaimingOrders $claimingOrders,
        private GrantLimitRecords $limitRecords,
        private LinkSubjects $linkSubjects,
        private NotificationCatalogue $notifications,
        private SearchSources $searchSources,
        private PurchaseTypes $purchaseTypes,
        private StubBindingsMade $made,
        private bool $whole = self::PHASE_WHOLE,
    ) {}

    /**
     * Whether the phase is declared whole, so that nothing may wait any longer.
     */
    public function phaseWhole(): bool
    {
        return $this->whole;
    }

    /**
     * Each thing still waiting, one line each, in a fixed order: the stubs by their contract, the defaults
     * behind a wrapper, then the registries and the task lists. Empty when no contract is at its stub and every
     * registry and task list holds what it is for.
     *
     * @return list<string>
     */
    public function waiting(): array
    {
        $waiting = [];
        $named = [];
        foreach ([
            CheckoutGuard::class => $this->checkoutGuard,
            SinglePurposeLinkRepository::class => $this->links,
            PriceQuotes::class => $this->prices,
            RecoveryCaseRepository::class => $this->recovery,
            GraceExtensions::class => $this->grace,
            TermPlans::class => $this->termPlans,
            DonationOffers::class => $this->donations,
            PaymentReports::class => $this->paymentReports,
            SubscriptionReports::class => $this->subscriptionReports,
            ScopeSubjectResolver::class => $this->scopeSubjects,
            UnitOccupancy::class => $this->units,
        ] as $contract => $bound) {
            if ($bound instanceof StubBinding) {
                $waiting[] = "The contract {$contract} is still answered by its stub, ".$bound::class.'.';
                $named[] = $bound::class;
            }
        }
        foreach ($this->made->classes() as $default) {
            if (! in_array($default, $named, true)) {
                $waiting[] = "The default {$default} was made and answers behind a class that wraps it.";
            }
        }
        $answered = $this->dueItems->types();
        foreach (InvoiceLineType::cases() as $type) {
            if ($type->billedOnSchedule() && ! in_array($type, $answered, true)) {
                $waiting[] = "No source of things to bill answers the type of line {$type->value}, so the schedule never bills it.";
            }
        }
        $held = $this->holds->reasons();
        foreach (RenewalHoldReason::cases() as $reason) {
            if (! in_array($reason, $held, true)) {
                $waiting[] = "No hold is registered for the reason {$reason->value}, so the schedule renews a membership it should hold.";
            }
        }
        foreach (SinglePurposeLinkType::cases() as $type) {
            if (! $this->linkTypes->isOwned($type)) {
                $waiting[] = "No part owns the type of link {$type->value}, so a link of it works for no record.";
            }
        }
        foreach (SinglePurposeLinkType::cases() as $type) {
            if (! $this->linkSubjects->isAdded($type->subject())) {
                $waiting[] = "No part finds the records of the type of link {$type->value}, so no link of it is sent.";
            }
        }
        foreach (ClaimingOrderType::cases() as $type) {
            if (! $this->claimingOrders->isRegistered($type)) {
                $waiting[] = "No part answers whether an order of the type {$type->value} is live, so a claim of a discount code it holds counts until it is released.";
            }
        }
        foreach (TaskListKey::cases() as $key) {
            if ($this->taskLists->find($key) === null) {
                $waiting[] = "No part declares the task list {$key->value}, so what belongs on it reaches nobody.";
            }
        }
        foreach (HoldingLimitType::cases() as $type) {
            if (! $this->limitRecords->isOwned($type)) {
                $waiting[] = "No part answers for the records of the type {$type->value}, so no holding can be limited to one.";
            }
        }
        foreach (PurchaseType::cases() as $type) {
            if (! $this->purchaseTypes->has($type)) {
                $waiting[] = "No part answers the purchase type {$type->value}, so nothing of it can be bought before an invoice exists.";
            }
        }
        foreach (SearchGroup::cases() as $group) {
            if (! $this->searchSources->has($group)) {
                $waiting[] = "No part offers a source of the search group {$group->value}, so nothing of it is found.";
            }
        }
        foreach (self::TEXT_NOTICES_OF_PHASE as $notice) {
            if ($this->notifications->find($notice->value)?->uses(Channel::Text) !== true) {
                $waiting[] = "No notification declares {$notice->value} with the text channel, so it is never sent a text.";
            }
        }

        return $waiting;
    }
}
