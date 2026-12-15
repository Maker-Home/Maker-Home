<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Waitlist;

use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\ApiClient\SinglePurposeLinkType;
use App\ApiClient\WaitlistEntry;
use App\ApiClient\WaitlistEntryState;
use App\ApiClient\WaitlistPurchaseState;
use App\Http\Controllers\Public\Sessions\NonmemberSides;
use App\Http\Controllers\Public\Sessions\SessionPaymentChoice;
use App\Http\Controllers\Public\Sessions\WaitlistWords;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\ChallengePages;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\PaymentChoice;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Payments\ShownChallenge;
use App\Support\Sessions\PricingLevelChoices;
use Illuminate\Contracts\Session\Session as SessionStore;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /waitlist/{sessionWaitlistEntryId}`: the page the link in a waiting list's message opens, for a place
 * joined without signing in (docs/design.md EVT-31, SEC-32). It reads that one place with the link's token
 * (`readSessionWaitlistEntry`), never with the token of whoever is signed in through this browser, and says
 * what the server answered and decides nothing: the session's title, with a link to its page; how many seats
 * the place is for; and where it stands, by the server's state alone. Waiting, its place in line and
 * "Leave the list". A seat offered to it alone, until when it is held, with "Take the seat" and "No
 * thanks"; a seat offered to everyone waiting, that the first to take it has it, with "Take the seat" and
 * "Leave the list". Ended, what the state says, and nothing to press.
 *
 * A place in a pricing level's list names its level, and its seat is taken at that level; a place in the
 * session's own list, at a session with several levels, chooses one for each seat as the seat is taken.
 *
 * Take the seat asks the buyer's name, as the server asks it of a place joined without signing in, and
 * their date of birth where the session asks it, and goes on to the purchase's own pages ({@see
 * TakeOfferedSeat}); it is a page of its own. Where the session has a price and public checkout asks this
 * visitor a check, Take the seat starts a public checkout, so its form draws the check and the button is
 * disabled until it answers ({@see ChallengePages}). Where the seat costs something, its form draws the ways to pay
 * offered for the seat's checkout, as the session says it asks, where there is more than one ({@see SessionPaymentChoice}). No thanks and Leave the list are behind the kit's "are you
 * sure" box and act in place, drawing the place's part again ({@see PART}). A place taken says what the
 * server answers of its purchase: the server ends the place as taken when the purchase opens, before it is
 * paid, so the seat is said to be the person's only once the purchase is paid, the place waits on the
 * registration while it is open, and says the seat was offered on where it ended unpaid. Where this browser holds no token
 * for the place, or the API no longer takes it, the page says the link no longer works.
 */
final readonly class ShowWaitlistPlace
{
    /** The start of each seat's key in the choice of pricing level, numbered from 1. */
    public const string LEVEL_KEY = 'seat';

    /** The page's title. */
    public const string TITLE = 'Your place on the waiting list';

    /** The place's part, which leaving draws again in place. */
    public const string PART = 'waitlistPlace';

    /** The name of the page's forms, for a refusal shown on the place. */
    public const string FORM = 'waitlistPlace';

    /** The button that declines a seat held for the place alone. */
    public const string NO_THANKS = 'No thanks';

    /** The button that leaves the list, while waiting or where everyone waiting is told. */
    public const string LEAVE = 'Leave the list';

    /** The title of the box that confirms leaving. */
    public const string LEAVE_TITLE = 'Give up your place on the waiting list?';

    /** What the box says where a seat is offered. */
    public const string PASSES_ON = 'The seat passes to the next person.';

    /** The way out of the box that keeps the place. */
    public const string KEEP = 'Keep my place';

    /** What a place left says. */
    public const string LEFT = 'You left the list.';

    /** What a place taken says while its purchase is open, which names no seat as the person's before its purchase is paid or completed. */
    public const string TAKEN = 'You took the offer. The seat is yours once its registration is finished, and its confirmation comes by email.';

    /** What a place taken says once its purchase is paid. */
    public const string PAID = 'The seat is yours. Its confirmation comes by email.';

    /** What a place taken says where its purchase ended unpaid. */
    public const string ENDED_UNPAID = 'The registration was not finished, so the seat was offered to the next person.';

    /** What a place says whose session no longer takes registrations. */
    public const string CLOSED = 'This session is no longer taking registrations.';

    /** What the page says where the link's token is gone or refused. */
    public const string NOT_WORKING = 'This link no longer works. Open the link in your email again.';

    /**
     * @param  LinkApi  $links  The API with the link's token, and with none for the session.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key Take the seat sends once.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  ClockInterface  $clock  Now.
     * @param  SessionStore  $sessionStore  What the last press left.
     * @param  Factory  $views  Blade.
     * @param  CheckoutStarts  $starts  The ways to pay the seat is paid through.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private SessionStore $sessionStore,
        private Factory $views,
        private CheckoutStarts $starts,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a press refused.
     * @param  string  $sessionWaitlistEntryId  The place the link is for.
     */
    public function __invoke(Request $request, string $sessionWaitlistEntryId): Response
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $token = $this->tokens->tokenFor($sessionWaitlistEntryId, SinglePurposeLinkType::WaitlistEntry->value, $now->getTimestamp());
        if ($token === null) {
            return $this->page([]);
        }
        $entry = $this->links->client($token)->readSessionWaitlistEntry($sessionWaitlistEntryId);
        if ($entry instanceof Refusal) {
            return $this->page(['readRefusal' => $this->refusals->forPerson($entry, 'readSessionWaitlistEntry')]);
        }
        $offered = WaitlistWords::offered($entry);
        $session = $offered ? $this->links->client(null)->readSession($entry->session->id) : null;

        return $this->page([
            'entry' => $entry,
            'seats' => $entry->quantity === 1 ? 'For 1 seat.' : 'For '.$entry->quantity.' seats.',
            'stateWords' => self::stateWords($entry, $this->organization->zone(), $now),
            'offered' => $offered,
            'leave' => self::leave($entry),
            'asksDateOfBirth' => $session instanceof Session && $session->dateOfBirthAsked === true,
            'takeKey' => $offered ? $this->keys->forForm($request, self::FORM) : '',
            'challenge' => $session instanceof Session ? $this->challenge($request, $session) : null,
            'payChoice' => $session instanceof Session && NonmemberSides::paid($session) ? SessionPaymentChoice::of($this->starts->offered($this->links->client(null)), $session) : PaymentChoice::none(),
            'levelEvent' => $session instanceof Session && $entry->pricingLevel === null && PricingLevelChoices::several($session) ? $session : null,
            'levelPeople' => self::levelPeople($entry->quantity),
        ]);
    }

    /**
     * The seats a choice of pricing level is drawn for, where the place waits in the session's own list and
     * the session offers several levels (docs/design.md EVT-31, EVT-43): each by its key, "seat1" first, and
     * the words that name it (public.events.levelChoice).
     *
     * @param  int  $quantity  The seats the place is for.
     * @return list<array{0: string, 1: string}>
     */
    public static function levelPeople(int $quantity): array
    {
        $people = [];
        for ($seat = 1; $seat <= max(1, $quantity); $seat++) {
            $people[] = [self::LEVEL_KEY.$seat, 'seat '.$seat];
        }

        return $people;
    }

    /**
     * The levels chosen for the seats, in their order, as {@see TakeOfferedSeat} sends them; none where
     * the form chose none, so the server takes the place's own level.
     *
     * @param  array<array-key, mixed>|string|null  $sent  What the form sent under {@see PricingLevelChoices::OF_FIELD}.
     * @return list<string>
     */
    public static function levelsSent(mixed $sent): array
    {
        $keys = [];
        while (is_array($sent) && array_key_exists(self::LEVEL_KEY.(count($keys) + 1), $sent)) {
            $keys[] = self::LEVEL_KEY.(count($keys) + 1);
        }

        return PricingLevelChoices::sentFor($sent, $keys);
    }

    /**
     * The check Take the seat draws, where the session has a price and public checkout asks this visitor
     * one; null otherwise. How public checkout stands is read only where the organization's answer says a
     * check is asked.
     *
     * @param  Request  $request  The page's request, whose answer then allows the check's host.
     * @param  Session  $session  The session the seat is offered for.
     */
    private function challenge(Request $request, Session $session): ?ShownChallenge
    {
        return NonmemberSides::paid($session) && ChallengePages::asked($this->organization->organization())
            ? ChallengePages::shown($request, $this->links->client(null)->readCheckoutState())
            : null;
    }

    /**
     * Where the place stands, in words, by the server's state alone, and for a place taken by where its
     * purchase stands.
     *
     * @param  WaitlistEntry  $entry  The place.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which a time is shown.
     * @param  \DateTimeImmutable  $now  Now, for whether a time is today.
     */
    public static function stateWords(WaitlistEntry $entry, \DateTimeZone $zone, \DateTimeImmutable $now): string
    {
        $level = $entry->pricingLevel?->name;
        if (WaitlistWords::offered($entry) && $entry->offerExpiresAt !== null) {
            $until = WaitlistWords::until($entry->offerExpiresAt, $zone, $now);
            $seat = 'A seat'.($level !== null ? ' at '.$level : '');

            return $entry->offerShared === true
                ? $seat.' is open. The first person on the list to take it has it, until '.$until.'.'
                : $seat.' is held for you until '.$until.'.';
        }

        return match ($entry->state) {
            WaitlistEntryState::Accepted => match ($entry->purchaseState) {
                WaitlistPurchaseState::Paid => self::PAID,
                WaitlistPurchaseState::EndedUnpaid => self::ENDED_UNPAID,
                default => self::TAKEN,
            },
            WaitlistEntryState::Left => self::LEFT,
            WaitlistEntryState::Closed => self::CLOSED,
            default => $entry->position === null ? ($level !== null ? 'You are on the waiting list for '.$level.'.' : WaitlistWords::JOINED) : 'You\'re number '.$entry->position.' on the waiting list'.($level !== null ? ' for '.$level : '').'.',
        };
    }

    /**
     * The button that leaves the list, as the place stands: "No thanks" for a seat held for it alone,
     * "Leave the list" while it waits or where everyone waiting is told; null for a place ended or closed.
     *
     * @param  WaitlistEntry  $entry  The place.
     */
    private static function leave(WaitlistEntry $entry): ?string
    {
        if (WaitlistWords::offered($entry)) {
            return $entry->offerShared === true ? self::LEAVE : self::NO_THANKS;
        }

        return $entry->state === WaitlistEntryState::Waiting ? self::LEAVE : null;
    }

    /**
     * The page, which keeps nothing and sends no referrer.
     *
     * @param  array<string, mixed>  $values  What the view draws.
     */
    private function page(array $values): Response
    {
        return new Response($this->views->make('public.waitlist.show', [
            'entry' => null,
            'readRefusal' => null,
            'seats' => '',
            'stateWords' => '',
            'offered' => false,
            'leave' => null,
            'asksDateOfBirth' => false,
            'takeKey' => '',
            'challenge' => null,
            'payChoice' => PaymentChoice::none(),
            'levelEvent' => null,
            'levelPeople' => [],
            'organizationName' => $this->organization->name(),
            'faults' => FormFaults::fromSession($this->sessionStore),
            ...$values,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
