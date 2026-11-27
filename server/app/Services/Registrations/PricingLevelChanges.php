<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Enums\Purchases\PurchaseType;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Models\Events\Event;
use App\Models\Ledger\Credit;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\PricingLevelChangePurchase;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\Events\EventSeats;
use App\Services\Ledger\LedgerReader;
use App\Services\Purchases\Purchases;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Events\PricingLevelFacts;
use App\Support\Events\SeatsTaken;
use App\Support\Memberships\Money;
use App\Support\Purchases\NewPurchase;
use App\Support\Purchases\PurchaseSubject;
use App\Support\Refusal;
use App\Support\Registrations\PricingLevelChanged;
use App\Support\Registrations\PricingLevelChangeQuote;
use App\Support\Registrations\RegistrationRefused;
use App\Support\Registrations\RegistrationSettings;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Changing the pricing level of a registration (docs/design.md EVT-44): the one rule of who may change it
 * and until when, what a change costs or gives back, and the change itself.
 *
 * A person changes their own registration, their child's, or one they registered and paid for, until the
 * number of hours before the event's first meeting that the event sets, and never where it sets none. An
 * admin who manages events, and an instructor of the class for a person on their roster, change it until
 * the event's attendance is submitted. Either way the registration stands, its event is not canceled, the
 * event offers several levels, the new level is offered and is not sold out, and no payment for the
 * registration is going through.
 *
 * The new level is priced as it would be for the person today, and the discount code the registration was
 * priced with is worked again on the new prices (PAY-17). Its seat and its materials fee are each set
 * against what the registration's lines of that type stand at, tax included. Where nothing costs more, the
 * level changes at once and what costs less goes back as a person's own cancel gives back a part: to the
 * method that paid, and as credit the payer can spend at once where it cannot go back. Where anything costs
 * more, nothing changes yet: a purchase of its own type is opened for the difference, payable by its buyer,
 * the registration's payer, which holds a seat of the new level's number while it is open. The registration
 * takes the new level in the transaction that completes the purchase ({@see PricingLevelChangePurchaseType}),
 * and what costs less is given back then. Nobody ever owes for a change.
 *
 * A change made by an admin or an instructor tells the person, naming who made it.
 */
final readonly class PricingLevelChanges
{
    /** The field a refusal names. */
    public const string FIELD = 'pricingLevelId';

    /** The counter of the seats of a level that the open purchases of changes hold ({@see SeatsTaken}). */
    public const string HELD_SEATS = 'pricingLevelChanges';

    /** The typed details a purchase of a change keeps: whether an admin or an instructor opened it. */
    public const string BY_STAFF = 'byStaff';

    /** The typed details a purchase of a change keeps: who opened it, by public id, or null for a key. */
    public const string CHANGED_BY = 'changedBy';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  PricingLevelChangeRules  $rules  The one rule, and what a change costs or gives back.
     * @param  EventBook  $events  An event's rules.
     * @param  RegistrationReader  $reader  A registration's lines.
     * @param  SeatsTaken  $seats  The seats of each level taken, held ones among them.
     * @param  LedgerReader  $ledgerReader  What each line still owes.
     * @param  Registrations  $registrations  Gives back part of what was paid.
     * @param  Purchases  $purchases  Opens and lets go a purchase of the difference.
     * @param  EventDays  $days  The moment now.
     * @param  SettingsReader  $settings  How long a purchase holds its seat.
     * @param  Dispatcher  $jobs  Pushes the notice to the person.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PricingLevelChangeRules $rules,
        private EventBook $events,
        private RegistrationReader $reader,
        private SeatsTaken $seats,
        private LedgerReader $ledgerReader,
        private Registrations $registrations,
        private Purchases $purchases,
        private EventDays $days,
        private SettingsReader $settings,
        private Dispatcher $jobs,
        private LoggerInterface $log,
    ) {}

    /**
     * Change a registration to another pricing level: at once where nothing costs more, giving back what
     * costs less; otherwise by opening a purchase of the difference, and the registration keeps its level.
     * Inside one transaction, under the event's lock and then the registration's, the order every path that
     * takes a seat keeps, so of two changes wanting the last seat of a level one has it.
     *
     * @param  Registration  $registration  The registration.
     * @param  string  $levelId  The public id of the level it changes to.
     * @param  ActedBy  $by  Who changes it: a person, or an integration key, which changes it as an admin does.
     * @param  bool  $byStaff  Whether it is changed as an admin or an instructor.
     * @param  ?Person  $starter  The person who changes it; null for a key alone.
     * @param  string  $callerAddress  The caller's address, which a purchase is counted by.
     * @return PricingLevelChanged|Refusal A refusal of {@see decide()}; `unknownReference` naming
     *                                     `pricingLevelId` for a level the event does not offer; `malformed`
     *                                     naming it for the level it holds; `pricingLevelSoldOut`;
     *                                     `paymentUnderWay` while a payment for it is going through; what the
     *                                     price quote, the refunds part and the purchases part refuse.
     */
    public function change(Registration $registration, string $levelId, ActedBy $by, bool $byStaff, ?Person $starter, string $callerAddress): PricingLevelChanged|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($registration, $levelId, $by, $byStaff, $starter, $callerAddress): PricingLevelChanged {
                $event = Event::query()->whereKey($registration->event_id)->lockForUpdate()->firstOrFail();
                $stored = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
                $rules = $this->events->rulesOf($event);
                $rule = $this->rules->decide($stored, $event, $rules, $this->rules->startOf($stored, $event), $byStaff, $this->days->now());
                if ($rule->refusal !== null) {
                    throw new RegistrationRefused($rule->refusal);
                }
                $level = $rules->level($levelId);
                if ($level === null || $level->retired) {
                    throw new RegistrationRefused(new Refusal(RefusalCode::UnknownReference, 'That option is not offered any more. Choose another.', 'The pricing level named is not one the event offers.', [self::FIELD => 'Not an option of this event.']));
                }
                if ($level->key === $stored->pricing_level_id) {
                    throw new RegistrationRefused(StandardRefusals::malformed([self::FIELD => 'This is the option you have.'], 'The registration holds this pricing level already.'));
                }
                $underWay = $this->underWayOf($stored);
                if ($underWay !== null) {
                    throw new RegistrationRefused($underWay);
                }
                $this->letGoOpen($stored);
                $left = EventSeats::levelLeft($level, $this->seats->ofLevels([$event->id])[$event->id] ?? []);
                if ($left !== null && $left < 1) {
                    $words = 'That option is sold out. Choose another.';
                    throw new RegistrationRefused(new Refusal(RefusalCode::PricingLevelSoldOut, $words, "Seats left of the level: {$left}.", [self::FIELD => $words]));
                }
                $quote = $this->rules->quote($stored, $event, $rules, $level);
                if ($quote instanceof Refusal) {
                    throw new RegistrationRefused($quote);
                }
                if ($quote->toPay === []) {
                    return $this->changeNow($stored, $event, $level, $quote, $by, $byStaff, $starter);
                }

                return $this->openPurchase($stored, $event, $level, $quote, $byStaff, $starter, $callerAddress);
            });
        } catch (RegistrationRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Take the new level a paid purchase of a change bought, in the transaction that completes it, and give
     * back what costs less, priced again now. Asked by {@see PricingLevelChangePurchaseType::placed()}.
     *
     * @param  PricingLevelChangePurchase  $change  The change the purchase paid for.
     * @param  ?Person  $changedBy  Who opened the purchase; null for a key alone.
     * @param  bool  $byStaff  Whether an admin or an instructor opened it, so the person is told.
     *
     * @throws RegistrationRefused Where the refunds part refuses, so the purchase's own path keeps the payment.
     */
    public function takePaid(PricingLevelChangePurchase $change, ?Person $changedBy, bool $byStaff): void
    {
        $stored = Registration::query()->whereKey($change->event_registration_id)->lockForUpdate()->firstOrFail();
        $event = Event::query()->whereKey($stored->event_id)->firstOrFail();
        $rules = $this->events->rulesOf($event);
        $level = $rules->levelOfKey($change->to_pricing_level_id) ?? throw new \LogicException('A change names a level of its event.');
        $quote = $this->rules->quote($stored, $event, $rules, $level, true);
        $back = $quote instanceof Refusal ? [] : $quote->back;
        $stored->pricing_level_id = $level->key;
        if (! $stored->without_charge && ! $quote instanceof Refusal && $quote->seatPrice !== null) {
            $stored->price_amount = $quote->seatPrice->amount;
        }
        $stored->save();
        if ($back !== []) {
            $this->registrations->giveBackPart($stored, $back, $changedBy === null ? ActedBy::system() : ActedBy::person($changedBy), 'The registration changed to another option.');
        }
        $this->changed($stored, $byStaff, $changedBy);
    }

    /**
     * Whether a registration's lines are being paid now, or a purchase of a change of it is: then nothing
     * changes it, as nothing cancels it (EVT-7).
     *
     * @param  Registration  $registration  The registration.
     * @param  ?Purchase  $except  A purchase of a change left out, as the one being paid asks; null for none.
     * @return ?Refusal `paymentUnderWay`; null where nothing is being paid.
     */
    public function underWayOf(Registration $registration, ?Purchase $except = null): ?Refusal
    {
        $lines = $this->reader->linesOf($registration);
        $unsettled = false;
        if ($lines !== []) {
            $chargeKeys = ChargeLine::query()->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $lines))->pluck('charge_id')->all();
            $unsettled = $chargeKeys !== [] && Charge::query()->whereKey(array_values(array_unique($chargeKeys)))
                ->whereNotIn('state', [PaymentsChargeState::Succeeded->value, PaymentsChargeState::Failed->value, PaymentsChargeState::Dropped->value])->exists();
            foreach ($this->ledgerReader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines)) as $figures) {
                $unsettled = $unsettled || ($figures->owed() > 0 && ! $figures->void);
            }
        }
        foreach ($this->openOf($registration) as $purchase) {
            $unsettled = $unsettled || ($purchase->id !== $except?->id && $this->purchases->chargeUnderWay($purchase));
        }

        return $unsettled ? new Refusal(RefusalCode::PaymentUnderWay, 'The payment for this registration is still going through. Try again in a few minutes.', 'A charge for its lines, or for a purchase of a change of its pricing level, is not yet settled, or a line of it is still owed.') : null;
    }

    /**
     * The seats of each level that the open purchases of changes hold at some events: one for each purchase
     * while it is open, until its time or while a charge for it is not settled, of the level it changes to.
     * Worked out when asked and never stored.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return array<int, array<int, int>> By the events' row keys, then by the levels' row keys; an event or a level none holds is left out.
     */
    public function heldSeatsByLevel(array $eventKeys): array
    {
        if ($eventKeys === []) {
            return [];
        }
        $held = [];
        foreach ($this->purchases->openNow()
            ->join('pricing_level_change_purchases', 'pricing_level_change_purchases.purchase_id', '=', 'purchases.id')
            ->whereIn('pricing_level_change_purchases.event_id', $eventKeys)
            ->selectRaw('pricing_level_change_purchases.event_id, pricing_level_change_purchases.to_pricing_level_id, count(*) as held')
            ->groupBy('pricing_level_change_purchases.event_id', 'pricing_level_change_purchases.to_pricing_level_id')->toBase()->get() as $row) {
            /** @var object{event_id: int, to_pricing_level_id: int, held: int|string} $row */
            $held[(int) $row->event_id][(int) $row->to_pricing_level_id] = (int) $row->held;
        }

        return $held;
    }

    /**
     * Change it now, nothing costing more: take the level and its seat price, give back what costs less, and
     * tell the person where an admin or an instructor changed it.
     *
     * @param  Registration  $stored  The registration, locked.
     * @param  Event  $event  Its event, locked.
     * @param  PricingLevelFacts  $level  The level it changes to.
     * @param  PricingLevelChangeQuote  $quote  What the change gives back.
     * @param  ActedBy  $by  Who changes it.
     * @param  bool  $byStaff  Whether an admin or an instructor changes it.
     * @param  ?Person  $starter  The person who changes it; null for a key alone.
     *
     * @throws RegistrationRefused Where the refunds part refuses, so nothing of the change is written.
     */
    private function changeNow(Registration $stored, Event $event, PricingLevelFacts $level, PricingLevelChangeQuote $quote, ActedBy $by, bool $byStaff, ?Person $starter): PricingLevelChanged
    {
        $stored->pricing_level_id = $level->key;
        if ($quote->seatPrice !== null) {
            $stored->price_amount = $quote->seatPrice->amount;
        }
        $stored->save();
        $creditBefore = $this->creditOf($stored);
        $refund = $quote->back === [] ? null : $this->registrations->giveBackPart($stored, $quote->back, $by->isKey() ? ActedBy::system() : $by, 'The registration changed to another option.');
        $held = $this->creditOf($stored)->minus($creditBefore);
        $toMethod = $quote->givenBack->minus($held);
        $this->changed($stored, $byStaff, $starter);
        $this->log->info('A registration changed to another pricing level', ['eventRegistrationId' => $stored->public_id, 'eventId' => $event->public_id, 'refundOrderId' => $refund?->public_id]);

        return new PricingLevelChanged($stored, $toMethod->isZero() ? null : $toMethod, $held->isZero() ? null : $held, null);
    }

    /**
     * Open the purchase of what the change costs more, which holds a seat of the new level while it is open.
     *
     * @param  Registration  $stored  The registration, locked.
     * @param  Event  $event  Its event, locked.
     * @param  PricingLevelFacts  $level  The level it changes to.
     * @param  PricingLevelChangeQuote  $quote  What the change costs.
     * @param  bool  $byStaff  Whether an admin or an instructor opens it.
     * @param  ?Person  $starter  The person who opens it; null for a key alone.
     * @param  string  $callerAddress  The caller's address.
     *
     * @throws RegistrationRefused Where the purchases part refuses.
     */
    private function openPurchase(Registration $stored, Event $event, PricingLevelFacts $level, PricingLevelChangeQuote $quote, bool $byStaff, ?Person $starter, string $callerAddress): PricingLevelChanged
    {
        $payer = $this->rules->payerOf($stored, $this->reader->linesOf($stored));
        $expiresAt = $this->days->now()->modify('+'.$this->settings->integer(RegistrationSettings::SEAT_HOLD_SECONDS).' seconds');
        $started = $this->purchases->open(new NewPurchase(
            PurchaseType::EventPricingLevelChange,
            new PurchaseSubject(PurchaseSubjectType::Event, $event->public_id, mb_substr($this->events->rulesOf($event)->title, 0, 200)),
            1,
            $payer,
            null,
            null,
            $quote->toPay,
            false,
            $expiresAt,
            [self::BY_STAFF => $byStaff, self::CHANGED_BY => $starter?->public_id],
            $starter,
            $callerAddress,
        ));
        if ($started instanceof Refusal) {
            throw new RegistrationRefused($started);
        }
        $purchase = $started->view->purchase;
        (new PricingLevelChangePurchase([
            'purchase_id' => $purchase->id,
            'event_registration_id' => $stored->id,
            'event_id' => $event->id,
            'from_pricing_level_id' => $stored->pricing_level_id,
            'to_pricing_level_id' => $level->key,
        ]))->save();
        $this->log->info('A purchase opened for a change of a registration to a dearer pricing level', ['eventRegistrationId' => $stored->public_id, 'purchaseId' => $purchase->public_id]);

        return new PricingLevelChanged($stored, null, null, $started);
    }

    /**
     * The open purchases of changes of a registration.
     *
     * @param  Registration  $registration  The registration.
     * @return list<Purchase>
     */
    private function openOf(Registration $registration): array
    {
        return array_values($this->purchases->openNow()
            ->join('pricing_level_change_purchases', 'pricing_level_change_purchases.purchase_id', '=', 'purchases.id')
            ->where('pricing_level_change_purchases.event_registration_id', $registration->id)
            ->orderBy('purchases.id')->select('purchases.*')->get()->all());
    }

    /**
     * Let go every open purchase of a change of a registration, so one change asked now stands alone and
     * an earlier one's hold of a seat ends. Asked once {@see underWayOf()} found none being paid.
     *
     * @param  Registration  $registration  The registration, locked.
     */
    private function letGoOpen(Registration $registration): void
    {
        foreach ($this->openOf($registration) as $purchase) {
            $this->purchases->endAsCanceled($this->purchases->locked($purchase));
        }
    }

    /**
     * What the ledger holds as credit given back of a registration's lines, less what refunds took back of it.
     *
     * @param  Registration  $registration  The registration.
     */
    private function creditOf(Registration $registration): Money
    {
        $lines = array_map(static fn (InvoiceLine $line): int => $line->id, $this->reader->linesOf($registration));
        $held = new Money(0, $registration->price_currency);
        if ($lines === []) {
            return $held;
        }
        foreach (Credit::query()->whereIn('given_back_of_line_id', $lines)->pluck('amount')->all() as $amount) {
            $held = $held->plus(new Money((int) $amount, $registration->price_currency));
        }

        return $held;
    }

    /**
     * Tell the person their registration changed, where an admin or an instructor changed it, naming who.
     *
     * @param  Registration  $registration  The registration, changed.
     * @param  bool  $byStaff  Whether an admin or an instructor changed it.
     * @param  ?Person  $by  Who changed it; null for a key alone.
     */
    private function changed(Registration $registration, bool $byStaff, ?Person $by): void
    {
        if ($byStaff) {
            $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::LEVEL_CHANGED, $registration->public_id, ($by->public_id ?? '').'.'.$registration->pricing_level_id.'.'.$this->days->now()->getTimestamp()));
        }
    }
}
