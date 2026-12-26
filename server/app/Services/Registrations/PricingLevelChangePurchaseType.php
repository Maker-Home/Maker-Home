<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Purchases\ListsRequiredAgreementsOneByOne;
use App\Contracts\Purchases\PurchaseType;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Models\People\Person;
use App\Models\Registrations\PricingLevelChangePurchase;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionSeats;
use App\Support\Ledger\DueItem;
use App\Support\Purchases\PlacedPurchase;
use App\Support\Purchases\PurchaseContext;
use App\Support\Refusal;
use App\Support\Sessions\SeatsTaken;
use Psr\Log\LoggerInterface;

/**
 * The difference a change of a registration to a dearer pricing level costs, as a type of purchase
 * (EVT-44, PAY-24): what the purchases part asks of the registrations part at each moment of
 * it. Its subject is the session; its buyer is the registration's payer.
 *
 * Before it is paid or completed the change must still be one the one rule allows, for an admin or an
 * instructor where one opened it and for a person otherwise; the registration must still hold the level it
 * held when the purchase was opened; and the new level must still be offered and have room, the seat the
 * purchase holds counted as its own. Placing it changes the registration to the new level and bills the
 * difference to the registration, so its lines say what is true; what the change costs less, the materials
 * fee of a level with a cheaper kit say, is given back then.
 */
final readonly class PricingLevelChangePurchaseType implements PurchaseType
{
    use ListsRequiredAgreementsOneByOne;

    /** The most characters of a statement's description. */
    private const int DESCRIPTION_LENGTH = 200;

    /**
     * @param  PricingLevelChanges  $changes  Takes the new level, and whether a payment for the registration is under way.
     * @param  PricingLevelChangeRules  $rules  The one rule.
     * @param  SessionPurchases  $purchases  Locks the session of a purchase.
     * @param  SessionRepository  $sessions  The session's levels.
     * @param  SeatsTaken  $seats  The seats of each level taken, the purchase's own hold among them.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PricingLevelChanges $changes,
        private PricingLevelChangeRules $rules,
        private SessionPurchases $purchases,
        private SessionRepository $sessions,
        private SeatsTaken $seats,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether the change can still be made: the rule still allows it, the registration still holds the
     * level it held, and the new level is still offered and has room for the seat the purchase holds.
     * Asked under the session's lock.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     * @return ?Refusal What the one rule refuses; `registrationNotValid` for a registration changed meanwhile;
     *                  `unknownReference` for a level retired; `pricingLevelSoldOut`.
     */
    #[\Override]
    public function checkAvailable(PurchaseContext $purchase): ?Refusal
    {
        $change = $this->changeOf($purchase);
        $registration = Registration::query()->whereKey($change->registration_id)->firstOrFail();
        $rule = $this->rules->ruleOf($registration, self::byStaff($purchase));
        if ($rule->refusal !== null) {
            return $rule->refusal;
        }
        if ($registration->pricing_level_id !== $change->from_pricing_level_id) {
            return new Refusal(RefusalCode::RegistrationNotValid, 'This registration\'s option changed since, so this payment is no longer needed.', 'The registration no longer holds the pricing level it held when the purchase was opened.');
        }
        $session = Session::query()->whereKey($change->session_id)->firstOrFail();
        $level = $this->sessions->rulesOf($session)->levelOfKey($change->to_pricing_level_id);
        if ($level === null || $level->retired) {
            return new Refusal(RefusalCode::UnknownReference, 'That option is not offered any more. Choose another.', 'The pricing level the change is to is retired.');
        }
        // The seat this purchase holds is among those taken, so the level has room while none is over.
        $left = SessionSeats::levelLeft($level, $this->seats->ofLevels([$session->id])[$session->id] ?? []);
        if ($left !== null && $left < 0) {
            return new Refusal(RefusalCode::PricingLevelSoldOut, 'That option is sold out. Choose another.', "Seats left of the level: {$left}.");
        }

        return $this->changes->underWayOf($registration, $purchase->purchase);
    }

    /**
     * None: what the registration asks to be signed was asked when it was made.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     * @return list<never>
     */
    #[\Override]
    public function listRequiredAgreements(PurchaseContext $purchase): array
    {
        return [];
    }

    /**
     * None: the buyer is on record.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    #[\Override]
    public function grantsSignIn(PurchaseContext $purchase): bool
    {
        return false;
    }

    /**
     * Lock its session's row, before any payer's lock: the order every path that takes a seat keeps.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    #[\Override]
    public function lockForPlacing(PurchaseContext $purchase): void
    {
        $this->purchases->lockSessionOf($purchase->purchase);
    }

    /**
     * Bill each line of the difference to the registration. The registration takes its new level once the
     * payment is recorded ({@see afterPlaced()}).
     *
     * @param  PurchaseContext  $purchase  The purchase.
     *
     * @throws \LogicException Where its buyer is not on record, which a purchase of a change always names.
     */
    #[\Override]
    public function place(PurchaseContext $purchase): PlacedPurchase
    {
        $change = $this->changeOf($purchase);
        $registration = Registration::query()->whereKey($change->registration_id)->firstOrFail();
        $buyer = $purchase->buyer ?? throw new \LogicException('A purchase of a change names its buyer.');
        $items = [];
        foreach ($purchase->lines as $line) {
            $items[] = new DueItem($line->item->type, $registration->public_id, $line->item->words, $line->item->amount);
        }

        return new PlacedPurchase($buyer, [0 => $buyer], LedgerInvoiceType::Registration, $items, AgreementSigningPlace::Registering, []);
    }

    /**
     * Once paid, in that transaction: the registration takes the new level, what costs less is given back,
     * and the person is told where an admin or an instructor changed it.
     *
     * @param  PurchaseContext  $purchase  The purchase, completed.
     */
    #[\Override]
    public function afterPlaced(PurchaseContext $purchase): void
    {
        $change = $this->changeOf($purchase);
        $changedBy = $purchase->purchase->started_by_person_id === null ? null : Person::query()->whereKey($purchase->purchase->started_by_person_id)->first();
        $this->changes->takePaid($change, $changedBy, self::byStaff($purchase));
        $this->log->info('A registration took the pricing level a purchase paid for', ['purchaseId' => $purchase->purchase->public_id]);
    }

    /**
     * The session's public id, which the checkout guard counts by.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     *
     * @throws \LogicException When the purchase names no session, which a purchase of a change always does.
     */
    #[\Override]
    public function getSessionId(PurchaseContext $purchase): string
    {
        return $purchase->purchase->subject_reference ?? throw new \LogicException('A purchase of a change names its event.');
    }

    /**
     * What the payer's statement says: a change of option and the session's title.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    #[\Override]
    public function description(PurchaseContext $purchase): string
    {
        return mb_substr('Change of option for '.$purchase->purchase->subject_name, 0, self::DESCRIPTION_LENGTH);
    }

    /**
     * The change a purchase pays for.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    private function changeOf(PurchaseContext $purchase): PricingLevelChangePurchase
    {
        return PricingLevelChangePurchase::query()->where('purchase_id', $purchase->purchase->id)->firstOrFail();
    }

    /**
     * Whether an admin or an instructor opened it, as the purchase keeps it; false once its details are
     * deleted.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    private static function byStaff(PurchaseContext $purchase): bool
    {
        return ($purchase->typed()[PricingLevelChanges::BY_STAFF] ?? false) === true;
    }
}
