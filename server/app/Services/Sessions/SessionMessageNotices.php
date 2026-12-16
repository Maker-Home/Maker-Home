<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Notifications\Notifier;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageSource;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationLinks;
use App\Services\Registrations\RegistrationMessageNotices;
use App\Services\Registrations\RegistrationNotices;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\Sessions\SessionMessageTold;

/**
 * The notice of Message the class (docs/design.md EVT-11, NTF-1, NTF-3, MSG-8), `session.messageFromInstructor`:
 * one to each person told of each registration, the person registered and, while they are under 18, each of
 * their guardians of today, on the channels they chose, email or a chat direct message. It cannot be switched
 * off entirely, as it is about their registration, and it is sent each time it is written (NTF-7).
 *
 * It carries the subject and the message as the sender wrote them, names the sender by display name, the class
 * and its first day, and links to the registration's thread where the message was written into one (EVT-46), or
 * for a seat a purchase made the link that manages the registration, a secret made in the worker that sends it;
 * where there is no thread, as for a session with no instructor, it links to the session's page. Its origin is the thread's
 * message where there is one, so a reply to it is placed in the thread as a reply to an instructor is, and the
 * one list of messages names its writer and its registration; otherwise it is the send's own id with the
 * registration's. No address or number of anyone is in it.
 */
final readonly class SessionMessageNotices
{
    /** The notice's key. */
    public const string KEY = 'session.messageFromInstructor';

    /** The path of a session's page at the frontend, before the session's id. */
    private const string EVENT_PAGE_PATH = FrontendPaths::SESSION;

    /** The secret link that manages a registration a purchase made. */
    private const string MANAGE = 'manage';

    /** The made-up values the previews are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'sender' => 'Sample Instructor', 'class' => 'Sample class', 'when' => 'Saturday 4 May at 6:00 pm', 'subject' => 'Bring safety glasses on Saturday', 'message' => 'We start at ten sharp. Wear closed-toe shoes.', 'link' => 'https://members.example.org/portal/registrations/Pn7Ks2Rv/messages', self::MANAGE => ''];

    /**
     * @param  Notifier  $notifier  Sends each notice.
     * @param  RegistrationNotices  $notices  The class's facts, as a registration's notices say them.
     * @param  RegistrationLinks  $links  The link that manages a registration a purchase made.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private Notifier $notifier,
        private RegistrationNotices $notices,
        private RegistrationLinks $links,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it: to a person, by email and chat direct message, not
     * to be switched off, a reply to it taken into the thread, and sent each time it is written.
     */
    public static function entry(): NotificationEntry
    {
        $body = "Hello {name}. {sender} wrote to everyone registered for {class}, which starts {when}:\n\n{message}\n\nMore at {link}{manage}";

        return new NotificationEntry(
            key: self::KEY,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [
                Wording::long('{class}: {subject}', $body),
                Wording::short("{sender} wrote to everyone registered for {class}, which starts {when}: {subject}\n\n{message}\n\nMore at {link}{manage}"),
            ],
            samples: self::SAMPLES,
            secretParameters: [self::MANAGE],
            alwaysCarried: ['link', self::MANAGE],
            takesReplies: true,
            source: MessageSource::Instructor,
            sentEachTime: true,
        );
    }

    /**
     * Tell each person a message to the class told, as the part's comment says. A person gone since, a
     * registration gone or a session gone tells nobody of it.
     *
     * @param  string  $sessionId  The session's public id.
     * @param  ?string  $writerId  The public id of the person who wrote it; null for an integration key.
     * @param  string  $subject  Its subject.
     * @param  string  $body  Its message.
     * @param  list<SessionMessageTold>  $told  Who each registration tells, and the origin of its notices.
     * @return int How many notices were handed to the notifier.
     */
    public function send(string $sessionId, ?string $writerId, string $subject, string $body, array $told): int
    {
        $session = Session::query()->where('public_id', $sessionId)->first();
        if ($session === null) {
            return 0;
        }
        $writer = $writerId === null ? null : Person::query()->where('public_id', $writerId)->first();
        $details = $this->notices->getSessionDetails($session);
        $handed = 0;
        foreach ($told as $each) {
            $registration = Registration::query()->where('public_id', $each->registrationId)->first();
            if ($registration === null) {
                continue;
            }
            foreach (Person::query()->whereIn('public_id', $each->peopleIds)->orderBy('id')->get() as $person) {
                $byLink = $each->inThread && $registration->purchase_id !== null && $person->id === $registration->person_id;
                $link = match (true) {
                    $byLink => '',
                    $each->inThread => $this->link(FrontendPaths::with(RegistrationMessageNotices::REGISTRATION_PATH, ['registrationId' => $registration->public_id])),
                    default => $this->link(self::EVENT_PAGE_PATH.$session->public_id),
                };
                $this->notifier->send(self::KEY, new NotificationTarget(Recipient::person($person), [
                    'name' => $person->display_name,
                    'sender' => $writer->display_name ?? 'An admin',
                    'class' => $details['event'],
                    'when' => $details['when'],
                    'subject' => $subject,
                    'message' => $body,
                    'link' => $link,
                ], [self::MANAGE => $byLink ? (string) $this->links->manageLink($registration) : '']), $each->origin);
                $handed++;
            }
        }

        return $handed;
    }

    /**
     * A page of the frontend by its path; empty while no first-party frontend is registered, so no notice carries a
     * link that opens nothing (SLK-8).
     *
     * @param  string  $path  The page's path.
     */
    private function link(string $path): string
    {
        $frontend = FrontendLinks::of($this->frontendHome);

        return $frontend->isSet() ? $frontend->to($path) : '';
    }
}
