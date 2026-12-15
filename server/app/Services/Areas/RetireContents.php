<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Enums\Sessions\AgeLine;
use App\Models\Areas\Area;
use App\Models\Areas\AreaAgeLine;
use App\Models\Certifications\Certification;
use App\Models\Hardware\Hardware;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramAccessArea;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionAccessArea;
use App\Models\Tools\Tool;
use App\Services\Access\AgeLineTables;
use App\Services\Permissions\RoleService;
use App\Services\Sessions\AgeLineCheck;
use App\Support\Areas\AreaRetirement;
use App\Support\Sessions\AgeLines;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * What retiring an area moves (docs/design.md ACC-29, EVT-25, EVT-34, EVT-39, CERT-1, AGE-4), read in a fixed
 * number of statements however much there is: the areas directly inside it, its tools and the hardware
 * located at it, each not retired; every coming session held in it, drafts and private ones included; every
 * coming session and every program not retired whose access opens it, and those of them that keep its door
 * unlocked; every certification not retired that belongs to it; and, for an area that takes it, the lines of
 * the age bands where the retired area's is stricter.
 * A session is coming where it is not canceled and has not ended, as the list of people reads a coming
 * registration (ADM-1), so a session under way is coming and a past or canceled one is left where it was.
 *
 * Read for retiring, each record is taken for update as it is listed, in this order: the areas, the tools,
 * the hardware, the sessions lower key first in one statement, the programs lower key first, and, where any
 * certification is to move, the lock every change of a role or a certification takes, then the
 * certifications lower key first: the order changing a certification takes the two in. The area retired
 * and the area that takes it are the caller's to lock first.
 */
final readonly class RetireContents
{
    /**
     * @param  ClockInterface  $clock  The moment a session is measured against.
     * @param  AgeLineCheck  $bands  The age bands as they are set now.
     * @param  AgeLineTables  $ageLineTables  Whether the age lines' tables are there yet.
     * @param  RoleService  $roles  The lock a change of a certification takes before its row.
     */
    public function __construct(
        private ClockInterface $clock,
        private AgeLineCheck $bands,
        private AgeLineTables $ageLineTables,
        private RoleService $roles,
    ) {}

    /**
     * What retiring the area moves, each record taken for update as it is listed.
     *
     * @param  Area  $area  The area retired, locked.
     * @param  ?Area  $moveTo  The area that takes it, locked; null where none was named, when no age line is read.
     */
    public function forRetiring(Area $area, ?Area $moveTo): AreaRetirement
    {
        return $this->read($area, true, $moveTo === null ? null : $this->linesFor($area, $moveTo));
    }

    /**
     * What retiring the area would move, read with nothing locked, and its own lines stricter than alone
     * in place of the lines an area that takes it would be given, since none is named yet.
     *
     * @param  Area  $area  The area.
     */
    public function preview(Area $area): AreaRetirement
    {
        if ($area->retired_at !== null) {
            return new AreaRetirement([], [], [], [], [], [], [], null, [], []);
        }
        $own = $this->ownLines($area);
        $strict = [];
        foreach ($this->bands->forEveryBand(new AgeLines($own)) as ['band' => $band, 'line' => $line]) {
            if ($line !== AgeLine::Alone) {
                $strict[] = ['fromAge' => $band->from, 'line' => $line];
            }
        }

        return $this->read($area, false, $strict === [] ? null : $strict);
    }

    /**
     * Everything that moves, read in order, each taken for update where asked.
     *
     * @param  Area  $area  The area retired.
     * @param  bool  $forUpdate  Whether each record is taken for update.
     * @param  ?list<array{fromAge: int, line: AgeLine}>  $ageLines  The age lines, worked out already.
     */
    private function read(Area $area, bool $forUpdate, ?array $ageLines): AreaRetirement
    {
        $locked = static function (Builder $query) use ($forUpdate): Builder {
            return $forUpdate ? $query->orderBy('id')->lockForUpdate() : $query->orderBy('id');
        };
        /** @var list<Area> $areas */
        $areas = array_values($locked(Area::query()->where('parent_id', $area->id)->whereNull('retired_at'))->get()->all());
        /** @var list<Tool> $tools */
        $tools = array_values($locked(Tool::query()->where('area_id', $area->id)->whereNull('retired_at'))->get()->all());
        /** @var list<Hardware> $hardware */
        $hardware = array_values($locked(Hardware::query()->where('area_id', $area->id)->whereNull('retired_at'))->get()->all());
        $now = $this->now();
        // A coming session names the area where it books it (EVT-25, ACC-29).
        $named = static fn (QueryBuilder $held): QueryBuilder => $held->from('session_areas')
            ->whereColumn('session_areas.session_id', 'sessions.id')
            ->where('session_areas.area_id', $area->id);
        // The sessions held in it and those whose access opens it are taken in one statement, lower key first.
        /** @var list<Session> $sessions */
        $sessions = array_values($locked(Session::query()->whereNull('canceled_at')
            ->where('ends_at', '>', $now)
            ->where(static fn (Builder $either): Builder => $either->whereExists($named)
                ->orWhereExists(static fn (QueryBuilder $opens): QueryBuilder => $opens->from('session_access_areas')->whereColumn('session_access_areas.session_id', 'sessions.id')->where('session_access_areas.area_id', $area->id))))->get()->all());
        $holding = $sessions === [] ? [] : array_map(static fn (mixed $key): int => (int) $key, Session::query()->whereKey(array_map(static fn (Session $session): int => $session->id, $sessions))->whereExists($named)->pluck('id')->all());
        $opening = [];
        $unlocking = [];
        $rows = $sessions === [] ? [] : SessionAccessArea::query()->where('area_id', $area->id)->whereIn('session_id', array_map(static fn (Session $session): int => $session->id, $sessions))->get(['session_id', 'unlock_seconds'])->all();
        foreach ($rows as $row) {
            $opening[] = $row->session_id;
            if ($row->unlock_seconds !== null) {
                $unlocking[] = $row->session_id;
            }
        }
        /** @var list<Program> $programs */
        $programs = array_values($locked(Program::query()->whereNull('retired_at')
            ->whereExists(static fn (QueryBuilder $opens): QueryBuilder => $opens->from('program_access_areas')->whereColumn('program_access_areas.program_id', 'programs.id')->where('program_access_areas.area_id', $area->id)))->get()->all());
        $programUnlocking = $programs === [] ? [] : ProgramAccessArea::query()->where('area_id', $area->id)->whereNotNull('unlock_seconds')
            ->whereIn('program_id', array_map(static fn (Program $program): int => $program->id, $programs))->pluck('program_id')->all();
        $certifications = Certification::query()->whereNull('retired_at')->where('area_id', $area->id);
        if ($forUpdate && (clone $certifications)->exists()) {
            $this->roles->lock();
        }
        /** @var list<Certification> $managed */
        $managed = array_values($locked($certifications)->get()->all());

        return new AreaRetirement(
            $areas,
            $tools,
            $hardware,
            array_values(array_filter($sessions, static fn (Session $session): bool => in_array($session->id, $holding, true))),
            array_values(array_filter($sessions, static fn (Session $session): bool => in_array($session->id, $opening, true))),
            $programs,
            $managed,
            $ageLines,
            array_values(array_filter($sessions, static fn (Session $session): bool => in_array($session->id, $unlocking, true))),
            array_values(array_filter($programs, static fn (Program $program): bool => in_array($program->id, $programUnlocking, true))),
        );
    }

    /**
     * The lines the area that takes it is given, whole: for each band, the stricter of its own line and the
     * retired area's, a band where neither has a row left out; null where no band of the retired area's is
     * stricter, so nothing is written.
     *
     * @param  Area  $retired  The area retired.
     * @param  Area  $taker  The area that takes it.
     * @return ?list<array{fromAge: int, line: AgeLine}>
     */
    private function linesFor(Area $retired, Area $taker): ?array
    {
        if (! $this->ageLineTables->isThere()) {
            return null;
        }
        $rows = AreaAgeLine::query()->whereIn('area_id', [$retired->id, $taker->id])->get()->all();
        $theirs = [];
        $own = [];
        foreach ($rows as $row) {
            if ($row->area_id === $retired->id) {
                $theirs[$row->from_age] = $row->line;
            } else {
                $own[$row->from_age] = $row->line;
            }
        }
        $retiredLines = new AgeLines($theirs);
        $stricter = false;
        $lines = [];
        foreach ($this->bands->forEveryBand(new AgeLines($own)) as ['band' => $band, 'line' => $line]) {
            $other = $retiredLines->lineFor($band->from);
            if ($other->isStricterThan($line)) {
                $stricter = true;
                $line = $other;
            }
            if ($line !== AgeLine::Alone || isset($own[$band->from])) {
                $lines[] = ['fromAge' => $band->from, 'line' => $line];
            }
        }

        return $stricter ? $lines : null;
    }

    /**
     * An area's own lines, by the age each band starts at; none before the tables are there.
     *
     * @param  Area  $area  The area.
     * @return array<int, AgeLine>
     */
    private function ownLines(Area $area): array
    {
        if (! $this->ageLineTables->isThere()) {
            return [];
        }
        $own = [];
        foreach (AreaAgeLine::query()->where('area_id', $area->id)->get()->all() as $row) {
            $own[$row->from_age] = $row->line;
        }

        return $own;
    }

    /**
     * The moment now, in UTC, as the database compares it.
     */
    private function now(): string
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->format('Y-m-d H:i:s.uP');
    }
}
