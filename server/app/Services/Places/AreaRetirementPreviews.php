<?php

declare(strict_types=1);

namespace App\Services\Places;

use App\Http\Controllers\Api\Areas\ReadArea;
use App\Http\Controllers\Api\Certifications\ReadCertification;
use App\Http\Controllers\Api\Hardware\ReadHardware;
use App\Http\Controllers\Api\Tools\ReadTool;
use App\Http\Resources\Areas\AreaRetirementPreview;
use App\Http\Resources\Areas\ComingSessionItem;
use App\Http\Resources\Areas\ComingSessionsPart;
use App\Http\Resources\Areas\RetirementAgeLine;
use App\Http\Resources\Areas\RetirementItem;
use App\Http\Resources\Areas\RetirementPart;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Hardware\Hardware;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Models\Tools\Tool;
use App\Services\Areas\RetireContents;
use App\Services\Programs\ProgramListVisibility;
use App\Services\Sessions\ProgramAudiences;
use App\Services\Sessions\SessionRepository;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Programs\ProgramForAudience;
use Illuminate\Database\Eloquent\Model;

/**
 * The answer of what retiring an area would move (docs/design.md ACC-29), put together from what
 * {@see RetireContents} reads, in a number of statements that does not grow with what would move: each part
 * counts every record, and names, by its read's own permission, those the caller may read. A session is read
 * by a caller who reads every session, and a published session that is not private by anyone, as reading one
 * answers it. It counts the people registered for the published sessions that would move, each of whom is
 * sent the notice of a move, and names none of them.
 */
final readonly class AreaRetirementPreviews
{
    /**
     * @param  RetireContents  $contents  What retiring it would move.
     * @param  ReadPermission  $reads  Whether the caller may read each record, as its read declares.
     * @param  ProgramAudiences  $audiences  Whether the caller reads every session.
     * @param  SessionRepository  $sessions  The title of each session.
     * @param  ProgramListVisibility  $programs  Whether the caller reads each program, as reading one answers it.
     */
    public function __construct(
        private RetireContents $contents,
        private ReadPermission $reads,
        private ProgramAudiences $audiences,
        private SessionRepository $sessions,
        private ProgramListVisibility $programs,
    ) {}

    /**
     * The preview of an area.
     *
     * @param  Area  $area  The area.
     * @param  Caller  $caller  Who is asking.
     */
    public function of(Area $area, Caller $caller): AreaRetirementPreview
    {
        $moves = $this->contents->preview($area);
        $everySession = ($moves->comingSessions !== [] || $moves->sessionAccess !== []) && $this->audiences->readsEverySession($caller);
        $readable = static fn (Session $session): bool => $everySession || ($session->published_at !== null && ! $session->private);
        $titles = [];
        foreach ($this->sessions->rulesOfEach(array_values(array_filter([...$moves->comingSessions, ...$moves->sessionAccess], $readable))) as $key => $rules) {
            $titles[$key] = $rules->title;
        }
        $coming = [];
        foreach (array_filter($moves->comingSessions, $readable) as $session) {
            $coming[] = new ComingSessionItem($session->publicId(), $titles[$session->id] ?? '', $session->starts_at->toDateTimeImmutable());
        }
        usort($coming, static fn (ComingSessionItem $one, ComingSessionItem $other): int => [$one->startsAt, $one->id->value] <=> [$other->startsAt, $other->id->value]);
        $sessionAccess = array_map(static fn (Session $session): RetirementItem => new RetirementItem($session->publicId(), $titles[$session->id] ?? ''), array_values(array_filter($moves->sessionAccess, $readable)));
        $sessionUnlocks = array_map(static fn (Session $session): RetirementItem => new RetirementItem($session->publicId(), $titles[$session->id] ?? ''), array_values(array_filter($moves->sessionUnlocks, $readable)));
        $published = array_values(array_filter($moves->comingSessions, static fn (Session $session): bool => $session->published_at !== null));

        return new AreaRetirementPreview(
            $moves->needsMoveTo(),
            $this->part($caller, ReadArea::class, $moves->areas, static fn (Area $one): RetirementItem => new RetirementItem($one->publicId(), $one->name)),
            $this->part($caller, ReadTool::class, $moves->tools, static fn (Tool $one): RetirementItem => new RetirementItem($one->publicId(), $one->name)),
            $this->part($caller, ReadHardware::class, $moves->hardware, static fn (Hardware $one): RetirementItem => new RetirementItem($one->publicId(), $one->name)),
            new ComingSessionsPart(count($moves->comingSessions), $coming),
            new RetirementPart(count($moves->sessionAccess), self::byName($sessionAccess)),
            $this->programPart($caller, $moves->programAccess),
            $this->part($caller, ReadCertification::class, $moves->certifications, static fn (Certification $one): RetirementItem => new RetirementItem($one->publicId(), $one->name)),
            array_map(static fn (array $line): RetirementAgeLine => new RetirementAgeLine($line['fromAge'], $line['line']), $moves->ageLines ?? []),
            new RetirementPart(count($moves->sessionUnlocks), self::byName($sessionUnlocks)),
            $this->programPart($caller, $moves->programUnlocks),
            count($published),
            self::peopleRegistered($published),
        );
    }

    /**
     * How many people hold a registration not canceled for some sessions, each counted once, read in one
     * statement: those a move of the sessions is sent to.
     *
     * @param  list<Session>  $sessions  The sessions.
     */
    private static function peopleRegistered(array $sessions): int
    {
        if ($sessions === []) {
            return 0;
        }

        return Registration::query()->whereIn('session_id', array_map(static fn (Session $session): int => $session->id, $sessions))
            ->whereNull('canceled_at')->distinct()->count('person_id');
    }

    /**
     * One part: how many, and by name those the caller may read as the record's read declares it.
     *
     * @template TRecord of Model
     *
     * @param  Caller  $caller  Who is asking.
     * @param  class-string  $read  The controller of the record's read.
     * @param  list<TRecord>  $records  The records that would move.
     * @param  \Closure(TRecord): RetirementItem  $item  Each record named.
     */
    private function part(Caller $caller, string $read, array $records, \Closure $item): RetirementPart
    {
        $items = [];
        foreach ($records as $record) {
            if ($this->reads->isGrantedFor($caller, $read, $record)) {
                $items[] = $item($record);
            }
        }

        return new RetirementPart(count($records), self::byName($items));
    }

    /**
     * One part of programs: how many, and by name those the caller reads as reading one answers it, a program
     * not retired by anyone, which the read of a program decides in its own code ({@see ProgramListVisibility::readsProgram()}).
     *
     * @param  Caller  $caller  Who is asking.
     * @param  list<Program>  $programs  The programs that would move.
     */
    private function programPart(Caller $caller, array $programs): RetirementPart
    {
        $items = [];
        foreach ($programs as $program) {
            if ($this->programs->readsProgram($caller, $program->retired_at === null ? new ProgramForAudience($program) : $program) === true) {
                $items[] = new RetirementItem($program->publicId(), $program->name);
            }
        }

        return new RetirementPart(count($programs), self::byName($items));
    }

    /**
     * Records in the order of their names, then their ids.
     *
     * @param  list<RetirementItem>  $items  The records.
     * @return list<RetirementItem>
     */
    private static function byName(array $items): array
    {
        usort($items, static fn (RetirementItem $one, RetirementItem $other): int => [mb_strtolower($one->name), $one->id->value] <=> [mb_strtolower($other->name), $other->id->value]);

        return $items;
    }
}
