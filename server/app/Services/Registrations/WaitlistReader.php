<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Events\WaitlistMode;
use App\Enums\Registrations\WaitlistEntryEnd;
use App\Enums\Registrations\WaitlistEntryState;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\EventGround\WaitlistModes;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Events\SeatsTaken;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The places on events' waitlists as they stand (docs/design.md EVT-31): where each stands and its place
 * in line, worked out when asked and never stored; the seats the places waiting or offered ask, which an
 * event counts as taken; the offer a person holds; and the pages of a list. It writes nothing.
 */
final readonly class WaitlistReader
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  MembershipDays  $days  The time now.
     * @param  CursorPager  $pager  Pages a list.
     * @param  WaitlistModes  $modes  The way each event's waiting list works.
     */
    public function __construct(
        private MembershipDays $days,
        private CursorPager $pager,
        private WaitlistModes $modes,
    ) {}

    /**
     * A place by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?EventWaitlistEntry
    {
        return EventWaitlistEntry::query()->where('public_id', $publicId)->first();
    }

    /**
     * The event of a place.
     *
     * @param  EventWaitlistEntry  $entry  The place.
     */
    public function eventOf(EventWaitlistEntry $entry): Event
    {
        return Event::query()->whereKey($entry->event_id)->firstOrFail();
    }

    /**
     * The person of a place; null for one made without signing in.
     *
     * @param  EventWaitlistEntry  $entry  The place.
     */
    public function personOf(EventWaitlistEntry $entry): ?Person
    {
        return $entry->person_id === null ? null : Person::query()->whereKey($entry->person_id)->first();
    }

    /**
     * Where a place stands, by the first that fits: accepted or left, as it ended; closed, where its event
     * no longer takes registrations; offered, while its offer's time is ahead; waiting.
     *
     * @param  EventWaitlistEntry  $entry  The place.
     * @param  bool  $eventOpen  Whether its event takes registrations now.
     */
    public function stateOf(EventWaitlistEntry $entry, bool $eventOpen): WaitlistEntryState
    {
        return match (true) {
            $entry->ended_as === WaitlistEntryEnd::Accepted => WaitlistEntryState::Accepted,
            $entry->ended_as === WaitlistEntryEnd::Left => WaitlistEntryState::Left,
            ! $eventOpen => WaitlistEntryState::Closed,
            $this->offerLive($entry) => WaitlistEntryState::Offered,
            default => WaitlistEntryState::Waiting,
        };
    }

    /**
     * Whether a place holds an offer whose time is ahead.
     *
     * @param  EventWaitlistEntry  $entry  The place.
     */
    public function offerLive(EventWaitlistEntry $entry): bool
    {
        return $entry->ended_at === null && $entry->offer_expires_at !== null && $entry->offer_expires_at > $this->days->now();
    }

    /**
     * The places not ended at some events, in order of joining, each among those of its event.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return array<int, list<EventWaitlistEntry>> By the events' row keys; an event with none is left out.
     */
    public function standingAt(array $eventKeys): array
    {
        $standing = [];
        if ($eventKeys === []) {
            return $standing;
        }
        foreach (EventWaitlistEntry::query()->whereIn('event_id', $eventKeys)->whereNull('ended_at')->orderBy('id')->get() as $entry) {
            $standing[$entry->event_id][] = $entry;
        }

        return $standing;
    }

    /**
     * A place's place in line: its place among the places of its event waiting or offered for the same
     * pricing level, or on the event's one list, by joining (EVT-31); null for one ended.
     *
     * @param  EventWaitlistEntry  $entry  The place.
     */
    public function positionOf(EventWaitlistEntry $entry): ?int
    {
        return $this->positionsOf([$entry])[$entry->id] ?? null;
    }

    /**
     * Each of some places' place in line, as {@see positionOf()} says it for one, in one statement: for
     * each not ended, the places of its event waiting or offered that joined no later than it.
     *
     * @param  list<EventWaitlistEntry>  $entries  The places.
     * @return array<int, int> By the place's row key; one ended is left out.
     */
    public function positionsOf(array $entries): array
    {
        $waiting = [];
        foreach ($entries as $entry) {
            if ($entry->ended_at === null) {
                $waiting[$entry->id] = $entry->event_id;
            }
        }
        if ($waiting === []) {
            return [];
        }
        $positions = [];
        $counted = EventWaitlistEntry::query()->from('event_waitlist_entries as asked')->whereIn('asked.id', array_keys($waiting))
            ->select('asked.id')
            ->selectSub(EventWaitlistEntry::query()->from('event_waitlist_entries as ahead')->whereColumn('ahead.event_id', 'asked.event_id')->whereRaw('ahead.pricing_level_id IS NOT DISTINCT FROM asked.pricing_level_id')->whereNull('ahead.ended_at')->whereColumn('ahead.id', '<=', 'asked.id')->selectRaw('count(*)'), 'position')
            ->toBase()->get();
        foreach ($counted as $row) {
            $positions[(int) $row->id] = (int) $row->position;
        }

        return $positions;
    }

    /**
     * The seats the places waiting or offered ask of some events, as {@see SeatsTaken} asks: the quantity
     * of each place not ended, where the event's waiting list offers in turn; where everyone is told,
     * nothing is held for a place waiting, so only the live offers not shared that were made before its
     * way changed are counted.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return array<int, int> By row key; an event with none is left out.
     */
    public function seatsAsked(array $eventKeys): array
    {
        if ($eventKeys === []) {
            return [];
        }
        $everyone = [];
        foreach (Event::query()->whereKey($eventKeys)->get() as $event) {
            if ($this->modes->of($event) === WaitlistMode::Everyone) {
                $everyone[] = $event->id;
            }
        }
        $now = $this->days->now()->format(self::MOMENT_FORMAT);

        return array_map(static fn (mixed $sum): int => (int) $sum, EventWaitlistEntry::query()->whereIn('event_id', $eventKeys)->whereNull('ended_at')
            ->when($everyone !== [], static fn (Builder $places): Builder => $places->where(static function (Builder $held) use ($everyone, $now): void {
                $held->whereNotIn('event_id', $everyone)->orWhere(static function (Builder $offered) use ($now): void {
                    $offered->where('offer_shared', false)->where('offer_expires_at', '>', $now);
                });
            }))
            ->selectRaw('event_id, sum(quantity) as asked')->groupBy('event_id')->pluck('asked', 'event_id')->all());
    }

    /**
     * The seats the places waiting or offered for each pricing level ask of some events, as
     * {@see seatsAsked()} counts them, under the level each waits for (EVT-31, EVT-43); a place on an
     * event's one list waits for no level and is left out.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return array<int, array<int, int>> By the events' row keys, then by the levels' row keys.
     */
    public function seatsAskedByLevel(array $eventKeys): array
    {
        if ($eventKeys === []) {
            return [];
        }
        $everyone = [];
        foreach (Event::query()->whereKey($eventKeys)->get() as $event) {
            if ($this->modes->of($event) === WaitlistMode::Everyone) {
                $everyone[] = $event->id;
            }
        }
        $now = $this->days->now()->format(self::MOMENT_FORMAT);
        $asked = [];
        foreach (EventWaitlistEntry::query()->whereIn('event_id', $eventKeys)->whereNull('ended_at')->whereNotNull('pricing_level_id')
            ->when($everyone !== [], static fn (Builder $places): Builder => $places->where(static function (Builder $held) use ($everyone, $now): void {
                $held->whereNotIn('event_id', $everyone)->orWhere(static function (Builder $offered) use ($now): void {
                    $offered->where('offer_shared', false)->where('offer_expires_at', '>', $now);
                });
            }))
            ->selectRaw('event_id, pricing_level_id, sum(quantity) as asked')->groupBy('event_id', 'pricing_level_id')->toBase()->get() as $row) {
            /** @var object{event_id: int, pricing_level_id: int, asked: int|string} $row */
            $asked[(int) $row->event_id][(int) $row->pricing_level_id] = (int) $row->asked;
        }

        return $asked;
    }

    /**
     * The seats the live offers of an event's places hold that are not shared, leaving one place out; of
     * one pricing level's list where one is given (EVT-31).
     *
     * @param  Event  $event  The event.
     * @param  ?EventWaitlistEntry  $except  A place left out; null for none.
     * @param  ?int  $levelKey  The row key of the level whose list is counted; null for every place of the event.
     */
    public function offeredSeats(Event $event, ?EventWaitlistEntry $except = null, ?int $levelKey = null): int
    {
        return (int) EventWaitlistEntry::query()->where('event_id', $event->id)->whereNull('ended_at')->where('offer_shared', false)
            ->where('offer_expires_at', '>', $this->days->now()->format(self::MOMENT_FORMAT))
            ->when($levelKey !== null, static fn (Builder $level): Builder => $level->where('pricing_level_id', $levelKey))
            ->when($except !== null, static fn (Builder $others): Builder => $others->whereKeyNot($except?->id))->sum('quantity');
    }

    /**
     * The place not ended a person holds at an event; null for none.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     */
    public function standingOf(Event $event, Person $person): ?EventWaitlistEntry
    {
        return EventWaitlistEntry::query()->where('event_id', $event->id)->where('person_id', $person->id)->whereNull('ended_at')->first();
    }

    /**
     * The place not ended a person holds at each of some events, as {@see standingOf()} reads one, in one
     * statement for them all: a person holds at most one such place at an event.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @param  Person  $person  The person.
     * @return array<int, EventWaitlistEntry> By the event's row key; an event where they hold none is left out.
     */
    public function standingOfEach(array $eventKeys, Person $person): array
    {
        $standing = [];
        if ($eventKeys === []) {
            return $standing;
        }
        foreach (EventWaitlistEntry::query()->where('person_id', $person->id)->whereNull('ended_at')->whereIn('event_id', $eventKeys)->get()->all() as $entry) {
            $standing[$entry->event_id] = $entry;
        }

        return $standing;
    }

    /**
     * The place not ended an address alone holds at an event, made without signing in; null for none, and
     * for no address.
     *
     * @param  Event  $event  The event.
     * @param  ?string  $email  The address as typed; null for none.
     */
    public function standingOfAddress(Event $event, ?string $email): ?EventWaitlistEntry
    {
        if ($email === null || trim($email) === '') {
            return null;
        }

        return EventWaitlistEntry::query()->where('event_id', $event->id)->whereNull('person_id')->where('address', mb_strtolower(trim($email)))->whereNull('ended_at')->first();
    }

    /**
     * The place a person holds at an event with an offer whose time is ahead; null for none.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     */
    public function liveOfferOf(Event $event, Person $person): ?EventWaitlistEntry
    {
        $entry = $this->standingOf($event, $person);

        return $entry !== null && $this->offerLive($entry) ? $entry : null;
    }

    /**
     * One page of the places of an event, by joining, or of a person, newest first.
     *
     * @param  ?Event  $event  The event; null for a person's.
     * @param  ?Person  $person  The person; null for an event's.
     * @param  ?WaitlistEntryState  $state  Only places in this state; null for all.
     * @param  list<int>  $closedEventKeys  The events of the list that no longer take registrations.
     * @param  PageRequest  $page  The page.
     * @return Page<EventWaitlistEntry>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(?Event $event, ?Person $person, ?WaitlistEntryState $state, array $closedEventKeys, PageRequest $page): Page|Refusal
    {
        $query = EventWaitlistEntry::query();
        $query = $event !== null ? $query->where('event_id', $event->id)->orderBy('id') : $query->where('person_id', $person?->id)->orderByDesc('id');
        $now = $this->days->now()->format(self::MOMENT_FORMAT);
        match ($state) {
            null => null,
            WaitlistEntryState::Accepted => $query->where('ended_as', WaitlistEntryEnd::Accepted->value),
            WaitlistEntryState::Left => $query->where('ended_as', WaitlistEntryEnd::Left->value),
            WaitlistEntryState::Closed => $query->whereNull('ended_at')->whereIn('event_id', $closedEventKeys),
            WaitlistEntryState::Offered => $query->whereNull('ended_at')->whereNotIn('event_id', $closedEventKeys)->where('offer_expires_at', '>', $now),
            WaitlistEntryState::Waiting => $query->whereNull('ended_at')->whereNotIn('event_id', $closedEventKeys)->where(static function (Builder $waiting) use ($now): void {
                $waiting->whereNull('offer_expires_at')->orWhere('offer_expires_at', '<=', $now);
            }),
        };

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<EventWaitlistEntry>|Refusal */
        return $this->pager->page($paged, $page);
    }
}
