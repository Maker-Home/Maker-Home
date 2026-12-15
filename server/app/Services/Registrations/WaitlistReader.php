<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Registrations\WaitlistEntryEnd;
use App\Enums\Registrations\WaitlistEntryState;
use App\Enums\Sessions\WaitlistMode;
use App\Models\People\Person;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipDays;
use App\Services\Sessions\WaitlistModes;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Sessions\SeatsTaken;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The places on sessions' waitlists as they stand (docs/design.md EVT-31): where each stands and its place
 * in line, worked out when asked and never stored; the seats the places waiting or offered ask, which an
 * session counts as taken; the offer a person holds; and the pages of a list. It writes nothing.
 */
final readonly class WaitlistReader
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  MembershipDays  $days  The time now.
     * @param  CursorPager  $pager  Pages a list.
     * @param  WaitlistModes  $modes  The way each session's waiting list works.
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
    public function find(string $publicId): ?SessionWaitlistEntry
    {
        return SessionWaitlistEntry::query()->where('public_id', $publicId)->first();
    }

    /**
     * The session of a place.
     *
     * @param  SessionWaitlistEntry  $entry  The place.
     */
    public function sessionOf(SessionWaitlistEntry $entry): Session
    {
        return Session::query()->whereKey($entry->session_id)->firstOrFail();
    }

    /**
     * The person of a place; null for one made without signing in.
     *
     * @param  SessionWaitlistEntry  $entry  The place.
     */
    public function personOf(SessionWaitlistEntry $entry): ?Person
    {
        return $entry->person_id === null ? null : Person::query()->whereKey($entry->person_id)->first();
    }

    /**
     * Where a place stands, by the first that fits: accepted or left, as it ended; closed, where its session
     * no longer takes registrations; offered, while its offer's time is ahead; waiting.
     *
     * @param  SessionWaitlistEntry  $entry  The place.
     * @param  bool  $sessionOpen  Whether its session takes registrations now.
     */
    public function stateOf(SessionWaitlistEntry $entry, bool $sessionOpen): WaitlistEntryState
    {
        return match (true) {
            $entry->ended_as === WaitlistEntryEnd::Accepted => WaitlistEntryState::Accepted,
            $entry->ended_as === WaitlistEntryEnd::Left => WaitlistEntryState::Left,
            ! $sessionOpen => WaitlistEntryState::Closed,
            $this->offerLive($entry) => WaitlistEntryState::Offered,
            default => WaitlistEntryState::Waiting,
        };
    }

    /**
     * Whether a place holds an offer whose time is ahead.
     *
     * @param  SessionWaitlistEntry  $entry  The place.
     */
    public function offerLive(SessionWaitlistEntry $entry): bool
    {
        return $entry->ended_at === null && $entry->offer_expires_at !== null && $entry->offer_expires_at > $this->days->now();
    }

    /**
     * The places not ended at some sessions, in order of joining, each among those of its session.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, list<SessionWaitlistEntry>> By the sessions' row keys; a session with none is left out.
     */
    public function standingAt(array $sessionKeys): array
    {
        $standing = [];
        if ($sessionKeys === []) {
            return $standing;
        }
        foreach (SessionWaitlistEntry::query()->whereIn('session_id', $sessionKeys)->whereNull('ended_at')->orderBy('id')->get() as $entry) {
            $standing[$entry->session_id][] = $entry;
        }

        return $standing;
    }

    /**
     * Each of some places' place in line: its place among the places of its session waiting or offered for the
     * same pricing level, or on the session's one list, by joining (EVT-31), in one statement: for each not
     * ended, the places of its session waiting or offered that joined no later than it.
     *
     * @param  list<SessionWaitlistEntry>  $entries  The places.
     * @return array<int, int> By the place's row key; one ended is left out.
     */
    public function positionsOf(array $entries): array
    {
        $waiting = [];
        foreach ($entries as $entry) {
            if ($entry->ended_at === null) {
                $waiting[$entry->id] = $entry->session_id;
            }
        }
        if ($waiting === []) {
            return [];
        }
        $positions = [];
        $counted = SessionWaitlistEntry::query()->from('session_waitlist_entries as asked')->whereIn('asked.id', array_keys($waiting))
            ->select('asked.id')
            ->selectSub(SessionWaitlistEntry::query()->from('session_waitlist_entries as ahead')->whereColumn('ahead.session_id', 'asked.session_id')->whereRaw('ahead.pricing_level_id IS NOT DISTINCT FROM asked.pricing_level_id')->whereNull('ahead.ended_at')->whereColumn('ahead.id', '<=', 'asked.id')->selectRaw('count(*)'), 'position')
            ->toBase()->get();
        foreach ($counted as $row) {
            $positions[(int) $row->id] = (int) $row->position;
        }

        return $positions;
    }

    /**
     * The seats the places waiting or offered ask of some sessions, as {@see SeatsTaken} asks: the quantity
     * of each place not ended, where the session's waiting list offers in turn; where everyone is told,
     * nothing is held for a place waiting, so only the live offers not shared that were made before its
     * way changed are counted.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, int> By row key; a session with none is left out.
     */
    public function seatsAsked(array $sessionKeys): array
    {
        if ($sessionKeys === []) {
            return [];
        }
        $everyone = [];
        foreach (Session::query()->whereKey($sessionKeys)->get() as $session) {
            if ($this->modes->of($session) === WaitlistMode::Everyone) {
                $everyone[] = $session->id;
            }
        }
        $now = $this->days->now()->format(self::MOMENT_FORMAT);

        return array_map(static fn (mixed $sum): int => (int) $sum, SessionWaitlistEntry::query()->whereIn('session_id', $sessionKeys)->whereNull('ended_at')
            ->when($everyone !== [], static fn (Builder $places): Builder => $places->where(static function (Builder $held) use ($everyone, $now): void {
                $held->whereNotIn('session_id', $everyone)->orWhere(static function (Builder $offered) use ($now): void {
                    $offered->where('offer_shared', false)->where('offer_expires_at', '>', $now);
                });
            }))
            ->selectRaw('session_id, sum(quantity) as asked')->groupBy('session_id')->pluck('asked', 'session_id')->all());
    }

    /**
     * The seats the places waiting or offered for each pricing level ask of some sessions, as
     * {@see seatsAsked()} counts them, under the level each waits for (EVT-31, EVT-43); a place on an
     * session's one list waits for no level and is left out.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, array<int, int>> By the sessions' row keys, then by the levels' row keys.
     */
    public function seatsAskedByLevel(array $sessionKeys): array
    {
        if ($sessionKeys === []) {
            return [];
        }
        $everyone = [];
        foreach (Session::query()->whereKey($sessionKeys)->get() as $session) {
            if ($this->modes->of($session) === WaitlistMode::Everyone) {
                $everyone[] = $session->id;
            }
        }
        $now = $this->days->now()->format(self::MOMENT_FORMAT);
        $asked = [];
        foreach (SessionWaitlistEntry::query()->whereIn('session_id', $sessionKeys)->whereNull('ended_at')->whereNotNull('pricing_level_id')
            ->when($everyone !== [], static fn (Builder $places): Builder => $places->where(static function (Builder $held) use ($everyone, $now): void {
                $held->whereNotIn('session_id', $everyone)->orWhere(static function (Builder $offered) use ($now): void {
                    $offered->where('offer_shared', false)->where('offer_expires_at', '>', $now);
                });
            }))
            ->selectRaw('session_id, pricing_level_id, sum(quantity) as asked')->groupBy('session_id', 'pricing_level_id')->toBase()->get() as $row) {
            /** @var object{session_id: int, pricing_level_id: int, asked: int|string} $row */
            $asked[(int) $row->session_id][(int) $row->pricing_level_id] = (int) $row->asked;
        }

        return $asked;
    }

    /**
     * The seats the live offers of a session's places hold that are not shared, leaving one place out; of
     * one pricing level's list where one is given (EVT-31).
     *
     * @param  Session  $session  The session.
     * @param  ?SessionWaitlistEntry  $except  A place left out; null for none.
     * @param  ?int  $levelKey  The row key of the level whose list is counted; null for every place of the session.
     */
    public function offeredSeats(Session $session, ?SessionWaitlistEntry $except = null, ?int $levelKey = null): int
    {
        return (int) SessionWaitlistEntry::query()->where('session_id', $session->id)->whereNull('ended_at')->where('offer_shared', false)
            ->where('offer_expires_at', '>', $this->days->now()->format(self::MOMENT_FORMAT))
            ->when($levelKey !== null, static fn (Builder $level): Builder => $level->where('pricing_level_id', $levelKey))
            ->when($except !== null, static fn (Builder $others): Builder => $others->whereKeyNot($except?->id))->sum('quantity');
    }

    /**
     * The place not ended a person holds at a session; null for none.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  The person.
     */
    public function standingOf(Session $session, Person $person): ?SessionWaitlistEntry
    {
        return SessionWaitlistEntry::query()->where('session_id', $session->id)->where('person_id', $person->id)->whereNull('ended_at')->first();
    }

    /**
     * The place not ended a person holds at each of some sessions, as {@see standingOf()} reads one, in one
     * statement for them all: a person holds at most one such place at a session.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @param  Person  $person  The person.
     * @return array<int, SessionWaitlistEntry> By the session's row key; a session where they hold none is left out.
     */
    public function standingOfEach(array $sessionKeys, Person $person): array
    {
        $standing = [];
        if ($sessionKeys === []) {
            return $standing;
        }
        foreach (SessionWaitlistEntry::query()->where('person_id', $person->id)->whereNull('ended_at')->whereIn('session_id', $sessionKeys)->get()->all() as $entry) {
            $standing[$entry->session_id] = $entry;
        }

        return $standing;
    }

    /**
     * The place not ended an address alone holds at a session, made without signing in; null for none, and
     * for no address.
     *
     * @param  Session  $session  The session.
     * @param  ?string  $email  The address as typed; null for none.
     */
    public function standingOfAddress(Session $session, ?string $email): ?SessionWaitlistEntry
    {
        if ($email === null || trim($email) === '') {
            return null;
        }

        return SessionWaitlistEntry::query()->where('session_id', $session->id)->whereNull('person_id')->where('address', mb_strtolower(trim($email)))->whereNull('ended_at')->first();
    }

    /**
     * The place a person holds at a session with an offer whose time is ahead; null for none.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  The person.
     */
    public function liveOfferOf(Session $session, Person $person): ?SessionWaitlistEntry
    {
        $entry = $this->standingOf($session, $person);

        return $entry !== null && $this->offerLive($entry) ? $entry : null;
    }

    /**
     * One page of the places of a session, by joining, or of a person, newest first.
     *
     * @param  ?Session  $session  The session; null for a person's.
     * @param  ?Person  $person  The person; null for a session's.
     * @param  ?WaitlistEntryState  $state  Only places in this state; null for all.
     * @param  list<int>  $closedSessionKeys  The sessions of the list that no longer take registrations.
     * @param  PageRequest  $page  The page.
     * @return Page<SessionWaitlistEntry>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?Session $session, ?Person $person, ?WaitlistEntryState $state, array $closedSessionKeys, PageRequest $page): Page|Refusal
    {
        $query = SessionWaitlistEntry::query();
        $query = $session !== null ? $query->where('session_id', $session->id)->orderBy('id') : $query->where('person_id', $person?->id)->orderByDesc('id');
        $now = $this->days->now()->format(self::MOMENT_FORMAT);
        match ($state) {
            null => null,
            WaitlistEntryState::Accepted => $query->where('ended_as', WaitlistEntryEnd::Accepted->value),
            WaitlistEntryState::Left => $query->where('ended_as', WaitlistEntryEnd::Left->value),
            WaitlistEntryState::Closed => $query->whereNull('ended_at')->whereIn('session_id', $closedSessionKeys),
            WaitlistEntryState::Offered => $query->whereNull('ended_at')->whereNotIn('session_id', $closedSessionKeys)->where('offer_expires_at', '>', $now),
            WaitlistEntryState::Waiting => $query->whereNull('ended_at')->whereNotIn('session_id', $closedSessionKeys)->where(static function (Builder $waiting) use ($now): void {
                $waiting->whereNull('offer_expires_at')->orWhere('offer_expires_at', '<=', $now);
            }),
        };

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<SessionWaitlistEntry>|Refusal */
        return $this->pager->page($paged, $page);
    }
}
