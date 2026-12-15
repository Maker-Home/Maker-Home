<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\PricingQuoteLine;
use App\Services\Checkout\PaymentChoice;
use App\Services\Purchases\DiscountCodePart;
use App\Services\Purchases\DonationLinePart;
use App\Services\Purchases\RefundWords;
use App\Support\Api\ShownRefusal;
use App\Support\Payments\AmountShown;
use App\Support\Payments\ShownChallenge;

/**
 * What the nonmember's side of a session's panel draws for a visitor (docs/design.md EVT-4, EVT-6, D214,
 * D243), as {@see NonmemberSides} read it, for public/sessions/nonmemberSide.blade.php. It holds words and
 * decides nothing: the price is the server's, how long the seats are held is the purchase's `expiresAt`,
 * and which agreements each person is asked to sign is the purchase's own list.
 *
 * The side is in one of these states:
 *
 * - {@see FORM}: the short form for exactly what the session asks: name and the email address typed twice,
 *   which must match; the date of
 *   birth where the session asks it; how many people the buyer brings where the session takes them; one wide
 *   button. Where the session takes a child, one line offers "Add a child", and only once it is pressed are
 *   the buyer asked whether they attend too, their date of birth where it is not asked already, and each
 *   child's name and date of birth, with "Remove" and "+ Add child" (D287). Where the hold of an
 *   earlier press ran out, one sentence above it says so. The press goes straight to the checkout page,
 *   or completes the purchase where nothing is owed, unless the purchase asks an agreement that is not
 *   signed, which the held step offers. At a session that waits by pricing level with a level sold out,
 *   the form that joins that level's waiting list stands under it ({@see WAITLIST_FORM}), so a visitor
 *   waits for that level while another still has seats (docs/design.md EVT-31).
 * - {@see HELD}: the seats are held, as a buyer who comes back without having paid sees them: until when, the email address the confirmation goes to with "Change
 *   it", each agreement asked with the offer to sign it now on its own page or later (never a tick), the
 *   total, each priced line a rule changed with its discounts, and, while no payment is under way, the
 *   discount code (<x-feature::billing.discount-code>), whose Apply and Remove act in place and redraw the side
 *   ({@see PART}); then one button that pays, or finishes where there is nothing to pay; and a way to let
 *   the seats go.
 * - {@see PAYING}: the hold's time is past and the purchase is still open, since its payment is still
 *   going through: so, and a link that checks again.
 * - {@see DONE}: the purchase is completed: they are registered, and an email was sent with a link to
 *   manage the registration and a button to confirm the address; and "Register someone else".
 * - {@see UNFULFILLED}: it was paid and what it bought could not be given: the server's words, where the
 *   money is as the server says it ({@see RefundWords}), and "Done".
 * - {@see UNKNOWN}: the seats held could not be read just now: the server's words, and a link that
 *   checks again.
 * - {@see WAITLIST}: the session's waiting list is open (docs/design.md EVT-31): "This class is full." where
 *   its seats stand full, the email address typed twice, as registering asks it, which the place's
 *   messages go to, and "Join the waiting list"; nothing is paid to join. Once joined, the side says so
 *   once, since the server gives a visitor no place in line.
 */
final readonly class NonmemberSide
{
    /** The form. */
    public const string FORM = 'form';

    /** The seats are held. */
    public const string HELD = 'held';

    /** The payment is still going through. */
    public const string PAYING = 'paying';

    /** The registration is made. */
    public const string DONE = 'done';

    /** It was paid and could not be given. */
    public const string UNFULFILLED = 'unfulfilled';

    /** The seats held could not be read just now. */
    public const string UNKNOWN = 'unknown';

    /** The session's waiting list is open, and the side joins it. */
    public const string WAITLIST = 'waitlist';

    /** The side as a part of the session's page, which its presses in place redraw. */
    public const string PART = 'eventNonmember';

    /** The side's title (D214: never "guest"). */
    public const string TITLE = 'Not a member? Register here';

    /** The line under the title. */
    public const string LINE = 'No account or password needed.';

    /** The title while the seats are held. */
    public const string HELD_TITLE = 'Your seat is held';

    /** The title while more than one seat is held. */
    public const string HELD_TITLE_SEATS = 'Your seats are held';

    /** The title once registered. */
    public const string DONE_TITLE = 'You are registered';

    /** The name of the form that holds the seats, as its refusal names it. */
    public const string START_FORM = 'startPurchase';

    /** The name of the forms on the held step, as their refusal names them. */
    public const string HELD_FORM = 'heldPurchase';

    /** The name of the form by which a visitor joins the waiting list, in its refusals and its key. */
    public const string WAITLIST_FORM = 'visitorWaitlist';

    /** The line over that form where it stands under the form that registers, since some option is sold out. */
    public const string SOLD_OUT_LINE = 'An option you want is sold out? Join its waiting list.';

    /** The name of the discount code's forms on the held step, as their refusal names them. */
    public const string CODE_FORM = 'discountCode';

    /** The name of the donation line's forms on the held step, as their refusal names them. */
    public const string DONATION_FORM = 'donation';

    /** The most children one registration brings, as the server takes them. */
    public const int MOST_CHILDREN = 8;

    /** The words before the button that adds the first child. */
    public const string CHILD_LINE = 'Bringing a child?';

    /** The button that adds the first child. */
    public const string ADD_CHILD = 'Add a child';

    /** The tick that says the buyer attends along with their children. */
    public const string ATTENDS_TOO = 'I am coming too';

    /** The button that holds the seats where there is something to pay. */
    public const string CONTINUE_PAID = 'Continue to payment';

    /** The button that holds the seats where there is nothing to pay. */
    public const string CONTINUE_FREE = 'Register';

    /** The line under the button where there is something to pay. */
    public const string AFTER_PAID = 'Your seat is held while you pay. Your confirmation comes by email.';

    /** The line under the button where there is nothing to pay. */
    public const string AFTER_FREE = 'Your confirmation comes by email.';

    /** What the side says where the hold of an earlier press ran out. */
    public const string RAN_OUT = 'Your hold expired, so your seat was released. You can start again.';

    /** What the side says once the seats are let go by a press. */
    public const string LET_GO = 'Seat released';

    /** What an agreement's row says where a parent or guardian signs it for the buyer, who is under 18, and the server gives no title. */
    public const string GUARDIAN_SIGNS_WORDS = 'A parent or guardian signs each agreement with you. Bring one when you attend.';

    /** What the held step says of the agreements asked where more than one agreement is asked. */
    public const string TO_SIGN_MANY_WORDS = 'This class requires each attendee to sign each agreement below. Sign each now, on its own page, or later.';

    /** What the held step says of signing later. */
    public const string SIGN_LATER_WORDS = 'You can also go on now and sign later, once you have confirmed your email address and signed in. It needs signing before the class.';

    /** What the held step says where an agreement must be signed before going on. */
    public const string MUST_SIGN_WORDS = 'Sign each one above to go on.';

    /** What the side says once registered. */
    public const string DONE_WORDS = 'It has a link to manage your registration, and a button that confirms your email address so you can sign in later.';

    /** What the side says where it was paid and could not be given, where the server gives no words. */
    public const string UNFULFILLED_WORDS = 'You were charged, but your registration could not be created.';

    /** The button that finishes where there is nothing to pay. */
    public const string FINISH = 'Finish registering';

    /** The button that lets the seats go. */
    public const string LET_GO_BUTTON = 'Cancel registration';

    /** The button that forgets a registration made, to register someone else. */
    public const string AGAIN_BUTTON = 'Register someone else';

    /** The button that forgets a purchase paid and not given. */
    public const string DONE_BUTTON = 'Done';

    /**
     * @param  string  $state  One of the states above.
     * @param  string  $closing  The closing line, from the session's terms; empty where there are none.
     * @param  ?ShownRefusal  $refusal  The server's refusal of the last press, drawn on the side.
     * @param  ?string  $done  What the last press did, drawn on the side.
     * @param  ?string  $notice  One sentence above the form: the hold ran out, or that the session is full; null for none.
     * @param  string  $key  The idempotency key of the side's main form.
     * @param  bool  $asksDateOfBirth  Whether the form asks the buyer's date of birth whoever comes.
     * @param  bool  $takesChildren  Whether children may come, so the form offers to add one.
     * @param  int  $childRows  How many rows the form draws for children: none until "Add a child" is pressed.
     * @param  bool  $attends  Whether the tick that the buyer attends too is ticked, where children are added.
     * @param  bool  $paid  Whether there is something to pay.
     * @param  ?string  $purchaseId  The purchase held; null in the form.
     * @param  int  $seats  How many seats are held.
     * @param  ?string  $heldUntil  Until when the seats are held, as a time of day; null where none are.
     * @param  list<array{label: string, href: string, signed: bool, required: bool, guardianSigns: bool, title?: string}>  $agreements  Each agreement asked of each attendee, in the purchase's order, for whom, its page, whether a parent or guardian signs it in the buyer's place, and its title.
     * @param  ?string  $total  The total to pay, in words; null where none is held.
     * @param  ?string  $reason  Where it could not be given, the server's words.
     * @param  ?string  $refund  Where it could not be given, where the money is, from the server's answer; null where it gave none.
     * @param  ?string  $email  Where the seats are held or it is done, the email address typed, which the confirmation goes to; null for none kept.
     * @param  list<PricingQuoteLine>  $lines  Where the seats are held, each priced line a rule changed, and a donation added, as the server priced it last.
     * @param  ?DiscountCodePart  $code  Where the seats are held and no payment is under way, the discount code; null where it is not drawn.
     * @param  ?string  $shown  Where the seats are held, the total the server priced them at, as Pay carries it back ({@see AmountShown}); null where none are.
     * @param  ?ShownChallenge  $challenge  Where the side's form pays and public checkout asks a check, the check it draws; null otherwise.
     * @param  ?DonationLinePart  $donation  Where the code is drawn and a donation is offered, the donation line; null where it is not drawn.
     * @param  ?string  $etag  While seats are held, the purchase's version tag as read, which each form that changes it carries (App\Support\Admin\RecordTags); null otherwise.
     * @param  PaymentChoice  $payChoice  Where Pay is drawn, the ways to pay offered for the purchase; on the first
     *                                    step, where there is something to pay, those offered for the
     *                                    checkout the session says its seats ask ({@see SessionPaymentChoice});
     *                                    none otherwise.
     * @param  ?string  $joinKey  On the form, at a session that waits by pricing level with a level sold out,
     *                            the idempotency key of joining that level's waiting list from under it;
     *                            null otherwise.
     */
    public function __construct(
        public string $state,
        public string $closing,
        public ?ShownRefusal $refusal,
        public ?string $done,
        public ?string $notice = null,
        public string $key = '',
        public bool $asksDateOfBirth = false,
        public bool $takesChildren = false,
        public int $childRows = 0,
        public bool $attends = true,
        public bool $paid = false,
        public ?string $purchaseId = null,
        public int $seats = 0,
        public ?string $heldUntil = null,
        public array $agreements = [],
        public ?string $total = null,
        public ?string $reason = null,
        public ?string $refund = null,
        public ?string $email = null,
        public array $lines = [],
        public ?DiscountCodePart $code = null,
        public ?string $shown = null,
        public ?ShownChallenge $challenge = null,
        public ?DonationLinePart $donation = null,
        public ?string $etag = null,
        public PaymentChoice $payChoice = new PaymentChoice([]),
        public ?string $joinKey = null,
    ) {}

    /**
     * Where the confirmation went, as the step that says they are registered says it: the address typed,
     * or their email address where none is kept.
     */
    public function doneWords(): string
    {
        return 'Open the email we sent to '.($this->email ?? 'your email address').'. '.self::DONE_WORDS;
    }

    /**
     * Where the confirmation goes, as the held step says it; null where no address was kept.
     */
    public function addressWords(): ?string
    {
        return $this->email === null ? null : 'We will send your confirmation to '.$this->email.'. It is the only way to reach this registration.';
    }

    /**
     * The side's title.
     */
    public function title(): string
    {
        return match ($this->state) {
            self::HELD => $this->seats > 1 ? self::HELD_TITLE_SEATS : self::HELD_TITLE,
            self::DONE => self::DONE_TITLE,
            default => self::TITLE,
        };
    }

    /**
     * Whether an agreement that must be signed is not signed yet, which holds the button back.
     */
    public function mustSign(): bool
    {
        foreach ($this->agreements as $agreement) {
            if ($agreement['required'] && ! $agreement['signed']) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the held step says of the agreements asked: where one agreement alone is asked, of however many
     * attendees, "This class requires each attendee to sign {title}. Sign it now, on its own page, or
     * later."; otherwise that each agreement below is signed.
     */
    public function toSignWords(): string
    {
        $titles = array_unique(array_map(static fn (array $agreement): string => $agreement['title'] ?? '', $this->agreements));
        $title = count($titles) === 1 ? reset($titles) : '';

        return $title === ''
            ? self::TO_SIGN_MANY_WORDS
            : 'This class requires each attendee to sign '.$title.'. Sign it now, on its own page, or later.';
    }

    /**
     * What an agreement's row says where a parent or guardian signs it for the buyer: by the agreement's
     * title, or, where the server gives none, that they sign each agreement with the buyer.
     *
     * @param  array{label: string, href: string, signed: bool, required: bool, guardianSigns: bool, title?: string}  $agreement  The agreement.
     */
    public static function guardianSignsWords(array $agreement): string
    {
        return ($agreement['title'] ?? '') === ''
            ? self::GUARDIAN_SIGNS_WORDS
            : 'A parent or guardian signs '.$agreement['title'].' for you. Bring one when you attend.';
    }

    /**
     * Whether any agreement asked is still for this person to sign: one a parent or guardian signs is not.
     */
    public function toSign(): bool
    {
        foreach ($this->agreements as $agreement) {
            if (! $agreement['signed'] && ! $agreement['guardianSigns']) {
                return true;
            }
        }

        return false;
    }
}
