<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\NoShows\NoShows;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Support\NoShows\NoShow;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The notice of a no-show that counts (docs/design.md EVT-21, MSG-2): which class was missed and on which
 * day, and what follows, by its step: at the first, to acknowledge it, since missing another can block the
 * person from registering; at a later one, that an admin decides on a block; and until which day it may be
 * appealed, with a link (EVT-22). It goes to the person and, while they are under 18, to each of their
 * guardians of today. The person's copy carries the link that appeals it, a secret parameter made in the
 * worker that sends it ({@see NoShowAppealLinks}); each guardian's copy, and the person's where no such link
 * can be made, carries the frontend's portal in its place, which asks them to sign in. It is sent by a job pushed in the
 * transaction that found the no-show, checks when it is sent that the no-show still counts, may not be
 * switched off, as it is about the person's own registration (NTF-3), and is sent once for a
 * registration: its cause is the registration's public id.
 */
final readonly class NoShowNotices
{
    /** A no-show that counts. */
    public const string RECORDED = 'events.noShowRecorded';

    /** What follows at the first step. */
    public const string FIRST_WORDS = 'Sign in and acknowledge this. Missing another class can block you from registering.';

    /** What follows at a later step. */
    public const string REPEAT_WORDS = 'This is not your first missed class, so an admin will decide whether to block you from registering for a time.';

    /** The path of the frontend's portal, which a copy without the link that appeals carries. */
    public const string PORTAL_PATH = '/portal';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['class' => 'Sample class', 'day' => 'Saturday 4 May', 'next' => self::FIRST_WORDS, 'appealUntil' => 'Saturday, May 11', 'link' => 'https://members.example.org/noShowAppeals/open?secret=sample'];

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  NoShows  $noShows  Whether the no-show still counts, and its step.
     * @param  EventRepository  $events  The class's title and its meetings.
     * @param  EventDays  $days  The organization's day of a meeting.
     * @param  GuardianshipRepository  $guardianships  The guardians of today of a person under 18.
     * @param  NoShowAppealLinks  $links  The link of the person's copy.
     * @param  NoShowAppealStatusService  $appeals  The last day to appeal.
     * @param  SettingsReader  $settings  The frontend's address.
     */
    public function __construct(
        private Notifier $notifier,
        private NoShows $noShows,
        private EventRepository $events,
        private EventDays $days,
        private GuardianshipRepository $guardianships,
        private NoShowAppealLinks $links,
        private NoShowAppealStatusService $appeals,
        private SettingsReader $settings,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'You missed {class}';
        $body = 'You were registered for {class} on {day} and were not checked in. {next} You can appeal until {appealUntil}: {link}';

        return [new NotificationEntry(
            key: self::RECORDED,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: self::SAMPLES,
            secretParameters: ['link'],
        )];
    }

    /**
     * Send the notice of a registration, where it is still a no-show that counts.
     *
     * @param  string  $registrationId  The registration's public id.
     * @return bool Whether it was handed to the notifier: false for a registration gone, and one that is no
     *              longer a no-show that counts.
     */
    public function send(string $registrationId): bool
    {
        $registration = Registration::query()->where('public_id', $registrationId)->first();
        $person = $registration === null ? null : Person::query()->whereKey($registration->person_id)->first();
        if ($registration === null || $person === null) {
            return false;
        }
        $found = array_values(array_filter($this->noShows->getByPerson([$person])[$person->id], static fn (NoShow $noShow): bool => $noShow->registration->id === $registration->id));
        $step = ($found[0] ?? null)?->step;
        if ($step === null) {
            return false;
        }
        $event = Event::query()->whereKey($registration->event_id)->firstOrFail();
        $first = ($this->events->meetingsOf([$event])[$event->id] ?? [])[0] ?? null;
        $parameters = [
            'class' => $this->events->rulesOf($event)->title,
            'day' => $first === null ? 'a day still to be set' : $this->days->local($first->starts_at)->format('l j F'),
            'next' => $step === 1 ? self::FIRST_WORDS : self::REPEAT_WORDS,
            'appealUntil' => $this->lastAppealDay($event),
        ];
        $portal = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/').self::PORTAL_PATH;
        $this->notifier->send(self::RECORDED, new NotificationTarget(Recipient::person($person), $parameters, ['link' => $this->links->link($registration) ?? $portal]), self::RECORDED.'.'.$registration->public_id);
        foreach ($this->guardianships->getGuardians($person) as $guardian) {
            $this->notifier->send(self::RECORDED, new NotificationTarget(Recipient::person($guardian), $parameters, ['link' => $portal]), self::RECORDED.'.'.$registration->public_id);
        }

        return true;
    }

    /**
     * The last day the no-shows of a class may be appealed, written for a person.
     *
     * @param  Event  $event  The class, its attendance submitted.
     */
    private function lastAppealDay(Event $event): string
    {
        $submitted = $event->attendance_submitted_at ?? throw new \LogicException('A class with a no-show has its attendance submitted.');

        return $this->appeals->lastDayBefore($this->appeals->closesAfter($submitted));
    }
}
