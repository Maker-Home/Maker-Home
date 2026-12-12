<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Registrations;

use App\ApiClient\CalendarEvent;
use App\ApiClient\Refusal;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationInclude;
use App\ApiClient\RegistrationState;
use App\ApiClient\SinglePurposeLinkType;
use App\Http\Controllers\Portal\Registrations\LinkedCancels;
use App\Http\Controllers\Public\Events\EventPanel;
use App\Http\Controllers\Public\Events\TermsWords;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MoneyAmount;
use App\Support\Portal\MessageThread;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /registrations/{eventRegistrationId}`: the page the link that manages a registration opens
 * (docs/design.md EVT-4, EVT-7, SEC-32). It shows only what SEC-32 lets it: that one registration, read
 * with the link's token (`readEventRegistration`), never with the token of whoever is signed in through
 * this browser: the event, who is registered, how it stands and what was paid; and when and where, from
 * the event as anyone may read it (`readEvent`). Until the address the confirmation went to is confirmed,
 * the server names nobody, and the page says where the name will show. Where the registration says it may still be canceled,
 * "Cancel my registration" opens a box that first says what is given back, by the event's terms. Once the
 * time it may be canceled until has passed, it says so and offers no cancel. The registration says what
 * it rests on and what depends on it (CERT-5), and the cancel box warns of the linked registrations it
 * cancels too ({@see LinkedCancels}), which this link alone does not cancel: the server's refusal says to sign in. Where the event lists Store items, a class its course's, Store items
 * opens the Store kept to them (EVT-45), which asks the person to sign in. Where this browser holds no token for
 * the registration, or the API no longer takes it, the page says to open the link from the email again.
 * Messages (EVT-46), read with the registration as its include `messages`: the thread with the class's
 * instructors newest first, its own person's messages as "You", "Your message" and Send, which acts in place
 * on the section ({@see SendManagedRegistrationMessage}), or "Messages closed {day}." once the class's time for
 * messages has passed; nothing for a general event, which has no instructor.
 */
final readonly class ShowManagedRegistration
{
    /** The page's title. */
    public const string TITLE = 'Your registration';

    /** What the page says in place of who is coming, while the server names nobody. */
    public const string NAME_LATER = 'The name shows once the email address is confirmed. Press the button in your confirmation email.';

    /** The name of the page's form, for a refusal shown above it. */
    public const string FORM = 'manageRegistration';

    /** The name of the form that sends a message, for a refusal shown in its section. */
    public const string MESSAGE_FORM = 'manageRegistrationMessage';

    /** The part the messages are drawn in, which a message sent redraws. */
    public const string MESSAGES = 'manageMessages';

    /** What the page says where the event has started, so it is too late to cancel. */
    public const string TOO_LATE = 'This event has started, so it is too late to cancel.';

    /** What the page says after the warning where registrations are linked to this one: the link cancels this one alone (EVT-7). */
    public const string LINKED_SIGN_IN = 'To cancel them together, sign in.';

    /**
     * @param  LinkApi  $links  The API with the link's token, and with none for the event.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  LinkedCancels  $linkedCancels  The linked registrations the cancel box warns of.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private LinkedCancels $linkedCancels,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a form refused.
     * @param  string  $eventRegistrationId  The registration the link is for.
     */
    public function __invoke(Request $request, string $eventRegistrationId): Response
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $token = $this->tokens->tokenFor($eventRegistrationId, SinglePurposeLinkType::ManageRegistration->value, $now->getTimestamp());
        if ($token === null) {
            return $this->page([]);
        }
        $registration = $this->links->client($token)->readEventRegistration($eventRegistrationId, RegistrationInclude::Messages->value);
        if ($registration instanceof Refusal) {
            return $this->page(['readRefusal' => $this->refusals->forPerson($registration, 'readEventRegistration')]);
        }
        $event = $this->links->client(null)->readEvent($registration->event->id);
        $event = $event instanceof CalendarEvent ? $event : null;
        $panel = $event === null ? null : EventPanel::of($event, $this->organization->zone());

        return $this->page([
            'registration' => $registration,
            'stateWords' => self::stateWords($registration),
            'paid' => $registration->price !== null && $registration->price->amount > 0 ? MoneyAmount::shown($registration->price->amount, $registration->price->currency) : null,
            'when' => $panel === null ? [] : self::whenAndWhere($panel),
            'notice' => $panel?->notice,
            'cancel' => self::cancel($registration, $now),
            'givenBack' => $event?->terms === null ? null : TermsWords::withFee(TermsWords::givenBack(TermsWords::forRegistration($event->terms, $registration->fullRefundUntil), $now, $registration->price !== null && $registration->price->amount > 0), TermsWords::feeKept($registration, $event, $now, $this->organization->zone())),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
            'linked' => $this->linkedCancels->of($registration->id, $registration->linked),
            'itemIds' => $event->itemIds ?? [],
            'messages' => MessageThread::rows($registration->included->messages->items ?? [], $registration->person?->id, $this->organization->zone()),
            'messagesShown' => $registration->mayMessage || ($registration->included->messages->items ?? []) !== [],
            'messageOpen' => $registration->mayMessage,
            'messagesUntil' => $registration->mayMessageUntil,
            'messageKey' => $this->keys->forForm($request, self::MESSAGE_FORM),
        ]);
    }

    /**
     * What may be done about the registration now, as the server says: cancel it; nothing, since its first
     * meeting has started; or nothing to say, for one canceled.
     *
     * @param  Registration  $registration  The registration.
     * @param  \DateTimeImmutable  $now  Now.
     * @return string One of `cancel`, `tooLate` and `none`.
     */
    private static function cancel(Registration $registration, \DateTimeImmutable $now): string
    {
        if ($registration->mayCancel) {
            return 'cancel';
        }

        return $registration->state !== RegistrationState::Canceled && $registration->mayCancelUntil !== null && $registration->mayCancelUntil <= $now ? 'tooLate' : 'none';
    }

    /**
     * How the registration stands, in words.
     *
     * @param  Registration  $registration  The registration.
     */
    private static function stateWords(Registration $registration): string
    {
        return match ($registration->state) {
            RegistrationState::Confirmed => 'You are registered.',
            RegistrationState::AwaitingPayment => 'The payment is going through. You are registered once it is.',
            RegistrationState::Canceled => 'This registration is canceled.',
            default => 'This registration cannot be told just now.',
        };
    }

    /**
     * When and where, from the panel's own facts.
     *
     * @param  EventPanel  $panel  The event's words.
     * @return list<string>
     */
    private static function whenAndWhere(EventPanel $panel): array
    {
        $parts = [];
        foreach ($panel->details as $detail) {
            if (in_array($detail['label'], ['When', 'Location'], true)) {
                array_push($parts, ...(is_array($detail['value']) ? $detail['value'] : [$detail['value']]));
            }
        }

        return $parts;
    }

    /**
     * The page, which keeps nothing and sends no referrer.
     *
     * @param  array<string, mixed>  $values  What the view draws.
     */
    private function page(array $values): Response
    {
        return new Response($this->views->make('public.registrations.show', [
            'registration' => null,
            'readRefusal' => null,
            'stateWords' => '',
            'paid' => null,
            'when' => [],
            'notice' => null,
            'cancel' => 'none',
            'givenBack' => null,
            'idempotencyKey' => '',
            'linked' => ['linked' => [], 'refused' => false],
            'itemIds' => [],
            'messages' => [],
            'messagesShown' => false,
            'messageOpen' => false,
            'messagesUntil' => null,
            'messageKey' => '',
            'organizationName' => $this->organization->name(),
            'faults' => FormFaults::fromSession($this->session),
            ...$values,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
