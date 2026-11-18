<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\WaitlistMode;
use App\Models\Events\Event;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\EventGround\WaitlistModes;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\Memberships\MembershipDays;
use App\Support\EventGround\WaitlistSettings;
use App\Support\Events\SeatsTaken;
use App\Support\Refusal;

/**
 * A seat open at an event whose waiting list tells everyone (docs/design.md EVT-31): for the setting's
 * minutes after it opened it is for the people waiting alone, never past the start of the first meeting,
 * and with nobody waiting there is no such time. The moment it opened is the first moment a place waiting
 * was told of it, which the places keep, since nothing else on record says when a seat came free; before
 * anyone is told, the seat opened now. It writes nothing.
 */
final readonly class WaitlistOpenings
{
    /**
     * @param  SeatsTaken  $seats  The seats taken, the waitlist's among them.
     * @param  EventBook  $events  An event's limit and meetings.
     * @param  WaitlistModes  $modes  The way an event's waiting list works.
     * @param  SettingsReader  $settings  The minutes a seat is for those waiting alone.
     * @param  MembershipDays  $days  The time now.
     * @param  EventDays  $eventDays  The organization's time of a moment.
     */
    public function __construct(
        private SeatsTaken $seats,
        private EventBook $events,
        private WaitlistModes $modes,
        private SettingsReader $settings,
        private MembershipDays $days,
        private EventDays $eventDays,
    ) {}

    /**
     * The seats free at an event, every counter of the seats taken counted; null where it has no limit.
     *
     * @param  Event  $event  The event.
     */
    public function free(Event $event): ?int
    {
        $limit = $this->events->rulesOf($event)->seats;

        return $limit === null ? null : $limit - ($this->seats->of([$event->id])[$event->id] ?? 0);
    }

    /**
     * Until when the seats open at an event are for its people waiting alone; null where they are open to
     * anyone, or where none is open, nobody waits, or its waiting list offers in turn.
     *
     * @param  Event  $event  The event.
     */
    public function reservedUntil(Event $event): ?\DateTimeImmutable
    {
        $minutes = $this->settings->integer(WaitlistSettings::WINDOW_MINUTES);
        if ($minutes <= 0 || $this->modes->of($event) !== WaitlistMode::Everyone) {
            return null;
        }
        $free = $this->free($event);
        if ($free === null || $free <= 0) {
            return null;
        }
        $waiting = EventWaitlistEntry::query()->where('event_id', $event->id)->whereNull('ended_at');
        if (! $waiting->exists()) {
            return null;
        }
        $now = $this->days->now();
        $told = $waiting->min('opening_told_at');
        $opened = $told === null ? $now : new \DateTimeImmutable((string) $told);
        $until = $opened->modify('+'.$minutes.' minutes');
        $first = ($this->events->meetingsOf([$event])[$event->id] ?? [])[0] ?? null;
        if ($first !== null && $first->starts_at->toDateTimeImmutable() < $until) {
            $until = $first->starts_at->toDateTimeImmutable();
        }

        return $until > $now ? $until : null;
    }

    /**
     * The refusal of a seat taken within that time by someone not waiting; null where they may take it.
     * Asked of a person's own registering and of a purchase of seats; an admin's registering of a person
     * is not held by it.
     *
     * @param  Event  $event  The event, locked.
     * @param  bool  $waiting  Whether the one who takes it holds a place waiting on its list.
     * @return ?Refusal `eventFull`, saying until when the seat is for the waiting list.
     */
    public function refusal(Event $event, bool $waiting): ?Refusal
    {
        $until = $waiting ? null : $this->reservedUntil($event);
        if ($until === null) {
            return null;
        }
        $local = $this->eventDays->local($until);
        $same = $local->format('Y-m-d') === $this->eventDays->local($this->days->now())->format('Y-m-d');
        $words = 'A seat is open for the waiting list until '.$local->format($same ? 'g:i a' : 'l j F \a\t g:i a').'.';

        return new Refusal(RefusalCode::EventFull, $words, 'The seats open are for the places waiting until '.$until->format(\DateTimeInterface::ATOM).'.');
    }
}
