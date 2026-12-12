<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\SettingsReader;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRules;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\System\SystemSettings;

/**
 * Who is told that an event's attendance is due (docs/design.md EVT-24, NTF-1): each person who teaches
 * the event the hook `event.attendanceDue` names, with the class's title, its first day, and the address
 * of its roster on the member's side, where the attendance is submitted. The notice is sent after the
 * hook, so the event is read as it stands now: nobody is told of an event gone, canceled, or whose
 * attendance was submitted since. An instructor whose reach over the class has ended, the organization's
 * days after its last meeting (EVT-11), is told no more, since they can no longer submit it; the list of
 * the events role keeps the task. An event nobody teaches tells nobody.
 */
final readonly class InstructorsOfAttendanceDue implements NotificationReceivers
{
    /** The parameter that names the class. */
    public const string CLASS_TITLE = 'class';

    /** The parameter that gives the class's first day. */
    public const string DAY = 'day';

    /** The parameter that gives the address of the class's roster. */
    public const string LINK = 'link';

    /** The path of a class's roster on the member's side, under the frontend's address, before its id. */
    public const string ROSTER_PATH = '/portal/teaching/';

    /** How a day is written in the notice. */
    private const string DAY_WORDS = 'l, F j, Y';

    /**
     * @param  EventInstructors  $instructors  Who teaches the event.
     * @param  EventRules  $rules  The class's title.
     * @param  EventDays  $days  The organization's time of a moment.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  SettingsReader  $settings  The frontend's address.
     */
    public function __construct(
        private EventInstructors $instructors,
        private EventRules $rules,
        private EventDays $days,
        private NoticeValues $values,
        private SettingsReader $settings,
    ) {}

    /**
     * Each instructor who still reaches the class, where the event's attendance is still not submitted.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no event.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $eventId = $hook->ids['eventId'] ?? throw new \LogicException("The hook {$hook->name->value} names no event, so the notification {$entry->key} has nobody to tell.");
        $event = Event::query()->where('public_id', $eventId)->first();
        if ($event === null || $event->canceled_at !== null || $event->attendance_submitted_at !== null) {
            return [];
        }
        $people = array_values(array_filter($this->instructors->of([$event])[$event->id] ?? [], fn (Person $person): bool => $this->instructors->taughtBy($person, [$event]) !== []));
        if ($people === []) {
            return [];
        }
        $first = EventMeeting::query()->where('event_id', $event->id)->min('starts_at');
        $values = [
            self::CLASS_TITLE => $this->rules->one($event)->title,
            self::DAY => is_string($first) ? $this->days->local(new \DateTimeImmutable($first))->format(self::DAY_WORDS) : 'the day it was held',
            self::LINK => rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/').self::ROSTER_PATH.$event->public_id,
        ];
        $targets = [];
        foreach ($people as $person) {
            $targets[] = new NotificationTarget(Recipient::person($person), [...$this->values->of($person, $hook), ...$values]);
        }

        return $targets;
    }
}
