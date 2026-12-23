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
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Purchases\Purchases;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use Psr\Log\LoggerInterface;

/**
 * A new session pass sent in place of a lost one (EVT-33, POR-12, SEC-14, SEC-36): the notice
 * `events.passReissued`, sent by the job the operation that asks for it pushes, to the address the
 * registration's confirmation went to.
 *
 * That is the address typed for a seat bought by a buyer nobody signed in, as a notice to that address
 * alone, so it carries nothing typed; otherwise the person registered, or the guardian who registered
 * them, as the confirmation was. The new pass is issued in the worker, in the transaction that supersedes
 * the passes issued before it was asked for, so the pass sent before stops working as the new one is made,
 * and its text goes into the message and nowhere else. A send tried again issues one more and supersedes
 * nothing more, so a pass that was delivered keeps working. The notice checks when it is sent that its reason
 * still holds: the registration is confirmed, not canceled, and priced as a nonmember's. It may not be
 * switched off, as it is about the person's own registration (NTF-3).
 */
final readonly class SessionPassNotices
{
    /** A new session pass, sent in place of the passes issued before. */
    public const string REISSUED = 'events.passReissued';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        'organization' => 'Organization name',
        'event' => 'Sample class',
        'when' => 'Saturday 4 May at 6:00 pm',
        'where' => 'Room one',
        SessionPassSentences::PARAMETER => SessionPassSentences::SAMPLE,
    ];

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  RegistrationReader  $reader  The registration as it stands when it is sent.
     * @param  RegistrationNotices  $notices  The session's facts, as every notice of a registration says them.
     * @param  SessionPasses  $passes  Issues the new pass and supersedes those before it.
     * @param  RegistrationLinks  $links  The link of the page that shows it.
     * @param  Purchases  $purchases  Whether a buyer nobody signed in bought the seat.
     * @param  PersonRepository  $people  The address the confirmation went to.
     * @param  LoggerInterface  $log  Notes what was not sent, by the registration's id alone.
     */
    public function __construct(
        private Notifier $notifier,
        private RegistrationReader $reader,
        private RegistrationNotices $notices,
        private SessionPasses $passes,
        private RegistrationLinks $links,
        private Purchases $purchases,
        private PersonRepository $people,
        private LoggerInterface $log,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'Your new pass for {event}';
        $body = 'Here is a new pass for {event} with {organization}. It starts {when}, at {where}. {pass} The pass sent before no longer works. If you did not ask for a new pass, you can ignore this message.';

        return [new NotificationEntry(
            key: self::REISSUED,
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
            secretParameters: [SessionPassSentences::PARAMETER],
            alwaysCarried: [SessionPassSentences::PARAMETER],
        )];
    }

    /**
     * Who the confirmation of a registration went to, and so who a new pass goes to: the address typed,
     * for a seat a buyer nobody signed in bought; otherwise the person registered, or the guardian who
     * registered them.
     *
     * @param  Registration  $registration  The registration.
     * @return ?Recipient Null where nobody can be told: the buyer has no address, or the person is gone.
     */
    public function recipientOf(Registration $registration): ?Recipient
    {
        $purchase = $this->purchases->byKey($registration->purchase_id);
        if ($purchase !== null && $purchase->started_by_person_id === null) {
            $buyer = $purchase->buyer_person_id === null ? null : Person::query()->whereKey($purchase->buyer_person_id)->first();
            $address = $buyer === null ? null : $this->people->getEmail($buyer)?->value;

            return $address === null ? null : Recipient::address($address);
        }
        $person = Person::query()->whereKey($registration->person_id)->first();
        if ($person === null) {
            return null;
        }
        $to = $registration->reason === null && $registration->registered_by_person_id !== $registration->person_id
            ? Person::query()->whereKey($registration->registered_by_person_id)->first() ?? $person
            : $person;

        return Recipient::person($to);
    }

    /**
     * The address a recipient's email goes to, as the count of mail to an address is kept by (SEC-7); null
     * for a person with none.
     *
     * @param  Recipient  $recipient  The recipient.
     */
    public function addressOf(Recipient $recipient): ?string
    {
        return $recipient->email ?? ($recipient->person === null ? null : $this->people->getEmail($recipient->person)?->value);
    }

    /**
     * Issue a new pass in place of those issued up to a row key, and send it, where the reason still holds.
     *
     * @param  string  $registrationId  The registration's public id.
     * @param  int  $upTo  The row key of the last pass issued when the new one was asked for.
     * @param  string  $order  The public id of the asking, which a send tried again shares, so the notifier
     *                         sends nothing twice for one asking.
     * @return bool Whether it was handed to the notifier: false for a registration gone, canceled, not
     *              confirmed or priced as a member's, nobody to tell, or no frontend to open the link.
     */
    public function send(string $registrationId, int $upTo, string $order): bool
    {
        $registration = $this->reader->find($registrationId);
        if ($registration === null || $registration->canceled_at !== null || $registration->confirmed_at === null || ! SessionPasses::isFor($registration)) {
            return false;
        }
        $session = Session::query()->whereKey($registration->session_id)->first();
        $recipient = $this->recipientOf($registration);
        if ($session === null || $recipient === null) {
            $this->log->info('No new session pass sent: nobody to tell', ['registrationId' => $registration->public_id]);

            return false;
        }
        if (! $this->links->passPageLinked()) {
            $this->log->warning('No new session pass sent: no first-party frontend is registered for its link to open', ['registrationId' => $registration->public_id]);

            return false;
        }
        $link = $this->links->passLink($registration, $this->passes->reissue($registration, $upTo));
        $this->notifier->send(self::REISSUED, new NotificationTarget(
            $recipient,
            $this->notices->getSessionDetails($session),
            [SessionPassSentences::PARAMETER => $link === null ? '' : SessionPassSentences::sentence($link)],
        ), self::REISSUED.'.'.$order);
        $this->log->info('New session pass passed on to be sent', ['registrationId' => $registration->public_id]);

        return true;
    }
}
