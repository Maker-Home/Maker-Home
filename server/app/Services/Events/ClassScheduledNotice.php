<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\EventGround\AreaBook;
use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Events\EventState;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Notifications\ChannelChoice;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\Permissions\StartingRoles;
use App\Support\System\AlertHandler;
use App\Support\System\SystemSettings;
use Psr\Log\LoggerInterface;

/**
 * The notice to the events role of a class an instructor scheduled (docs/design.md EVT-11, NTF-5): the
 * instructor by name, the class by its title, its first day and time, when its last meeting ends, its area, and the address of the
 * class's admin page. It goes to the holders of the events role as a notice to a role goes
 * ({@see NotificationRoles}, R211): to every holder but the instructor, then to the other system admins
 * where none of them can be reached. It is no notice to the instructor. It is sent by a job pushed in the
 * transaction that scheduled the class, so a class rolled back tells nobody, and only while the class is
 * still published: one canceled since tells nobody. Each holder is told once for one class.
 */
final readonly class ClassScheduledNotice
{
    /** The notice's key. */
    public const string KEY = 'event.classScheduled';

    /** The path of an event's admin page at the frontend, before the event's id. */
    public const string EVENT_PAGE_PATH = '/admin/events/';

    /**
     * @param  NotificationCatalogue  $catalogue  The notice.
     * @param  NotificationRoles  $roles  Who holds the events role, and the system admins.
     * @param  ChannelChoice  $channels  Whether a holder can be reached.
     * @param  Notifier  $notifier  Sends it.
     * @param  EventBook  $events  The class's meetings.
     * @param  EventRules  $rules  The class's title, its course's name.
     * @param  AreaBook  $areas  The area's name.
     * @param  EventDays  $days  The organization's time of a moment.
     * @param  SettingsReader  $settings  The frontend's address.
     * @param  LoggerInterface  $log  Where a notice that reaches nobody is reported.
     */
    public function __construct(
        private NotificationCatalogue $catalogue,
        private NotificationRoles $roles,
        private ChannelChoice $channels,
        private Notifier $notifier,
        private EventBook $events,
        private EventRules $rules,
        private AreaBook $areas,
        private EventDays $days,
        private SettingsReader $settings,
        private LoggerInterface $log,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @throws \LogicException When the events role is no starting role with a key.
     */
    public static function entry(): NotificationEntry
    {
        $body = '{person} scheduled {class}, from {when} until {until}, in {area}. It is on the calendar now. See it here: {link}';

        return new NotificationEntry(
            key: self::KEY,
            hook: null,
            receivers: null,
            audience: Audience::Role,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: true,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('{person} scheduled {class}', 'Hello {name}. '.$body), Wording::short($body)],
            samples: ['name' => 'Sample Person', 'person' => 'Another Person', 'class' => 'Sample course', 'when' => 'Saturday 4 May at 6:00 pm', 'until' => 'Saturday 4 May at 9:00 pm', 'area' => 'Sample area', 'link' => 'https://members.example.org/admin/events/h4Tq9ZsLw2RxK7nVb5McJp'],
            startingRoleKeys: [StartingRoles::keyOf(StartingRoles::EVENTS) ?? throw new \LogicException('The events role is a starting role with a key.')],
            typedParameters: [...NoticeValues::TYPED, 'person' => 'An instructor'],
        );
    }

    /**
     * Tell the events role of a class an instructor scheduled, where it is still published.
     *
     * @param  string  $eventId  The class's public id.
     * @param  string  $instructorId  The public id of the instructor who scheduled it, who is not told.
     * @return bool Whether it was handed to the notifier: false for a class gone, or no longer published.
     *
     * @throws MessageNotYetSent When a holder could not be handed it now: the others were, and a call again
     *                           hands it to that one.
     * @throws \LogicException When the notice is not declared, or a transaction is open.
     */
    public function send(string $eventId, string $instructorId): bool
    {
        $event = Event::query()->where('public_id', $eventId)->first();
        if ($event === null || $event->state() !== EventState::Published) {
            return false;
        }
        $entry = $this->catalogue->find(self::KEY) ?? throw new \LogicException('The notice of a class scheduled by an instructor is declared.');
        $instructor = Person::query()->where('public_id', $instructorId)->first();
        $meetings = $this->events->meetingsOf([$event])[$event->id] ?? [];
        $first = $meetings[0] ?? null;
        $lastEnd = null;
        foreach ($meetings as $meeting) {
            $lastEnd = $lastEnd === null || $meeting->ends_at > $lastEnd ? $meeting->ends_at : $lastEnd;
        }
        $areaKey = $this->events->firstAreasOf([$event])[$event->id] ?? null;
        $area = $areaKey === null ? null : ($this->areas->byKeys([$areaKey])[$areaKey] ?? null);
        $address = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');
        $values = [
            'person' => $instructor->display_name ?? RoleHoldersOfEntry::NOBODY_NAMED,
            'class' => $this->rules->one($event)->title,
            'when' => $first === null ? 'a time still to be set' : $this->days->local($first->starts_at)->format('l j F \a\t g:i a'),
            'until' => $lastEnd === null ? 'a time still to be set' : $this->days->local($lastEnd)->format('l j F \a\t g:i a'),
            'area' => $area->name ?? 'no area',
            'link' => $address === '' ? '' : $address.self::EVENT_PAGE_PATH.$event->public_id,
        ];
        $origin = self::KEY.'.'.$event->public_id;
        [$told, $reached] = RoleHoldersOfEntry::told($this->roles->holdersOf($entry), $this->roles->systemAdmins(...), $instructorId, fn (Person $holder): bool => $this->reaches($entry, $holder));
        if (! $reached) {
            $this->log->error('A notice to a role reaches nobody', [
                'notificationKey' => $entry->key,
                'hookId' => $origin,
                AlertHandler::ABOUT => 'notification '.$entry->key.' of hook '.$origin,
            ]);
        }
        $waiting = null;
        foreach ($told as $holder) {
            try {
                $this->notifier->send(self::KEY, new NotificationTarget(Recipient::person($holder), ['name' => $holder->display_name, ...$values]), $origin);
            } catch (MessageNotYetSent $notYet) {
                $waiting ??= $notYet;
            }
        }
        if ($waiting !== null) {
            throw $waiting;
        }

        return true;
    }

    /**
     * Whether a holder can be reached on any of the notice's channels.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  Person  $holder  The holder.
     */
    private function reaches(NotificationEntry $entry, Person $holder): bool
    {
        foreach ($entry->channels as $channel) {
            if ($this->channels->reaches($channel, Recipient::person($holder))) {
                return true;
            }
        }

        return false;
    }
}
