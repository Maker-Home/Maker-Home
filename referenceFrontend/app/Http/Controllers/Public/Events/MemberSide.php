<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\HeldUpRegistration;
use App\ApiClient\PricingQuoteWithCredit;
use App\ApiClient\RegistrationRestsOn;
use App\Services\Checkout\PaymentChoice;
use App\Services\Purchases\DiscountCodePart;
use App\Services\Purchases\DonationLinePart;
use App\Support\Api\ShownRefusal;
use App\Support\Payments\AmountShown;
use App\Support\Portal\NoShowAppealWords;

/**
 * What the member's side of an event's panel draws for the person signed in (docs/design.md EVT-3,
 * EVT-7, EVT-12, AGE-6), as {@see MemberSides} read it from the server, for
 * public/events/memberSide.blade.php. It holds words and decides nothing: whether the person may register
 * and what is missing are the server's `yours`, the amount is the server's quote, the saved card is the
 * one the server lists, and what is given back is said from the event's terms.
 *
 * The side is in one of these states:
 *
 * - {@see REGISTER}: the person may register: who is attending where the server names other people they may register
 *   (`yours.others`, EVT-3, EVT-12), the saved card as
 *   the chosen row and another card under it, or another card alone where none is saved, and one button whose words carry the amount ("Register and pay $160"), or "Register"
 *   where there is nothing to pay. Where the server names an agreement as still to sign, the side says so
 *   by its title and offers to sign it now, on its own page, or to register and sign it later; the button is the same.
 *   Where there is something to pay and the person was not let in with an event walk-in code, the
 *   discount code and the donation line (docs/design.md PAY-17, PAY-18), and, with a code or a donation
 *   kept, the quote's lines and total; every figure is the quote's.
 * - {@see MISSING}: the server says they may not register now: what is missing, in its own words, in
 *   place of the button.
 * - {@see BLOCKED}: the server says a block from registering for missed classes holds for them
 *   (`registrationBlocked`, EVT-21): "Register" drawn disabled, and the server's words under it, unless
 *   the refusal of the last press already says them at the top of the side.
 * - {@see REGISTERED}: they are registered: so, when and where, and "Cancel my registration" behind a box
 *   that says what is given back, nothing given back included. Where the server says they may cancel no
 *   more (`yours.registration.mayCancel`), one sentence says it is too late in place of the button. The
 *   registration says what it rests on and what depends on it (CERT-5), and where later registrations
 *   rest on it the box warns that it cancels them too, and its button says so. Straight after registering with an agreement still to sign, the
 *   confirmation reminds them once, with the way to sign it. Where the class is over and they were marked
 *   a no-show (`yours.registration.noShow`, EVT-21), the side says "No-show", or "Excused", and beside it Appeal while
 *   it may be appealed and no appeal is on file, or the appeal's status once one is (EVT-22).
 * - {@see PAYING}: the payment of their registration is still going through: the head says the payment
 *   is in progress, the sentence that the registration is confirmed once it is, and no cancel.
 * - {@see UNKNOWN}: the server did not say what the event is to them: one sentence, and no button.
 * - {@see WAITING}: the charge of their last press, or the payment of the seat held for another card, is still being settled: that it is taking longer than
 *   usual and nothing needs paying again, a link that checks again, and the page checks again by itself.
 * - {@see JOIN}: the event is full and its waiting list open to them (docs/design.md EVT-31): "This class
 *   is full." where its seats stand full, and "Join the waiting list"; nothing is paid to join.
 * - {@see WAITLISTED}: they stand on its waiting list: their place in line, or the seat offered to them
 *   and until when with "Take the seat"; and "Leave the waiting list", which declines a seat offered.
 *
 * Where everyone waiting is told and a seat is open to them, the side is {@see REGISTER} with the
 * sentence that the first to sign up has it, and "Leave the waiting list" after the form.
 */
final readonly class MemberSide
{
    /** The person may register. */
    public const string REGISTER = 'register';

    /** The server says what keeps the person from registering. */
    public const string MISSING = 'missing';

    /** The server says a block from registering for missed classes holds for the person. */
    public const string BLOCKED = 'blocked';

    /** The person is registered, and it is confirmed. */
    public const string REGISTERED = 'registered';

    /** The person is registered, and the payment is going through. */
    public const string PAYING = 'paying';

    /** The server did not say what the event is to the person. */
    public const string UNKNOWN = 'unknown';

    /** The charge of the person's last press is still being settled. */
    public const string WAITING = 'waiting';

    /** The event is full, and the person may join its waiting list. */
    public const string JOIN = 'join';

    /** The person stands on the event's waiting list. */
    public const string WAITLISTED = 'waitlisted';

    /** The name of the forms of the waiting list, as their refusal names them. */
    public const string WAITLIST_FORM = 'waitlist';

    /** How many seconds the page waits before it checks the charge again by itself. */
    public const int CHECK_AGAIN_SECONDS = 3;

    /** The name of the form that registers, as its refusal names it. */
    public const string REGISTER_FORM = 'register';

    /** The name of the form that cancels, as its refusal names it. */
    public const string CANCEL_FORM = 'cancelRegistration';

    /** The choice of paying with the saved card. */
    public const string SAVED = 'saved';

    /** The choice of paying with a card typed at the checkout. */
    public const string ANOTHER = 'another';

    /** The legend of the ways to pay drawn under the choice of the card, which carries "Pay with" itself. */
    public const string PLUGIN_LEGEND = 'Payment company';

    /** What the side says of signing the one agreement later. */
    public const string SIGN_LATER_WORDS = 'You can also register now and sign it later. You need to sign it before the class.';

    /** What the side says above the list where more than one agreement is still to sign. */
    public const string TO_SIGN_MANY_WORDS = 'Before the class, sign:';

    /** What the side says of signing them later, where more than one is still to sign. */
    public const string SIGN_MANY_LATER_WORDS = 'You can also register now and sign them later. You need to sign each before the class.';

    /** What the confirmation says above the list where more than one agreement is still to sign. */
    public const string REMINDER_MANY_WORDS = 'You still need to sign these before the class:';

    /** What the side says while a payment goes through. */
    public const string PAYING_WORDS = 'Your payment is going through. Your registration is confirmed once it is.';

    /** The side's head where the person may register, or nothing is known yet. */
    public const string REGISTER_TITLE = 'Register';

    /** The side's head where the registration is confirmed: the panel's mark says "You are registered". */
    public const string REGISTERED_TITLE = 'Your registration';

    /** The side's head while the payment of the registration goes through. */
    public const string PAYING_TITLE = 'Payment in progress';

    /** What the side says, with no button, while a payment for a seat the person bought here is going through. */
    public const string UNDER_WAY_WORDS = 'A payment for a seat at this event is still going through. Wait for it to finish.';

    /** What the side says, in place of the cancel button, where the server says the person may cancel no more. */
    public const string TOO_LATE_WORDS = 'This event has started, so it is too late to cancel your registration.';

    /** The name of the discount code's forms, as their refusal names them. */
    public const string CODE_FORM = 'discountCode';

    /** The name of the donation line's forms, as their refusal names them. */
    public const string DONATION_FORM = 'donation';

    /** The form's field that carries the amount the page drew from an event walk-in code's read. */
    public const string AMOUNT_FIELD = 'walkInAmount';

    /** The form's field that carries the amount the page drew from the price quote for the card ({@see AmountShown}). */
    public const string SHOWN_FIELD = 'shown';

    /** The form's field that carries whom the price quote of {@see SHOWN_FIELD} was for: their ids, or nothing for the person alone. */
    public const string SHOWN_FOR_FIELD = 'shownFor';

    /** What the side says under who may attend where it lists another adult and the event asks something to be signed. */
    public const string ADULTS_SIGN = 'Each adult signs their own agreements. They get a link by email and can sign at check-in.';

    /** What the side says to a person on a family account whose date of birth is not on record. */
    public const string ADD_DATE_OF_BIRTH = 'Add your date of birth to your profile to register other people on your family account.';

    /** What the side says under a child's name. */
    public const string UNDER_18 = 'Under 18';

    /** What the side says under a child's name whom the event takes only with a guardian. */
    public const string WITH_GUARDIAN = 'Under 18. Comes with a guardian.';

    /** What the side says where the server did not say what the event is to the person. */
    public const string UNKNOWN_WORDS = 'Whether you can register cannot be told just now. Try again in a minute.';

    /**
     * @param  string  $state  One of the states above.
     * @param  ?string  $missing  What keeps the person from registering, in the server's words; null where nothing does.
     * @param  ?string  $registrationId  The person's registration; null where they hold none.
     * @param  ?string  $method  The saved card, as its row says it ("Visa ending 4242"); null where none is drawn.
     * @param  list<array{documentId: string, title: string, href: string}>  $toSign  Each agreement the server names as still to sign, in its order: its document, its title, the page that signs it, which comes back to this panel; empty where nothing is offered.
     * @param  ?string  $button  What the button says; null where there is no button.
     * @param  list<array{id: string, name: string, own: bool, disabled: bool, words: ?string}>  $who  Who
     *                                                                                                 may attend, where the server names other people the person may register: themselves first,
     *                                                                                                 then each other person in the server's order, adults first; each drawn disabled where the
     *                                                                                                 server says they cannot be registered now, with its words, or a child's "Under 18"; empty
     *                                                                                                 for themselves alone.
     * @param  string  $closing  The closing line, from the event's terms.
     * @param  ?string  $givenBack  What canceling now gives back, said before the press; null where no
     *                              cancel is offered.
     * @param  ?string  $registeredLine  When and where, for a person registered; null otherwise.
     * @param  ?ShownRefusal  $refusal  The server's refusal of the last press, drawn on the side.
     * @param  ?string  $done  What the last press did, drawn on the side.
     * @param  string  $key  The idempotency key of the side's one form.
     * @param  ?string  $chargeId  What is still being settled, which the page checks again: the charge, or
     *                             for a seat held for another card the event; null otherwise.
     * @param  bool  $mayCancel  Whether the server says the person may cancel their registration now; false where they hold none.
     * @param  bool  $paid  Whether registering has something to pay, so the side offers the cards.
     * @param  list<RegistrationRestsOn>  $restsOn  What the person's confirmed registration rests on, as
     *                                              `yours` answers it; empty where it rests on nothing.
     * @param  list<HeldUpRegistration>  $heldUp  The person's later registrations that rest on it, as
     *                                            `yours` answers them; empty where none does.
     * @param  array{later: list<array{title: string, day: string}>, refused: bool}  $later  The later
     *                                                                                       registrations
     *                                                                                       its cancel
     *                                                                                       takes with it.
     * @param  ?string  $waitlistWords  What the waiting list is to them: full, their place, the seat
     *                                  offered, or the seat open; null for nothing to say.
     * @param  ?string  $waitlistEntryId  Their place on the waiting list, which "Leave the waiting list"
     *                                    ends; null where they stand on none.
     * @param  bool  $offered  Whether a seat is offered to them, so the side draws "Take the seat".
     * @param  ?string  $walkInAmount  For a person let in with an event walk-in code, the amount the button
     *                                 says, drawn from the code's read, as the form carries it back
     *                                 ({@see WalkInCodes::shownAs()}); null otherwise.
     * @param  ?array{0: string, 1: string}  $walkInCredit  The credit that comes off the price, the code's read's
     *                                                      or the quote's, and what they pay, in words, drawn
     *                                                      below the price; null where none comes off.
     * @param  ?string  $noShowWords  "No-show" or "Excused", where the server marks the person's registration a no-show; null otherwise.
     * @param  bool  $appealOffered  Whether Appeal is offered beside it ({@see NoShowAppealWords::offered()}).
     * @param  ?string  $appealStatus  The appeal on file, in words ("Appeal sent"); null where none is.
     * @param  ?string  $shown  For a person registering without a code, the amount the price quote gave for the
     *                          card, as the form carries it back ({@see AmountShown}); null otherwise.
     * @param  string  $shownFor  Whom that amount is for: the ids of the people ticked,
     *                            or nothing for the person alone, as the form carries it back
     *                            ({@see SHOWN_FOR_FIELD}).
     * @param  ?DiscountCodePart  $code  The discount code, where the side registers with something to pay
     *                                   and no event walk-in code; null where it is not drawn.
     * @param  ?DonationLinePart  $donation  The donation line, where the code is drawn and a donation is
     *                                       offered; null where it is not drawn.
     * @param  ?PricingQuoteWithCredit  $quote  The quote whose lines the side draws, where a code or a
     *                                          donation is kept; null where the side draws the amount alone.
     * @param  list<string>  $party  Whom the quote is for, where the person chose who is coming: the
     *                               ids ticked; empty for the person alone.
     * @param  PaymentChoice  $payChoice  The ways to pay offered for the seats' checkout ({@see EventPaymentChoice}):
     *                                    where the side registers with something to pay, shown while
     *                                    "Another card" is chosen, and where a seat is offered, in "Take
     *                                    the seat"; none otherwise.
     * @param  ?string  $waitlistEntryTag  The version tag of their place on the waiting list, as `yours`
     *                                     answers it, which "Leave the waiting list" sends back; null for none.
     * @param  ?string  $registrationTag  The version tag of their registration, as `yours` gives it with the
     *                                    registration, which Cancel sends back; null where they hold none.
     * @param  bool  $adultsSign  Whether the side says under who may attend that each adult signs their own
     *                            agreements ({@see ADULTS_SIGN}): the list holds another adult and the
     *                            event asks something to be signed.
     * @param  bool  $askDateOfBirth  Whether the side asks the person to add their date of birth to their
     *                                profile ({@see ADD_DATE_OF_BIRTH}): they are on a family account, their
     *                                record has none, and the server names nobody else they may register.
     * @param  ?string  $joinKey  The idempotency key of "Join the waiting list for" a sold-out pricing level,
     *                            where the side registers at an event that waits by level and the person
     *                            holds no place (docs/design.md EVT-31); null otherwise.
     * @param  ?string  $waitlistLevelId  The pricing level of their place, where it waits in a level's list: a
     *                                    seat offered is taken at that level, so "Take the seat" sends it for
     *                                    each person and offers no choice; null otherwise.
     * @param  ?string  $priceNote  The words of a discount that applied by itself, as a person with an affiliation is given
     *                              ("Student price"), drawn under the price in place of "member price"; null for none.
     */
    public function __construct(
        public string $state,
        public ?string $missing,
        public ?string $registrationId,
        public ?string $method,
        public array $toSign,
        public ?string $button,
        public array $who,
        public string $closing,
        public ?string $givenBack,
        public ?string $registeredLine,
        public ?ShownRefusal $refusal,
        public ?string $done,
        public string $key,
        public ?string $chargeId = null,
        public bool $mayCancel = false,
        public bool $paid = false,
        public array $restsOn = [],
        public array $heldUp = [],
        public array $later = ['later' => [], 'refused' => false],
        public ?string $waitlistWords = null,
        public ?string $waitlistEntryId = null,
        public bool $offered = false,
        public ?string $walkInAmount = null,
        public ?string $noShowWords = null,
        public bool $appealOffered = false,
        public ?string $appealStatus = null,
        public ?array $walkInCredit = null,
        public ?string $shown = null,
        public string $shownFor = '',
        public ?DiscountCodePart $code = null,
        public ?DonationLinePart $donation = null,
        public ?PricingQuoteWithCredit $quote = null,
        public array $party = [],
        public PaymentChoice $payChoice = new PaymentChoice([]),
        public ?string $waitlistEntryTag = null,
        public ?string $registrationTag = null,
        public bool $adultsSign = false,
        public bool $askDateOfBirth = false,
        public ?string $joinKey = null,
        public ?string $waitlistLevelId = null,
        public ?string $priceNote = null,
    ) {}

    /**
     * The hidden fields the forms of the code and the donation carry back, so the side is drawn again for
     * the same people: who was ticked, where the person chose; none for the person alone.
     *
     * @return array<string, string|list<string>>
     */
    public function partyFields(): array
    {
        return $this->party === [] ? [] : ['whoAsked' => '1', 'who' => $this->party];
    }

    /**
     * What the side says of the one agreement still to sign, by its title; for the confirmation's
     * reminder ($reminder) the reminder's. Empty where nothing is still to sign.
     *
     * @param  bool  $reminder  Whether it is the confirmation's reminder.
     */
    public function oneToSignWords(bool $reminder): string
    {
        $sign = $this->toSign[0] ?? null;

        return $sign === null ? '' : self::toSignWords($sign['title'], $reminder);
    }

    /**
     * What a side says of one agreement still to sign, by the title the server gives it: "You have not
     * signed Membership agreement yet.", or, for the confirmation's reminder ($reminder), "You still need
     * to sign Membership agreement before the class."
     *
     * @param  string  $title  The agreement's title, as the server names it.
     * @param  bool  $reminder  Whether it is the confirmation's reminder.
     */
    public static function toSignWords(string $title, bool $reminder): string
    {
        return $reminder ? 'You still need to sign '.$title.' before the class.' : 'You have not signed '.$title.' yet.';
    }

    /**
     * Whether the side holds the form that registers.
     */
    public function registers(): bool
    {
        return $this->state === self::REGISTER && $this->button !== null;
    }

    /**
     * Whether the side offers "Cancel my registration": the registration is confirmed and the server
     * says the person may cancel it now.
     */
    public function cancels(): bool
    {
        return $this->state === self::REGISTERED && $this->mayCancel;
    }

    /**
     * Whether the person holds a registration, confirmed or still being paid.
     */
    public function registered(): bool
    {
        return in_array($this->state, [self::REGISTERED, self::PAYING], true);
    }

    /**
     * Whether the registration is confirmed, which the panel's mark "You are registered" says.
     */
    public function confirmed(): bool
    {
        return $this->state === self::REGISTERED;
    }

    /**
     * The side's head: what is true of the person now, so that only the panel's mark says "You are
     * registered", and only once the registration is confirmed.
     */
    public function title(): string
    {
        return match ($this->state) {
            self::REGISTERED => self::REGISTERED_TITLE,
            self::PAYING => self::PAYING_TITLE,
            default => self::REGISTER_TITLE,
        };
    }

    /**
     * What the last press did, as the side draws it: null where it would only repeat the sentence the side
     * draws, or say the person is registered where the side holds their registration: once it is
     * confirmed the panel's mark says so, and while its payment goes through they are not registered yet.
     */
    public function shownDone(): ?string
    {
        if ($this->done === null || ($this->registered() && $this->done === RegisterForEvent::DONE) || $this->done === $this->sentence()) {
            return null;
        }

        return $this->done;
    }

    /**
     * The server's words under the disabled "Register" of a person a block holds for: null where the side
     * is not blocked, or where the refusal of the last press, drawn at the top of the side, says the same.
     */
    public function blockedWords(): ?string
    {
        if ($this->state !== self::BLOCKED || $this->missing === $this->refusal?->message) {
            return null;
        }

        return $this->missing;
    }

    /**
     * The one sentence the side draws in place of a form, where it draws one.
     */
    public function sentence(): ?string
    {
        return match ($this->state) {
            self::MISSING => $this->missing,
            self::PAYING => self::PAYING_WORDS,
            self::UNKNOWN => self::UNKNOWN_WORDS,
            self::WAITING => ChargeOutcome::WAITING,
            default => null,
        };
    }
}
