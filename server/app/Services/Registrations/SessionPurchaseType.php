<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRepository;
use App\Contracts\Purchases\PurchaseType;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Purchases\PurchaseMadeType;
use App\Enums\Sessions\SessionState;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Jobs\Registrations\SendSessionPurchaseConfirmation;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Sessions\Session;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PricedLine;
use App\Support\People\NewPerson;
use App\Support\Purchases\AskedAgreement;
use App\Support\Purchases\PlacedPurchase;
use App\Support\Purchases\PurchaseContext;
use App\Support\Purchases\PurchaseMadeItem;
use App\Support\Refusal;
use App\Support\Registrations\SessionPurchaseDetails;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * A seat at a session as a type of purchase (EVT-3, EVT-4, EVT-6, EVT-12, AGE-6, AGR-8): what the
 * purchases part asks of the registrations part at each moment of a purchase of seats.
 *
 * Before it is paid or completed the event must still take registrations, nobody on record it names may
 * have registered meanwhile, and each attendee must still hold what a class's program requires (CERT-5);
 * one opened with a walk-in code (EVT-40) is asked with what the code lifts while its maker still teaches
 * the session and its attendance is not submitted, whether or not the code's own time has run out, since
 * the purchase holds its seat for its own. What the event asks to be signed is asked and never required
 * (CNT-7). Placing it makes the buyer where none is on record, a new person every time with the name, the
 * email as the address their messages go to, not confirmed, the date of birth typed and no sign-in; each
 * child typed, with the buyer as their guardian; and a registration for each attendee, registered by the
 * buyer, at the price the purchase gave, which the payment confirms, or placing does where nothing is
 * paid.
 */
final readonly class SessionPurchaseType implements PurchaseType
{
    /** The most characters of a statement's description. */
    private const int DESCRIPTION_LENGTH = 200;

    /**
     * @param  SessionPurchases  $purchases  The session of a purchase.
     * @param  Registrations  $registrations  Makes, confirms and cancels the registrations.
     * @param  RegistrationReader  $reader  The registrations a purchase made, and who is registered already.
     * @param  RegistrationChecks  $checks  Whether the session still takes registrations, and what it asks to be
     *                                      signed.
     * @param  PersonRepository  $people  Puts the buyer and each child on record, and finds the children on
     *                                    record.
     * @param  GuardianshipRepository  $guardians  Ties each child typed to the buyer, and says whose agreements the
     *                                             buyer signs.
     * @param  PersonAges  $ages  Whether a buyer typed is under 18.
     * @param  Dispatcher  $jobs  Pushes the confirmation.
     * @param  LoggerInterface  $log  The log.
     * @param  WalkInCodes  $walkInCodes  The walk-in code a purchase holds, and whether it still lifts what it lifts.
     */
    public function __construct(
        private SessionPurchases $purchases,
        private Registrations $registrations,
        private RegistrationReader $reader,
        private RegistrationChecks $checks,
        private PersonRepository $people,
        private GuardianshipRepository $guardians,
        private PersonAges $ages,
        private Dispatcher $jobs,
        private LoggerInterface $log,
        private WalkInCodes $walkInCodes,
    ) {}

    /**
     * Whether its event still takes registrations, no other purchase of seats there for the same people
     * or email is being paid, nobody on record it names registered meanwhile, and each attendee holds what
     * a class's program requires, an attendee typed holding none, and the event still takes the guests the
     * buyer brings. Asked under the session's lock, so of two purchases of one person only one orders a charge.
     *
     * @return ?Refusal `walkInCodeRefused` for a purchase with a walk-in code that stopped lifting
     *                  what it lifts; `registrationNotHere`, `sessionCanceled`, `sessionEnded`,
     *                  `registrationClosed`, `paymentUnderWay`, `alreadyRegistered`,
     *                  `certificationRequired` or `guestsNotAllowed`.
     */
    #[\Override]
    public function checkAvailable(PurchaseContext $purchase): ?Refusal
    {
        $session = $this->sessionOf($purchase);
        $code = $this->walkInCodes->ofPurchase($purchase->purchase->id);
        if ($code !== null && ! $this->walkInCodes->lifts($code, $session)) {
            return WalkInCodes::refused();
        }
        $walkIn = $code !== null;
        $refusal = $this->checks->openRefusal($session, $walkIn);
        if ($refusal !== null) {
            return $refusal;
        }
        $onRecord = array_values(array_filter($this->onRecord($purchase, self::details($purchase)), static fn (?Person $person): bool => $person !== null));
        $others = array_values(array_filter(
            $this->purchases->openFor($session, [...($purchase->buyer === null ? [] : [$purchase->buyer]), ...$onRecord], $purchase->purchase->email_digest),
            static fn (Purchase $other): bool => $other->id !== $purchase->purchase->id,
        ));
        $underWay = $this->purchases->underWayOf($others);
        if ($underWay !== null) {
            return $underWay;
        }
        $live = $this->reader->liveOfPeople($session->id, array_map(static fn (Person $person): int => $person->id, $onRecord));
        foreach ($onRecord as $person) {
            if (isset($live[$person->id])) {
                return new Refusal(RefusalCode::AlreadyRegistered, $person->id === $purchase->buyer?->id ? 'You are registered for this event already.' : "{$person->display_name} is registered for this event already.", 'A person this purchase names registered for the event since it was opened.');
            }
        }

        $details = self::details($purchase);
        $refusal = $walkIn ? null : $this->checks->certificationsRefusal($session, $this->onRecord($purchase, $details), $purchase->buyer, true);

        return $refusal ?? $this->checks->guestsRefusal($session, $details->guestCount);
    }

    /**
     * What the event asks to be signed: the agreements its place requires, where it asks them, then each
     * agreement a class's program asks, for each attendee it is asked of who would not be current in it,
     * attendee by attendee, an attendee not on record asked only what is for everyone (AGR-4), none of them
     * required: whether it is signed holds nothing back (EVT-12, CNT-7). A buyer under 18 is named, marked
     * that a guardian on record signs it for them, so the purchase takes no signature for it (AGR-8,
     * AGE-8). The buyer signs for each child they are a guardian of today, and is asked nothing for another
     * adult, who signs their own (AGR-5).
     *
     * @return list<AskedAgreement>
     */
    #[\Override]
    public function listRequiredAgreements(PurchaseContext $purchase): array
    {
        return $this->listRequiredAgreementsOfEach([$purchase])[$purchase->purchase->id];
    }

    /**
     * What each of some purchases of seats asks to be signed, as {@see listRequiredAgreements()} says it for one:
     * their sessions read in one statement and what those ask in a fixed number more, then each attendee of each
     * purchase judged as alone.
     *
     * @param  list<PurchaseContext>  $purchases  The purchases.
     * @return array<int, list<AskedAgreement>> By the purchase's row key.
     *
     * @throws \LogicException For a purchase of no session, which this type never opens.
     */
    #[\Override]
    public function listRequiredAgreementsOfEach(array $purchases): array
    {
        if ($purchases === []) {
            return [];
        }
        $sessionOf = $this->purchases->sessionsOf(array_map(static fn (PurchaseContext $purchase): Purchase => $purchase->purchase, $purchases));
        $sessions = [];
        $sessionKeys = [];
        foreach ($purchases as $purchase) {
            $session = $sessionOf[$purchase->purchase->id] ?? throw new \LogicException('A purchase of seats names its session.');
            $sessions[$session->id] = $session;
            $sessionKeys[$purchase->purchase->id] = $session->id;
        }
        $documentsOf = $this->checks->askedOfEach(array_values($sessions));
        $asked = [];
        foreach ($purchases as $purchase) {
            $asked[$purchase->purchase->id] = $this->askedOfAttendees($purchase, $documentsOf[$sessionKeys[$purchase->purchase->id]]);
        }

        return $asked;
    }

    /**
     * Of what a purchase's session asks to be signed, what each attendee of it is asked, as
     * {@see listRequiredAgreements()} says it.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     * @param  list<array{document: Document, version: DocumentVersion}>  $documents  What its session asks, in order.
     * @return list<AskedAgreement>
     */
    private function askedOfAttendees(PurchaseContext $purchase, array $documents): array
    {
        if ($documents === []) {
            return [];
        }
        $details = self::details($purchase);
        $asked = [];
        foreach ($this->onRecord($purchase, $details) as $attendee => $person) {
            // The buyer signs for themselves and for each child they are a guardian of today, and for
            // nobody else: another adult registered along signs their own (EVT-3, AGR-5).
            if ($attendee !== 0 && $person !== null && ! $this->guardsToday($purchase->buyer, $person)) {
                continue;
            }
            $left = $this->checks->notCurrentIn($documents, $person);
            foreach ($left as $one) {
                $asked[] = new AskedAgreement($one['version'], $attendee, false, $attendee === 0 && $this->buyerUnder18($person, $details));
            }
        }

        return $asked;
    }

    /**
     * None: a seat gives no sign-in; a visitor who buys one is put on record without one.
     */
    #[\Override]
    public function grantsSignIn(PurchaseContext $purchase): bool
    {
        return false;
    }

    /**
     * Lock its session's row, before any payer's lock: the order every path that takes a seat keeps.
     */
    #[\Override]
    public function lockForPlacing(PurchaseContext $purchase): void
    {
        $this->purchases->lockSessionOf($purchase->purchase);
    }

    /**
     * Make the people and the registrations, and bill each line for its registration. It always makes
     * them: what should not stand once placed is undone by {@see afterPlaced()}.
     *
     * @param  PurchaseContext  $purchase  The purchase, with what was typed.
     *
     * @throws \LogicException Where what it names is off the record, or a child cannot be tied to the
     *                         buyer; the purchases part then keeps the payment as a credit awaiting a
     *                         decision.
     */
    #[\Override]
    public function place(PurchaseContext $purchase): PlacedPurchase
    {
        $session = $this->sessionOf($purchase);
        $details = self::details($purchase);
        $buyer = $purchase->buyer ?? $this->people->create(new NewPerson(
            (string) $purchase->details?->name,
            $details->dateOfBirth,
            $purchase->details?->email,
        ));
        $people = [0 => $buyer];
        foreach ($details->typedChildren as $place => $child) {
            $made = $this->people->create(new NewPerson($child->name, $child->dateOfBirth));
            $tied = $this->guardians->add($buyer, $made);
            if ($tied instanceof Refusal) {
                throw new \LogicException("A child of a purchase could not be tied to its buyer: {$tied->code->value}.");
            }
            $people[$place + 1] = $made;
        }
        foreach ($details->attendeeIds as $place => $childId) {
            $people[$place + 1] = $this->people->find($childId) ?? throw new \LogicException('A child a purchase names is no longer on record.');
        }
        $registrations = [];
        $made = [];
        foreach ($details->seated() as $attendee) {
            $person = $people[$attendee] ?? throw new \LogicException('A seat of a purchase names nobody.');
            $registrations[$attendee] = $this->registrations->makeForPurchase($session, $person, $buyer, $details->levelKeys[$attendee] ?? throw new \LogicException('A seat of a purchase names its pricing level.'), $details->priceFor[$attendee], $details->prices[$attendee], $purchase->purchase->id, $attendee === 0 ? $details->guestCount : 0);
            $made[] = new PurchaseMadeItem(PurchaseMadeType::SessionRegistration, $registrations[$attendee]->public_id);
        }
        $items = [];
        foreach ($purchase->lines as $position => $line) {
            $registration = $registrations[$details->lineAttendees[$position] ?? -1] ?? throw new \LogicException('A line of a purchase is for no seat.');
            $items[] = new DueItem($line->item->type, $registration->public_id, $line->item->words, $line->item->amount);
        }
        if (array_sum(array_map(static fn (PricedLine $line): int => $line->total()->amount, $purchase->lines)) <= 0) {
            array_map($this->registrations->confirmPlaced(...), array_values($registrations));
        }
        $this->log->info('A purchase of seats placed', ['purchaseId' => $purchase->purchase->public_id, 'registrations' => count($registrations)]);

        return new PlacedPurchase($buyer, $people, LedgerInvoiceType::Registration, $items, AgreementSigningPlace::Registering, $made);
    }

    /**
     * Once it is placed: where its session was canceled meanwhile, cancel each registration it made with
     * everything given back, by the path a canceled session uses; otherwise tell the buyer, by the
     * purchase's confirmation where the buyer typed who they are, and by each registration's own notice
     * where they were signed in.
     */
    #[\Override]
    public function afterPlaced(PurchaseContext $purchase): void
    {
        $session = $this->sessionOf($purchase);
        $registrations = $this->reader->ofPurchase($purchase->purchase->id);
        if ($session->state() === SessionState::Canceled) {
            $buyer = $purchase->buyer ?? throw new \LogicException('A placed purchase names its buyer.');
            foreach ($registrations as $registration) {
                $canceled = $this->registrations->cancelForCanceledSession($registration, ActedBy::person($buyer), (string) ($session->cancel_reason ?? 'The event was canceled.'));
                if ($canceled instanceof Refusal) {
                    $this->log->error('A registration a purchase made for a canceled event was not canceled', ['registrationId' => $registration->public_id, 'code' => $canceled->code->value]);
                }
            }

            return;
        }
        if ($purchase->purchase->started_by_person_id === null) {
            $this->jobs->dispatch(new SendSessionPurchaseConfirmation($purchase->purchase->public_id));

            return;
        }
        foreach ($registrations as $registration) {
            $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::REGISTERED, $registration->public_id));
        }
    }

    /**
     * The session's public id, which the checkout guard counts by.
     *
     * @throws \LogicException When the purchase names no session, which a purchase of seats always does.
     */
    #[\Override]
    public function getSessionId(PurchaseContext $purchase): string
    {
        return $purchase->purchase->subject_reference ?? throw new \LogicException('A purchase of seats names its session.');
    }

    /**
     * What the payer's statement says: the registration and the session's title.
     */
    #[\Override]
    public function description(PurchaseContext $purchase): string
    {
        return mb_substr('Registration for '.$purchase->purchase->subject_name, 0, self::DESCRIPTION_LENGTH);
    }

    /**
     * The details the purchase keeps of its own.
     */
    private static function details(PurchaseContext $purchase): SessionPurchaseDetails
    {
        return SessionPurchases::detailsOf($purchase->typed());
    }

    /**
     * Each attendee who takes a seat, by attendee, with the person on record where there is one and null
     * for one typed.
     *
     * @return array<int, ?Person>
     */
    private function onRecord(PurchaseContext $purchase, SessionPurchaseDetails $details): array
    {
        $people = [];
        foreach ($details->seated() as $attendee) {
            $people[$attendee] = match (true) {
                $attendee === 0 => $purchase->buyer,
                $details->attendeeIds !== [] => $this->people->find($details->attendeeIds[$attendee - 1] ?? ''),
                default => null,
            };
        }

        return $people;
    }

    /**
     * Whether the buyer is a guardian on record of a person not known to be an adult, today: the one other
     * person whose agreements a buyer signs (AGR-8).
     *
     * @param  ?Person  $buyer  The buyer on record; null for one typed.
     * @param  Person  $person  The person on record registered along.
     */
    private function guardsToday(?Person $buyer, Person $person): bool
    {
        return $buyer !== null
            && ! $this->ages->isKnownAdult($person)
            && in_array($buyer->id, array_map(static fn (Person $guardian): int => $guardian->id, $this->guardians->getGuardians($person)), true);
    }

    /**
     * Whether the buyer is known to be under 18: by their record, or by the date of birth they typed.
     *
     * @param  ?Person  $buyer  The buyer on record; null for one typed.
     * @param  SessionPurchaseDetails  $details  The purchase's details.
     */
    private function buyerUnder18(?Person $buyer, SessionPurchaseDetails $details): bool
    {
        if ($buyer !== null) {
            return $this->ages->isKnownUnder18($buyer);
        }

        return $details->dateOfBirth !== null && $this->ages->isKnownUnder18(new Person(['name' => 'Buyer', 'date_of_birth' => $details->dateOfBirth->format('Y-m-d')]));
    }

    /**
     * The session of a purchase of seats.
     *
     * @throws \LogicException For a purchase of no session, which this type never opens.
     */
    private function sessionOf(PurchaseContext $purchase): Session
    {
        return $this->purchases->sessionOf($purchase->purchase) ?? throw new \LogicException('A purchase of seats names its session.');
    }
}
