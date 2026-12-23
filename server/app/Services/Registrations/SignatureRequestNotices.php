<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Notifications\Notifier;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\Registrations\SignatureRequestStatus;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Agreements\AgreementDocuments;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;

/**
 * The notices of a signature request sent by email (AGR-6, MEM-22, MSG-2, SEC-14, SEC-32):
 * the link to sign on one's own phone, the document a check-in's request asks of what its class asks and
 * the request's own agreement for one made for a person at onboarding. Each cannot be turned off, goes by
 * email alone, and names nobody and carries nothing a person typed, since a typed address is no one's on
 * record: only the agreement's name, for a check-in's the class and when it meets, and the link, a secret
 * parameter made in the worker that sends it. It goes to the person the request names, at the address it
 * went to, or to the typed address alone, and only while the request is open; the notifier sends nothing
 * twice for one request.
 */
final readonly class SignatureRequestNotices
{
    /** The link to sign what a class asks, at its check-in. */
    public const string REQUESTED = 'events.signatureRequested';

    /** The link to sign an agreement, sent at onboarding. */
    public const string PERSON_REQUESTED = 'members.signatureRequested';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        'agreement' => 'Liability release',
        'event' => 'Sample class',
        'when' => 'Saturday 4 May at 6:00 pm',
        'link' => 'https://members.example.org/sign/open?secret=sample',
    ];

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  SignatureRequests  $requests  The request as it stands when the notice is sent.
     * @param  SignatureRequestLinks  $links  Makes the link.
     * @param  RegistrationNotices  $registrationNotices  The class's facts, as every notice of a registration
     *                                                    says them.
     * @param  AgreementDocuments  $agreements  The title an agreement stands at.
     */
    public function __construct(
        private Notifier $notifier,
        private SignatureRequests $requests,
        private SignatureRequestLinks $links,
        private RegistrationNotices $registrationNotices,
        private AgreementDocuments $agreements,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'Sign the {agreement} for {event}';
        $body = 'Sign the {agreement} for {event}, {when}: {link}';

        return [
            new NotificationEntry(
                key: self::REQUESTED,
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
                secretParameters: ['link'],
            ),
            new NotificationEntry(
                key: self::PERSON_REQUESTED,
                hook: null,
                receivers: null,
                audience: Audience::Person,
                group: NotificationGroup::MembershipAndAccount,
                channels: [Channel::Email],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('Sign the {agreement}', 'Sign the {agreement}: {link}')],
                samples: ['agreement' => self::SAMPLES['agreement'], 'link' => self::SAMPLES['link']],
                secretParameters: ['link'],
            ),
        ];
    }

    /**
     * Send the link of one request, where it is still open.
     *
     * @param  string  $requestId  The request's public id.
     * @return bool Whether it was handed to the notifier: false for a request gone, a code's, one not open,
     *              one whose document is not one to sign, or no first-party frontend for its link.
     */
    public function send(string $requestId): bool
    {
        $request = $this->requests->find($requestId);
        if ($request === null || $request->sent_to_address === null || $this->requests->statusesOf([$request])[$request->id] !== SignatureRequestStatus::Open) {
            return false;
        }
        $session = $request->isForPerson() ? null : $this->requests->sessionOf($request);
        if ($session === null) {
            $agreement = Document::query()->whereKey($request->document_id)->firstOrFail();
            $title = $this->agreements->currentVersions([$agreement])[$agreement->id]->title;
        } else {
            $version = $this->requests->askedVersionsOf([$request])[$request->id] ?? null;
            if (! $version instanceof DocumentVersion) {
                return false;
            }
            $title = $version->title;
        }
        $recipient = Recipient::address($request->sent_to_address);
        if ($request->sent_to_person_id !== null) {
            $person = Person::query()->whereKey($request->sent_to_person_id)->first();
            if ($person === null) {
                return false;
            }
            $recipient = Recipient::personAt($person, $request->sent_to_address);
        }
        $link = $this->links->link($request);
        if ($link === null) {
            return false;
        }
        if ($session === null) {
            $this->notifier->send(self::PERSON_REQUESTED, new NotificationTarget($recipient, ['agreement' => $title], ['link' => $link]), self::PERSON_REQUESTED.'.'.$request->public_id);

            return true;
        }
        $details = $this->registrationNotices->getSessionDetails($session);
        $parameters = ['agreement' => $title, 'event' => $details['event'], 'when' => $details['when']];
        $this->notifier->send(self::REQUESTED, new NotificationTarget($recipient, $parameters, ['link' => $link]), self::REQUESTED.'.'.$request->public_id);

        return true;
    }
}
