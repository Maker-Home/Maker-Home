<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Enums\Sessions\SessionPlaceType;
use App\Models\Areas\Area;
use App\Services\Access\PlaceAgeLines;
use App\Services\Certifications\Certifications;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Areas\AreaRetirement;
use App\Support\Certifications\CertificationChange;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\Sessions\BookedArea;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedule;

/**
 * The moves of retiring an area that are other parts' records (ACC-29, EVT-25, EVT-34, EVT-39, CERT-1,
 * AGE-4): the coming sessions held there, the access of sessions and programs that opens it, its
 * certifications and the stricter age lines, each moved through the code that moves one by hand, so each is
 * audited, announced and told as that move is.
 *
 * It runs inside the retire's transaction, after the areas, tools and hardware inside have moved, and stops
 * at the first refusal. It is apart from the areas' own class because the sessions, the programs and the
 * certifications ask the permission function, which reads the areas.
 */
final readonly class RetireUseMoves
{
    /**
     * @param  SessionRepository  $sessions  Moves a coming session, as a change of its areas by hand moves it, and the access of a session.
     * @param  Programs  $programs  The access of a program.
     * @param  Certifications  $certifications  Moves a certification.
     * @param  PlaceAgeLines  $ageLines  Sets the lines of the area that takes it.
     */
    public function __construct(
        private SessionRepository $sessions,
        private Programs $programs,
        private Certifications $certifications,
        private PlaceAgeLines $ageLines,
    ) {}

    /**
     * The moves, for the retire to run inside its transaction.
     *
     * @param  bool  $allowDoubleBooking  Whether a session moved is saved although the area that takes it is held then.
     * @param  ?ActedBy  $by  Who retires it, as a change of a certification asks; null for the system.
     * @return \Closure(Area, Area, AreaRetirement): ?Refusal Given the area retired, the area that takes it and
     *                                                        what moves, each locked; the first refusal of any
     *                                                        move, or null where all moved.
     */
    public function moves(bool $allowDoubleBooking, ?ActedBy $by): \Closure
    {
        return fn (Area $retired, Area $moveTo, AreaRetirement $contents): ?Refusal => $this->move($retired, $moveTo, $contents, $allowDoubleBooking, $by);
    }

    /**
     * Move each, stopping at the first refusal; null where all moved.
     *
     * @param  bool  $allowDoubleBooking  Whether a session moved is saved although the area is held then.
     * @param  ?ActedBy  $by  Who retires it; null for the system.
     */
    private function move(Area $retired, Area $moveTo, AreaRetirement $contents, bool $allowDoubleBooking, ?ActedBy $by): ?Refusal
    {
        $booked = $this->sessions->areasOf($contents->comingSessions);
        $keys = [];
        foreach ($booked as $named) {
            foreach ($named as $area) {
                $keys[$area->areaKey] = $area->areaKey;
            }
        }
        /** @var array<int, string> $ids */
        $ids = $keys === [] ? [] : Area::query()->whereKey(array_values($keys))->pluck('public_id', 'id')->all();
        $place = new SessionPlaceInput(SessionPlaceType::Area);
        $reason = "Held in {$moveTo->name} now: {$retired->name} was retired.";
        foreach ($contents->comingSessions as $session) {
            $areas = array_map(static fn (BookedArea $area): BookedAreaInput => new BookedAreaInput(
                $area->areaKey === $retired->id ? $moveTo->public_id : $ids[$area->areaKey],
                $area->startsAt,
                $area->endsAt,
            ), $booked[$session->id] ?? []);
            $moved = $this->sessions->schedule($session, new SessionSchedule(null, null, $areas, $place, $reason, byMove: true), $allowDoubleBooking);
            if ($moved instanceof Refusal) {
                return $moved;
            }
        }
        $sessionAccess = $this->sessions->accessOf($contents->sessionAccess);
        foreach ($contents->sessionAccess as $session) {
            $set = $this->sessions->setAccess($session, self::accessMoved($sessionAccess[$session->id], $retired->id, $moveTo->id));
            if ($set instanceof Refusal) {
                return $set;
            }
        }
        $programAccess = $this->programs->accessOf($contents->programAccess);
        foreach ($contents->programAccess as $program) {
            $none = new ProgramChange(null, null, null, false, null, false, null, null);
            $changed = $this->programs->change($program, $none, self::accessMoved($programAccess[$program->id], $retired->id, $moveTo->id));
            if ($changed instanceof Refusal) {
                return $changed;
            }
        }
        foreach ($contents->certifications as $certification) {
            $changed = $this->certifications->change($certification, new CertificationChange(changesArea: true, area: $moveTo), $by);
            if ($changed instanceof Refusal) {
                return $changed;
            }
        }
        $lines = $contents->ageLines === null ? null : $this->ageLines->setForArea($moveTo, $contents->ageLines);

        return $lines instanceof Refusal ? $lines : null;
    }

    /**
     * An access that opens the area retired, opening the area that takes it in its place, once where it
     * opened both. The retired area's door kept unlocked is turned off and carried to no door (EVT-39): an
     * admin or the instructor turns it on again by an edit. Nothing else of the access changes.
     *
     * @param  int  $retiredKey  The row key of the area retired.
     * @param  int  $moveToKey  The row key of the area that takes it.
     */
    private static function accessMoved(SessionAccess $access, int $retiredKey, int $moveToKey): SessionAccess
    {
        $areas = [];
        foreach ($access->areaKeys as $key) {
            $key = $key === $retiredKey ? $moveToKey : $key;
            if (! in_array($key, $areas, true)) {
                $areas[] = $key;
            }
        }
        $unlocks = $access->unlockSeconds;
        unset($unlocks[$retiredKey]);

        return new SessionAccess($areas, $access->tools, $access->startsBeforeSeconds, $access->endsAfterSeconds, $access->instructorFirstAtOutsideDoors, $unlocks, $access->toolUnlockSeconds);
    }
}
