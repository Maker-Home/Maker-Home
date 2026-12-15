<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Http\Resources\InstructorPay\PayArrangement;
use App\Http\Resources\InstructorPay\PayShare;
use App\Http\Resources\InstructorPay\SessionPayArrangement;
use App\Http\Resources\Memberships\Money;
use App\Models\InstructorPay\ProgramPayArrangement;
use App\Models\InstructorPay\SessionPayArrangement as SessionPayArrangementRecord;
use App\Models\InstructorPay\SessionPayShare;
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\InstructorPay\SubmittedPayShare;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionInstructors;
use App\Support\InstructorPay\PayTerms;

/**
 * How the instructors of programs and classes are paid, worked out when asked and never stored
 * (docs/design.md INS-3, P6). The arrangement in force for a class is its own, or else its program's; with
 * neither it is none set. The shares in force are those stored while they name exactly the people who
 * teach the class now, and otherwise equal parts. A class whose attendance was submitted answers what it
 * kept at that moment ({@see PayAtSubmission}), whatever its program or its instructors say since: kept
 * with none set, it answers none set, with the percents it kept, until its one set. One submitted
 * before anything was kept answers as any other. A page of programs is read in one statement, and
 * a page of classes in a fixed number, however many it holds. While the migration that adds the tables is
 * pending, nothing is set and every share is equal; while the one that adds what is kept is pending,
 * nothing is kept.
 */
final readonly class PayArrangementReader
{
    /**
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  SessionInstructors  $instructors  Who teaches each class.
     */
    public function __construct(
        private PayArrangementTables $tables,
        private SessionInstructors $instructors,
    ) {}

    /**
     * The arrangement of each of some programs.
     *
     * @param  list<Program>  $programs  The programs.
     * @return array<int, PayArrangement> By the programs' row keys.
     */
    public function ofPrograms(array $programs): array
    {
        $stored = $this->programTerms(array_map(static fn (Program $program): int => $program->id, $programs));
        $answers = [];
        foreach ($programs as $program) {
            $answers[$program->id] = PayArrangement::of($stored[$program->id] ?? null);
        }

        return $answers;
    }

    /**
     * The arrangement and the shares in force of each of some sessions.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, SessionPayArrangement> By the sessions' row keys.
     */
    public function ofSessions(array $sessions): array
    {
        $answers = [];
        foreach ($this->inForceOfSessions($sessions) as $key => [$terms, $fromProgram, $shares, $equal]) {
            $answers[$key] = new SessionPayArrangement(
                $terms?->type,
                $terms?->amount === null ? null : Money::of($terms->amount),
                $terms?->hours,
                $terms?->percent,
                $terms?->materialsFeeCounts,
                $fromProgram,
                array_map(static fn (array $share): PayShare => new PayShare($share[0]->publicId(), $share[0]->display_name, $share[1]), $shares),
                $equal,
            );
        }

        return $answers;
    }

    /**
     * The terms, whether they are the program's, the shares and whether they are equal parts, in force for
     * each of some events: what a class kept when its attendance was submitted, and otherwise as worked
     * out now.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, array{0: ?PayTerms, 1: bool, 2: list<array{0: Person, 1: int}>, 3: bool}> By the events' row keys: the terms, null for none set; whether they are its program's; each instructor with their percent, in the class's order; whether those are equal parts.
     */
    public function inForceOfSessions(array $sessions): array
    {
        if ($sessions === []) {
            return [];
        }
        $kept = $this->keptOf($sessions);
        $inForce = $this->termsOfSessions($sessions, $kept);
        $live = array_values(array_filter($sessions, static fn (Session $session): bool => ! isset($kept[$session->id])));
        $stored = $this->storedShares(array_map(static fn (Session $session): int => $session->id, $live));
        $teaching = $this->instructors->of($live);
        $keptShares = $this->keptShares($kept);
        $answers = [];
        foreach ($sessions as $session) {
            $row = $kept[$session->id] ?? null;
            if ($row instanceof SubmittedPayArrangement) {
                $answers[$session->id] = [$row->keptTerms(), $row->from_program, $keptShares[$session->id] ?? [], $row->shares_equal];

                continue;
            }
            [$terms, $fromProgram] = $inForce[$session->id];
            [$shares, $equal] = self::sharesInForce($teaching[$session->id] ?? [], $stored[$session->id] ?? []);
            $answers[$session->id] = [$terms, $fromProgram, $shares, $equal];
        }

        return $answers;
    }

    /**
     * What each of some classes kept when its attendance was submitted, in one statement; nothing for a
     * class not submitted, or submitted before anything was kept.
     *
     * @param  list<Session>  $sessions  The classes.
     * @return array<int, SubmittedPayArrangement> By the classes' row keys, for those that kept it.
     */
    public function keptOf(array $sessions): array
    {
        $keys = array_values(array_map(static fn (Session $session): int => $session->id, array_filter($sessions, static fn (Session $session): bool => $session->attendance_submitted_at !== null)));
        if ($keys === [] || ! $this->tables->keptAreThere()) {
            return [];
        }
        $kept = [];
        foreach (SubmittedPayArrangement::query()->whereIn('session_id', $keys)->get()->all() as $row) {
            $kept[$row->session_id] = $row;
        }

        return $kept;
    }

    /**
     * The terms in force for one class, its own or else its program's; null for none set.
     *
     * @param  Session  $session  The class.
     */
    public function termsInForce(Session $session): ?PayTerms
    {
        return $this->termsOfSessions([$session])[$session->id][0];
    }

    /**
     * The terms in force for each of some classes, in a fixed number of statements: what it kept when its
     * attendance was submitted, none set where it kept none set, or else its own, or else its program's, and
     * whether they are its program's.
     *
     * @param  list<Session>  $sessions  The classes.
     * @param  ?array<int, SubmittedPayArrangement>  $kept  What they kept, where it is read already; null to read it.
     * @return array<int, array{0: ?PayTerms, 1: bool}> By the classes' row keys: the terms, null for none set, and whether they are its program's.
     */
    public function termsOfSessions(array $sessions, ?array $kept = null): array
    {
        $kept ??= $this->keptOf($sessions);
        $terms = $this->liveTermsOf(array_values(array_filter($sessions, static fn (Session $session): bool => ! isset($kept[$session->id]))));
        foreach ($kept as $key => $row) {
            $terms[$key] = [$row->keptTerms(), $row->from_program];
        }

        return $terms;
    }

    /**
     * The terms in force now for each of some classes, in two statements: each one's own, or else its
     * program's, and whether they are its program's.
     *
     * @param  list<Session>  $sessions  The classes.
     * @return array<int, array{0: ?PayTerms, 1: bool}> By the classes' row keys: the terms, null for none set, and whether they are its program's.
     */
    private function liveTermsOf(array $sessions): array
    {
        $own = $this->sessionTerms(array_map(static fn (Session $session): int => $session->id, $sessions));
        $programKeys = [];
        foreach ($sessions as $session) {
            if (! isset($own[$session->id])) {
                $programKeys[] = $session->program_id;
            }
        }
        $ofPrograms = $this->programTerms(array_values(array_unique($programKeys)));
        $terms = [];
        foreach ($sessions as $session) {
            $programTerms = isset($own[$session->id]) ? null : $ofPrograms[$session->program_id] ?? null;
            $terms[$session->id] = [$own[$session->id] ?? $programTerms, $programTerms !== null];
        }

        return $terms;
    }

    /**
     * The shares in force: those stored where they name exactly the people who teach, and otherwise 100
     * divided among them in whole percents, the points left over going one each to the people of the lowest
     * row keys, so that a change of a name, which moves the class's order, moves no point.
     *
     * @param  list<Person>  $teaching  Who teaches the class, in its order.
     * @param  array<int, int>  $stored  The percents stored, by the people's row keys.
     * @return array{0: list<array{0: Person, 1: int}>, 1: bool} Each instructor with their percent in the class's order, and whether they are equal parts.
     */
    public static function sharesInForce(array $teaching, array $stored): array
    {
        $keys = array_map(static fn (Person $person): int => $person->id, $teaching);
        $named = array_keys($stored);
        sort($keys);
        sort($named);
        $equal = $stored === [] || $keys !== $named;
        $count = count($teaching);
        $rank = array_flip($keys);
        $shares = [];
        foreach ($teaching as $person) {
            $percent = $equal ? intdiv(100, $count) + ($rank[$person->id] < 100 % $count ? 1 : 0) : $stored[$person->id];
            $shares[] = [$person, $percent];
        }

        return [$shares, $equal];
    }

    /**
     * The shares some classes kept when their attendance was submitted, each person once in the order kept,
     * the shares of two people merged into one added together: two statements, and none where nothing is kept.
     *
     * @param  array<int, SubmittedPayArrangement>  $kept  What the classes kept, by their row keys.
     * @return array<int, list<array{0: Person, 1: int}>> For each class, each instructor with their percent.
     */
    private function keptShares(array $kept): array
    {
        if ($kept === []) {
            return [];
        }
        $rows = SubmittedPayShare::query()->whereIn('session_id', array_keys($kept))->orderBy('id')->get()->all();
        if ($rows === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (SubmittedPayShare $row): int => $row->person_id, $rows))))->get()->keyBy('id');
        $percents = [];
        foreach ($rows as $row) {
            $percents[$row->session_id][$row->person_id] = ($percents[$row->session_id][$row->person_id] ?? 0) + $row->percent;
        }
        $shares = [];
        foreach ($percents as $sessionKey => $byPerson) {
            foreach ($byPerson as $personKey => $percent) {
                $person = $people->get($personKey);
                if ($person instanceof Person) {
                    $shares[$sessionKey][] = [$person, $percent];
                }
            }
        }

        return $shares;
    }

    /**
     * The terms stored on some programs, in one statement.
     *
     * @param  list<int>  $keys  The programs' row keys.
     * @return array<int, PayTerms> By the programs' row keys, for those that have one.
     */
    private function programTerms(array $keys): array
    {
        if ($keys === [] || ! $this->tables->areThere()) {
            return [];
        }
        $terms = [];
        foreach (ProgramPayArrangement::query()->whereIn('program_id', $keys)->get()->all() as $row) {
            $terms[$row->program_id] = $row->terms();
        }

        return $terms;
    }

    /**
     * The terms stored on some classes, in one statement.
     *
     * @param  list<int>  $keys  The classes' row keys.
     * @return array<int, PayTerms> By the classes' row keys, for those that have one.
     */
    private function sessionTerms(array $keys): array
    {
        if ($keys === [] || ! $this->tables->areThere()) {
            return [];
        }
        $terms = [];
        foreach (SessionPayArrangementRecord::query()->whereIn('session_id', $keys)->get()->all() as $row) {
            $terms[$row->session_id] = $row->terms();
        }

        return $terms;
    }

    /**
     * The shares stored of some classes, in one statement.
     *
     * @param  list<int>  $keys  The classes' row keys.
     * @return array<int, array<int, int>> For each class, each percent by the person's row key.
     */
    private function storedShares(array $keys): array
    {
        if ($keys === [] || ! $this->tables->areThere()) {
            return [];
        }
        $shares = [];
        foreach (SessionPayShare::query()->whereIn('session_id', $keys)->get()->all() as $row) {
            $shares[$row->session_id][$row->person_id] = $row->percent;
        }

        return $shares;
    }
}
