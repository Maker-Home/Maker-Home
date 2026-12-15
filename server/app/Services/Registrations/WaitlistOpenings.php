<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\WaitlistMode;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipDays;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\WaitlistModes;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\SeatsTaken;
use App\Support\Sessions\WaitlistSettings;

/**
 * A seat open at a session whose waiting list tells everyone, or at one of its pricing levels where it waits
 * by level (docs/design.md EVT-31, EVT-43): for the setting's
 * minutes after it opened it is for the people waiting alone, never past the session's start,
 * and with nobody waiting there is no such time. The moment it opened is the first moment a place waiting
 * was told of it, which the places keep, since nothing else on record says when a seat came free; before
 * anyone is told, the seat opened now. It writes nothing.
 */
final readonly class WaitlistOpenings
{
    /**
     * @param  SeatsTaken  $seats  The seats taken, the waitlist's among them.
     * @param  SessionRepository  $sessions  A session's limit.
     * @param  WaitlistModes  $modes  The way a session's waiting list works.
     * @param  SettingsReader  $settings  The minutes a seat is for those waiting alone.
     * @param  MembershipDays  $days  The time now.
     * @param  SessionDays  $sessionDays  The organization's time of a moment.
     */
    public function __construct(
        private SeatsTaken $seats,
        private SessionRepository $sessions,
        private WaitlistModes $modes,
        private SettingsReader $settings,
        private MembershipDays $days,
        private SessionDays $sessionDays,
    ) {}

    /**
     * The seats free at a session, or of one of its pricing levels where it limits its seats by them, every
     * counter of the seats taken counted; null where it has no limit, or the level no number.
     *
     * @param  Session  $session  The session.
     * @param  ?PricingLevelDetails  $level  The level whose list is asked; null for the session's one list.
     */
    public function free(Session $session, ?PricingLevelDetails $level = null): ?int
    {
        if ($level !== null) {
            return $level->limit === null ? null : $level->limit - ($this->seats->ofLevels([$session->id])[$session->id][$level->key] ?? 0);
        }
        $limit = $this->sessions->rulesOf($session)->seats;

        return $limit === null ? null : $limit - ($this->seats->of([$session->id])[$session->id] ?? 0);
    }

    /**
     * Until when the seats open at a session are for its people waiting alone; null where they are open to
     * anyone, or where none is open, nobody waits, or its waiting list offers in turn.
     *
     * @param  Session  $session  The session.
     * @param  ?PricingLevelDetails  $level  The level whose list is asked; null for the session's one list.
     */
    public function reservedUntil(Session $session, ?PricingLevelDetails $level = null): ?\DateTimeImmutable
    {
        $minutes = $this->settings->integer(WaitlistSettings::WINDOW_MINUTES);
        if ($minutes <= 0 || $this->modes->of($session) !== WaitlistMode::Everyone) {
            return null;
        }
        $free = $this->free($session, $level);
        if ($free === null || $free <= 0) {
            return null;
        }
        $waiting = SessionWaitlistEntry::query()->where('session_id', $session->id)->whereNull('ended_at')->where('pricing_level_id', $level?->key);
        if (! $waiting->exists()) {
            return null;
        }
        $now = $this->days->now();
        $told = $waiting->min('opening_told_at');
        $opened = $told === null ? $now : new \DateTimeImmutable((string) $told);
        $until = $opened->modify('+'.$minutes.' minutes');
        if ($session->starts_at->toDateTimeImmutable() < $until) {
            $until = $session->starts_at->toDateTimeImmutable();
        }

        return $until > $now ? $until : null;
    }

    /**
     * The refusal of seats of some pricing levels taken within the time a seat of a level's list is for the
     * places waiting for it, by someone not waiting for that level (EVT-31); null where the session waits for
     * no level, or each seat may be taken.
     *
     * @param  Session  $session  The session, locked.
     * @param  ?SessionWaitlistEntry  $standing  The place the one who takes them holds; null for none.
     * @param  list<PricingLevelDetails>  $levels  The level of each seat taken.
     * @return ?Refusal `sessionFull`, saying until when the seat is for the waiting list.
     */
    public function levelsRefusal(Session $session, ?SessionWaitlistEntry $standing, array $levels): ?Refusal
    {
        if (! $this->sessions->rulesOf($session)->limitedByLevels()) {
            return null;
        }
        $asked = [];
        foreach ($levels as $level) {
            if ($level->limit !== null && ! isset($asked[$level->key])) {
                $asked[$level->key] = true;
                $refusal = $this->refusal($session, $standing?->pricing_level_id === $level->key, $level);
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
     * @param  Session  $session  The session, locked.
     * @param  bool  $waiting  Whether the one who takes it holds a place waiting on its list.
     * @param  ?PricingLevelDetails  $level  The level whose list the seat is for; null for the session's one list.
     * @return ?Refusal `sessionFull`, saying until when the seat is for the waiting list.
     */
    public function refusal(Session $session, bool $waiting, ?PricingLevelDetails $level = null): ?Refusal
    {
        $until = $waiting ? null : $this->reservedUntil($session, $level);
        if ($until === null) {
            return null;
        }
        $local = $this->sessionDays->local($until);
        $same = $local->format('Y-m-d') === $this->sessionDays->local($this->days->now())->format('Y-m-d');
        $words = 'A seat is open for the waiting list until '.$local->format($same ? 'g:i a' : 'l j F \a\t g:i a').'.';

        return new Refusal(RefusalCode::SessionFull, $words, 'The seats open are for the places waiting until '.$until->format(\DateTimeInterface::ATOM).'.');
    }
}
