<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\GuardianshipRepository;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageSource;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionInstructors;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;

/**
 * The notices of a message about a registration (EVT-46, NTF-3): a message from the
 * person's side tells each instructor named on the class now, `registration.messageFromStudent`, with the
 * link to the thread under Teaching; a message from an instructor tells the person registered, while they are
 * under 18 each of their guardians of today as the registration's notices go, and each other person who
 * wrote for the person's side, `registration.messageFromInstructor`, with the link to the thread under the
 * portal's registrations, or, for a seat a purchase made, the link that manages the registration, a secret
 * made in the worker that sends it. An admin's message tells both sides. Nobody is told of their own
 * message.
 *
 * Each goes by email and chat direct message, on the channels the recipient chose, and may not be switched
 * off, as it is about a registration (NTF-3). No address or number of either side is ever in a notice. The
 * origin of each is the message's public id, so the messages a message sent are read by it (MSG-8), and the
 * notifier sends nothing twice for it. A reply to either is taken into the
 * thread through a transport that receives replies.
 */
final readonly class RegistrationMessageNotices
{
    /** A message from the person's side, to the instructors. */
    public const string FROM_STUDENT = 'registration.messageFromStudent';

    /** A message from an instructor, to the person's side. */
    public const string FROM_INSTRUCTOR = 'registration.messageFromInstructor';

    /** The path of the thread under Teaching, with the session's id and the registration's. */
    public const string TEACHING_PATH = FrontendPaths::PORTAL_TEACHING_REGISTRATION_MESSAGES;

    /** The path of the thread under the portal's registrations, with the registration's id. */
    public const string REGISTRATION_PATH = FrontendPaths::PORTAL_REGISTRATION_MESSAGES;

    /** The secret link that manages a registration a purchase made. */
    private const string MANAGE = 'manage';

    /** The made-up values the previews are filled with. */
    private const array SAMPLES = ['name' => 'Sample Instructor', 'sender' => 'Sample Person', 'person' => 'Sample Person', 'class' => 'Sample class', 'when' => 'Saturday 4 May at 6:00 pm', 'message' => 'Do I need to bring my own safety glasses?', 'link' => 'https://members.example.org/portal/registrations/Pn7Ks2Rv/messages', self::MANAGE => ''];

    /**
     * @param  Notifier  $notifier  Sends each notice.
     * @param  RegistrationMessages  $messages  The message, and who else wrote for the person's side.
     * @param  RegistrationNotices  $notices  The class's facts, as a registration's notices say them.
     * @param  SessionInstructors  $instructors  Who is named on the class now.
     * @param  GuardianshipRepository  $guardianships  The guardians of today of a person under 18.
     * @param  RegistrationLinks  $links  The link that manages a registration a purchase made.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private Notifier $notifier,
        private RegistrationMessages $messages,
        private RegistrationNotices $notices,
        private SessionInstructors $instructors,
        private GuardianshipRepository $guardianships,
        private RegistrationLinks $links,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The two, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::FROM_STUDENT, MessageSource::Student, '{sender} wrote about {class}',
                "Hello {name}. {sender} wrote about the registration of {person} for {class}, which starts {when}:\n\n{message}\n\nRead it and reply: {link}",
                []),
            self::entry(self::FROM_INSTRUCTOR, MessageSource::Instructor, '{sender} wrote about {class}',
                "Hello {name}. {sender}, an instructor of {class}, which starts {when}, wrote:\n\n{message}\n\nRead it and reply: {link}{manage}",
                [self::MANAGE]),
        ];
    }

    /**
     * Tell whoever a message tells: the instructors of a message from the person's side, the person's side of
     * one from an instructor, both of an admin's; never the writer.
     *
     * @param  string  $messageId  The message's public id.
     * @return bool Whether it was handed to the notifier: false for a message gone, and one that tells nobody.
     */
    public function send(string $messageId): bool
    {
        $message = $this->messages->find($messageId);
        if ($message === null) {
            return false;
        }
        $registration = $this->messages->registrationOf($message);
        $session = Session::query()->whereKey($registration->session_id)->firstOrFail();
        $person = Person::query()->whereKey($registration->person_id)->firstOrFail();
        $writer = $message->written_by_person_id === null ? null : Person::query()->whereKey($message->written_by_person_id)->first();
        $details = $this->notices->getSessionDetails($session);
        $sender = $writer->display_name ?? 'An admin';
        $toInstructors = $message->written_as->isStudentSide() || $message->written_as === RegistrationMessageWrittenAs::Admin;
        $toStudents = ! $message->written_as->isStudentSide();
        $told = false;
        if ($toInstructors) {
            foreach ($this->instructors->of([$session])[$session->id] ?? [] as $instructor) {
                if ($instructor->id === $message->written_by_person_id) {
                    continue;
                }
                $this->notifier->send(self::FROM_STUDENT, new NotificationTarget(Recipient::person($instructor), [
                    'name' => $instructor->display_name,
                    'sender' => $sender,
                    'person' => $person->display_name,
                    'class' => $details['event'],
                    'when' => $details['when'],
                    'message' => $message->text,
                    'link' => $this->link(FrontendPaths::with(self::TEACHING_PATH, ['sessionId' => $session->public_id, 'registrationId' => $registration->public_id])),
                ]), $message->public_id);
                $told = true;
            }
        }
        if ($toStudents) {
            foreach ($this->studentSide($registration, $person) as $each) {
                if ($each->id === $message->written_by_person_id) {
                    continue;
                }
                $byLink = $registration->purchase_id !== null && $each->id === $person->id;
                $this->notifier->send(self::FROM_INSTRUCTOR, new NotificationTarget(Recipient::person($each), [
                    'name' => $each->display_name,
                    'sender' => $sender,
                    'class' => $details['event'],
                    'when' => $details['when'],
                    'message' => $message->text,
                    'link' => $byLink ? '' : $this->link(FrontendPaths::with(self::REGISTRATION_PATH, ['registrationId' => $registration->public_id])),
                ], [self::MANAGE => $byLink ? (string) $this->links->manageLink($registration) : '']), $message->public_id);
                $told = true;
            }
        }

        return $told;
    }

    /**
     * Who a message from an instructor tells: the person registered, each of their guardians of today while
     * they are under 18, and each other person who wrote for the person's side, each once.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $person  Its person.
     * @return list<Person>
     */
    private function studentSide(Registration $registration, Person $person): array
    {
        $side = [$person->id => $person];
        foreach ($this->guardianships->getGuardians($person) as $guardian) {
            $side[$guardian->id] = $guardian;
        }
        $others = array_values(array_diff($this->messages->studentSideWritersOf($registration), array_keys($side)));
        foreach ($others === [] ? [] : Person::query()->whereIn('id', $others)->orderBy('id')->get() as $other) {
            $side[$other->id] = $other;
        }

        return array_values($side);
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

    /**
     * One of the two entries: to a person, by email and chat direct message, not to be switched off, a reply to
     * it taken into the thread, and sent each time it is written, since the same words twice in a thread are
     * two messages (NTF-7). A student's message is to the one who teaches, so it is in the group of teaching.
     *
     * @param  string  $key  Its key.
     * @param  MessageSource  $source  Who wrote what it carries: a student or an instructor (MSG-8).
     * @param  string  $subject  The long version's subject.
     * @param  string  $body  The body of both versions.
     * @param  list<string>  $secret  Its secret parameters.
     */
    private static function entry(string $key, MessageSource $source, string $subject, string $body, array $secret): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: $source === MessageSource::Student ? NotificationGroup::Teaching : NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            secretParameters: $secret,
            alwaysCarried: ['link', ...$secret],
            takesReplies: true,
            source: $source,
            sentEachTime: true,
        );
    }
}
