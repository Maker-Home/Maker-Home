<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRepository;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Purchases\Purchases;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use Psr\Log\LoggerInterface;

/**
 * The confirmation of seats a buyer nobody signed in bought (docs/design.md EVT-4, SEC-14, SEC-32): sent
 * once the purchase is completed, to the email typed, as a notice to that address alone, by the job
 * {@see placed()} pushes. It carries the session's own facts, a link that manages each registration, and one
 * link to the button that proves the address. It carries nothing the person typed: not a name, since the
 * address may be anyone's. It may not be switched off. The links are made here, in the worker, so their
 * secrets are never in the queue. It carries the session pass of each seat priced as a nonmember's, issued
 * here too and labeled by seat as the links that manage them are (EVT-33); a wording that leaves the pass
 * out still carries it, at its end.
 */
final readonly class SessionPurchaseNotices
{
    /** The confirmation of seats bought. */
    public const string CONFIRMED = 'events.purchaseConfirmed';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        'organization' => 'Organization name',
        'event' => 'Sample class',
        'when' => 'Saturday 4 May at 6:00 pm',
        'where' => 'Room one',
        'seats' => 'one seat',
        'manage' => 'https://members.example.org/registrations/manage?secret=sample',
        'confirm' => 'https://members.example.org/registrations/confirm-address?secret=sample',
        'pass' => SessionPassSentences::SAMPLE,
    ];

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  Purchases  $purchases  The purchase.
     * @param  SessionPurchases  $sessionPurchases  Its session.
     * @param  RegistrationReader  $reader  The registrations it made.
     * @param  RegistrationNotices  $notices  The session's facts, as every notice of a registration says them.
     * @param  RegistrationLinks  $links  Makes the links.
     * @param  PersonRepository  $people  The address the buyer's messages go to.
     * @param  SessionPassSentences  $passes  The session pass of each seat.
     * @param  LoggerInterface  $log  Notes what was not sent, by the purchase's id alone.
     */
    public function __construct(
        private Notifier $notifier,
        private Purchases $purchases,
        private SessionPurchases $sessionPurchases,
        private RegistrationReader $reader,
        private RegistrationNotices $notices,
        private RegistrationLinks $links,
        private PersonRepository $people,
        private SessionPassSentences $passes,
        private LoggerInterface $log,
    ) {}

    /**
     * The confirmation, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'You are registered for {event}';
        $body = 'Thank you for registering for {event} with {organization}: {seats}. It starts {when}, at {where}. {pass} To see or cancel a registration, open its link: {manage} To show this address is yours, so you can sign in later with a link sent here, open this link and press the button there: {confirm} If it was not you who registered, you can ignore this message.';

        return [new NotificationEntry(
            key: self::CONFIRMED,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body)],
            samples: self::SAMPLES,
            secretParameters: ['manage', 'confirm', SessionPassSentences::PARAMETER],
            alwaysCarried: [SessionPassSentences::PARAMETER],
        )];
    }

    /**
     * Send the confirmation of a purchase of seats, where its registrations still stand.
     *
     * @param  string  $purchaseId  The purchase's public id.
     * @return bool Whether it was handed to the notifier: false for a purchase not completed, one whose
     *              registrations are all canceled, a buyer with no address, or no frontend to open a link.
     */
    public function send(string $purchaseId): bool
    {
        $purchase = $this->purchases->find($purchaseId);
        $session = $purchase === null ? null : $this->sessionPurchases->sessionOf($purchase);
        if (! $purchase instanceof Purchase || $purchase->completed_at === null || $purchase->unfulfilled_reason !== null || ! $session instanceof Session) {
            return false;
        }
        $live = array_values(array_filter($this->reader->ofPurchase($purchase->id), static fn (Registration $registration): bool => $registration->canceled_at === null));
        $buyer = $purchase->buyer_person_id === null ? null : Person::query()->whereKey($purchase->buyer_person_id)->first();
        $address = $buyer === null ? null : $this->people->getEmail($buyer)?->value;
        if ($live === [] || $address === null) {
            $this->log->info('No confirmation of seats sent: nothing stands, or no address', ['purchaseId' => $purchase->public_id]);

            return false;
        }
        $manage = [];
        foreach ($live as $place => $registration) {
            $link = $this->links->manageLink($registration);
            if ($link !== null) {
                $manage[] = count($live) === 1 ? $link : 'seat '.($place + 1).': '.$link;
            }
        }
        $confirm = $this->links->confirmAddressLink($live[0]);
        if ($manage === [] || $confirm === null) {
            $this->log->warning('No confirmation of seats sent: no first-party frontend is registered for its links to open', ['purchaseId' => $purchase->public_id]);

            return false;
        }
        $this->notifier->send(self::CONFIRMED, new NotificationTarget(
            Recipient::address($address),
            [...$this->notices->getSessionDetails($session), 'seats' => self::seatWords(count($live), $live[0]->guest_count)],
            ['manage' => implode(' ', $manage), 'confirm' => $confirm, SessionPassSentences::PARAMETER => $this->passes->issued($live)],
        ), self::CONFIRMED.'.'.$purchase->public_id);
        $this->log->info('Confirmation of seats passed on to be sent', ['purchaseId' => $purchase->public_id]);

        return true;
    }

    /**
     * The seats a confirmation names: one seat, some seats, or the buyer and the guests they bring, who
     * are never named.
     *
     * @param  int  $registrations  How many registrations stand.
     * @param  int  $guests  How many guests the first brings.
     */
    public static function seatWords(int $registrations, int $guests): string
    {
        $bringing = $guests === 1 ? '1 person you are bringing' : "{$guests} people you are bringing";
        if ($guests > 0) {
            return $registrations === 1 ? "you and {$bringing}" : "{$registrations} seats, and {$bringing}";
        }

        return $registrations === 1 ? 'one seat' : "{$registrations} seats";
    }
}
