<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\WaitlistMode;
use App\Models\Events\Event;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\Events\WaitlistModes;
use App\Services\Memberships\MembershipDays;
use App\Support\Events\PricingLevelDetails;
use App\Support\Events\SeatsTaken;
use App\Support\Events\WaitlistSettings;
use App\Support\Refusal;

/**
 * A seat open at an event whose waiting list tells everyone, or at one of its pricing levels where it waits
 * by level (docs/design.md EVT-31, EVT-43): for the setting's
 * minutes after it opened it is for the people waiting alone, never past the start of the first meeting,
 * and with nobody waiting there is no such time. The moment it opened is the first moment a place waiting
 * was told of it, which the places keep, since nothing else on record says when a seat came free; before
 * anyone is told, the seat opened now. It writes nothing.
 */
final readonly class WaitlistOpenings
{
    /**
     * @param  SeatsTaken  $seats  The seats taken, the waitlist's among them.
     * @param  EventRepository  $events  An event's limit and meetings.
     * @param  WaitlistModes  $modes  The way an event's waiting list works.
     * @param  SettingsReader  $settings  The minutes a seat is for those waiting alone.
     * @param  MembershipDays  $days  The time now.
     * @param  EventDays  $eventDays  The organization's time of a moment.
     */
    public function __construct(
        private SeatsTaken $seats,
        private EventRepository $events,
        private WaitlistModes $modes,
        private SettingsReader $settings,
        private MembershipDays $days,
        private EventDays $eventDays,
    ) {}

    /**
     * The seats free at an event, or of one of its pricing levels where it limits its seats by them, every
     * counter of the seats taken counted; null where it has no limit, or the level no number.
     *
     * @param  Event  $event  The event.
     * @param  ?PricingLevelDetails  $level  The level whose list is asked; null for the event's one list.
     */
    public function free(Event $event, ?PricingLevelDetails $level = null): ?int
    {
        if ($level !== null) {
            return $level->limit === null ? null : $level->limit - ($this->seats->ofLevels([$event->id])[$event->id][$level->key] ?? 0);
        }
        $limit = $this->events->rulesOf($event)->seats;

        return $limit === null ? null : $limit - ($this->seats->of([$event->id])[$event->id] ?? 0);
    }

    /**
     * Until when the seats open at an event are for its people waiting alone; null where they are open to
     * anyone, or where none is open, nobody waits, or its waiting list offers in turn.
     *
     * @param  Event  $event  The event.
     * @param  ?PricingLevelDetails  $level  The level whose list is asked; null for the event's one list.
     */
    public function reservedUntil(Event $event, ?PricingLevelDetails $level = null): ?\DateTimeImmutable
    {
        $minutes = $this->settings->integer(WaitlistSettings::WINDOW_MINUTES);
        if ($minutes <= 0 || $this->modes->of($event) !== WaitlistMode::Everyone) {
            return null;
        }
        $free = $this->free($event, $level);
        if ($free === null || $free <= 0) {
            return null;
        }
        $waiting = EventWaitlistEntry::query()->where('event_id', $event->id)->whereNull('ended_at')->where('pricing_level_id', $level?->key);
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
     * The refusal of seats of some pricing levels taken within the time a seat of a level's list is for the
     * places waiting for it, by someone not waiting for that level (EVT-31); null where the event waits for
     * no level, or each seat may be taken.
     *
     * @param  Event  $event  The event, locked.
     * @param  ?EventWaitlistEntry  $standing  The place the one who takes them holds; null for none.
     * @param  list<PricingLevelDetails>  $levels  The level of each seat taken.
     * @return ?Refusal `eventFull`, saying until when the seat is for the waiting list.
     */
    public function levelsRefusal(Event $event, ?EventWaitlistEntry $standing, array $levels): ?Refusal
    {
        if (! $this->events->rulesOf($event)->limitedByLevels()) {
            return null;
        }
        $asked = [];
        foreach ($levels as $level) {
            if ($level->limit !== null && ! isset($asked[$level->key])) {
                $asked[$level->key] = true;
                $refusal = $this->refusal($event, $standing?->pricing_level_id === $level->key, $level);
                if ($refusal !== null) {
                    return $refusal;
                }
            }
        }

        return null;
    }

    /**
     * The refusal of a seat taken within that time by someone not waiting; null where they may take it.
     * Asked of a person's own registering and of a purchase of seats; an admin's registering of a person
     * is not held by it.
     *
     * @param  Event  $event  The event, locked.
     * @param  bool  $waiting  Whether the one who takes it holds a place waiting on its list.
     * @param  ?PricingLevelDetails  $level  The level whose list the seat is for; null for the event's one list.
     * @return ?Refusal `eventFull`, saying until when the seat is for the waiting list.
     */
    public function refusal(Event $event, bool $waiting, ?PricingLevelDetails $level = null): ?Refusal
    {
        $until = $waiting ? null : $this->reservedUntil($event, $level);
        if ($until === null) {
            return null;
        }
        $local = $this->eventDays->local($until);
        $same = $local->format('Y-m-d') === $this->eventDays->local($this->days->now())->format('Y-m-d');
        $words = 'A seat is open for the waiting list until '.$local->format($same ? 'g:i a' : 'l j F \a\t g:i a').'.';

        return new Refusal(RefusalCode::EventFull, $words, 'The seats open are for the places waiting until '.$until->format(\DateTimeInterface::ATOM).'.');
    }
}
