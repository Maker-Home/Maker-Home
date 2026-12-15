<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\SettingsReader;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionSeatsStatus;
use App\Http\Resources\Calendar\SessionSeats as SessionSeatsResource;
use App\Models\Sessions\Session;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\SeatsTaken;
use App\Support\Sessions\SessionRuleSet;
use App\Support\Sessions\SessionSettings;

/**
 * The one decider of a session's seats, and of which of its pricing levels are sold out (docs/design.md
 * EVT-6, EVT-43; decision 11 of the plan): the seats left are
 * the limit less the seats taken, which {@see SeatsTaken} sums, never below none, and how the seats stand
 * follows from them and the setting for few. The limit is as {@see SessionRules} reads it, a class's its
 * program's at this moment, so a limit lowered below what is sold leaves the event full and takes nothing
 * from anyone. Nothing of it is stored.
 */
final readonly class SessionSeats
{
    /**
     * @param  SeatsTaken  $taken  What takes a seat.
     * @param  SettingsReader  $settings  At how many seats left the seats stand as few.
     */
    public function __construct(
        private SeatsTaken $taken,
        private SettingsReader $settings,
    ) {}

    /**
     * How the seats of some sessions stand now.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  array<int, SessionRuleSet>  $rules  What each is, by the events' row keys, as {@see SessionRules} reads it: a session's seats are its program's.
     * @return array<int, SessionSeatsResource> By the sessions' row keys.
     */
    public function of(array $sessions, array $rules): array
    {
        $taken = $this->taken->of(array_map(static fn (Session $session): int => $session->id, $sessions));
        $few = $this->settings->integer(SessionSettings::FEW_SEATS);
        $seats = [];
        foreach ($sessions as $session) {
            $seats[$session->id] = self::standing($rules[$session->id], $taken[$session->id] ?? 0, $few);
        }

        return $seats;
    }

    /**
     * The pricing levels of some sessions whose number is reached (EVT-43): those with a number whose seats
     * taken, counted as seats are, leave none of it, worked out now and never stored.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  array<int, SessionRuleSet>  $rules  What each is, by the sessions' row keys, with its levels.
     * @return array<int, list<int>> By the sessions' row keys, every session given among them: the row keys of its levels sold out.
     */
    public function soldOutLevels(array $sessions, array $rules): array
    {
        $limited = array_values(array_filter($sessions, static fn (Session $session): bool => array_filter($rules[$session->id]->pricingLevels, static fn (PricingLevelDetails $level): bool => $level->limit !== null) !== []));
        $taken = $limited === [] ? [] : $this->taken->ofLevels(array_map(static fn (Session $session): int => $session->id, $limited));
        $soldOut = [];
        foreach ($sessions as $session) {
            $soldOut[$session->id] = [];
            foreach ($rules[$session->id]->pricingLevels as $level) {
                if ($level->limit !== null && self::levelLeft($level, $taken[$session->id] ?? []) <= 0) {
                    $soldOut[$session->id][] = $level->key;
                }
            }
        }

        return $soldOut;
    }

    /**
     * How many registrations of a level are left at a session: its number less the seats of it taken,
     * never below none; null for a level with no number.
     *
     * @param  PricingLevelDetails  $level  The level.
     * @param  array<int, int>  $taken  The seats taken of each level at the session, by the levels' row keys, as {@see SeatsTaken::ofLevels()} counts them.
     */
    public static function levelLeft(PricingLevelDetails $level, array $taken): ?int
    {
        return $level->limit === null ? null : max(0, $level->limit - ($taken[$level->key] ?? 0));
    }

    /**
     * How one session's seats stand with so many taken: none needed where its program takes no registration.
     *
     * @param  SessionRuleSet  $rules  What it is, as {@see SessionRules} reads it now: its seats and its program's registration.
     * @param  int  $taken  The seats taken, which may be more than the limit where it was lowered.
     * @param  int  $few  At how many seats left they stand as few.
     */
    public static function standing(SessionRuleSet $rules, int $taken, int $few): SessionSeatsResource
    {
        $limit = $rules->seats;
        if ($rules->program->registration !== SessionRegistration::Here) {
            return new SessionSeatsResource(null, null, SessionSeatsStatus::NotNeeded);
        }
        if ($limit === null) {
            return new SessionSeatsResource(null, null, SessionSeatsStatus::NoLimit);
        }
        $left = max(0, $limit - max(0, $taken));

        return new SessionSeatsResource($limit, $left, match (true) {
            $left === 0 => SessionSeatsStatus::Full,
            $left <= $few => SessionSeatsStatus::Few,
            default => SessionSeatsStatus::Many,
        });
    }
}
