<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\WorkingTable;
use App\Jobs\TeachingOffers\SendTeacherNeededWarning;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Audit\WorkingStore;
use App\Services\Sessions\SessionDays;
use App\Support\TeachingOffers\TeachingOfferSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Tells of each program and each class that begins to need a teacher, once while that lasts (docs/design.md
 * EVT-18, W-51): `program.teacherNeeded` or `session.teacherNeeded` is announced, and the notifications part
 * tells each of the program's instructors by that hook ({@see InstructorsOfTeacherNeeded}). A class that
 * still has no instructor within the setting `teacherNeededWarningDays` of its first start is told to the
 * events role once ({@see TeacherNeededWarning}).
 *
 * What was announced is working state, kept in `teacher_needed_announcements`: a claim names the program or
 * the class and is written in the transaction that announces its hook, so a run tried again, two runs at
 * once and a run by hand announce each once; the warning is claimed the same way. A run first removes the
 * claims of what needs no teacher any more, so a fact that ends and begins again is announced again.
 * Whether a teacher is needed is never read from the claims: {@see TeacherNeeds} works it out each time.
 * While the migration that adds the claims is pending, a run announces nothing.
 */
final readonly class TeacherNeededAnnouncements
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each announcement is made in. Its default connection is asked at each call.
     * @param  TeacherNeeds  $needs  What needs a teacher now.
     * @param  WorkingStore  $store  The claims.
     * @param  HookAnnouncer  $hooks  Announces each.
     * @param  Dispatcher  $jobs  Pushes each warning.
     * @param  SettingsReader  $settings  How many days before its start a class is warned of.
     * @param  SessionDays  $days  The moment now.
     * @param  TeachingOfferTables  $tables  Whether the claims are kept yet, made with the offers.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private TeacherNeeds $needs,
        private WorkingStore $store,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private SettingsReader $settings,
        private SessionDays $days,
        private TeachingOfferTables $tables,
    ) {}

    /**
     * Release what needs no teacher now, announce what began to need one, and warn of each class close
     * to its start that still has none.
     *
     * @return int How many were announced or warned of in this run; none while the migration is pending.
     */
    public function announce(): int
    {
        if (! $this->tables->areThere()) {
            return 0;
        }
        $programKeys = array_map(static fn (array $needing): int => $needing['program']->id, $this->needs->programs());
        $this->release($programKeys);
        $announced = 0;
        foreach ($programKeys as $programKey) {
            $announced += $this->claim('program_id', $programKey) ? 1 : 0;
        }
        $warnBefore = CarbonImmutable::instance($this->days->now())->addDays($this->settings->integer(TeachingOfferSettings::WARNING_DAYS))->utc()->format(self::MOMENT_FORMAT);
        $soon = array_map(intval(...), $this->needs->classes()->where('sessions.starts_at', '<=', $warnBefore)->pluck('sessions.id')->all());
        foreach ($this->needs->classes()->select('sessions.*')->orderBy('sessions.id')->get()->all() as $session) {
            $announced += $this->claim('session_id', $session->id, $session) ? 1 : 0;
            if (in_array($session->id, $soon, true)) {
                $announced += $this->warn($session) ? 1 : 0;
            }
        }

        return $announced;
    }

    /**
     * Remove the claims of the programs and the classes that need no teacher now.
     *
     * @param  list<int>  $programKeys  The row keys of the programs that need one.
     */
    private function release(array $programKeys): void
    {
        $needing = $this->needs->classes()->select('sessions.id')->toBase();
        $this->store->write(WorkingTable::TeacherNeededAnnouncements, function () use ($programKeys, $needing): int {
            return $this->store->table(WorkingTable::TeacherNeededAnnouncements)
                ->where(static function (QueryBuilder $ended) use ($programKeys, $needing): void {
                    $ended->where(static function (QueryBuilder $programs) use ($programKeys): void {
                        $programs->whereNotNull('program_id')->whereNotIn('program_id', $programKeys);
                    })->orWhere(static function (QueryBuilder $sessions) use ($needing): void {
                        $sessions->whereNotNull('session_id')->whereNotIn('session_id', $needing);
                    });
                })->delete();
        });
    }

    /**
     * Claim a program or a class and announce it, once while the claim stands.
     *
     * @param  'program_id'|'session_id'  $column  What is claimed.
     * @param  int  $key  Its row key.
     * @param  ?Session  $session  The class, for a class.
     * @return bool Whether it was announced now; false where it was before.
     */
    private function claim(string $column, int $key, ?Session $session = null): bool
    {
        return $this->connections->connection()->transaction(function () use ($column, $key, $session): bool {
            $claimed = $this->store->statement(
                WorkingTable::TeacherNeededAnnouncements,
                "INSERT INTO teacher_needed_announcements ({$column}, announced_at, warned_at) VALUES (?, ?::timestamptz, NULL) ON CONFLICT DO NOTHING",
                [$key, CarbonImmutable::instance($this->days->now())->utc()->format(self::MOMENT_FORMAT)],
            );
            if ($claimed !== 1) {
                return false;
            }
            if ($session === null) {
                $this->hooks->announce(HookName::ProgramTeacherNeeded, ['programId' => (string) Program::query()->whereKey($key)->value('public_id')]);
            } else {
                $this->hooks->announce(HookName::SessionTeacherNeeded, ['sessionId' => $session->public_id, 'programId' => (string) Program::query()->whereKey((int) $session->program_id)->value('public_id')]);
            }

            return true;
        });
    }

    /**
     * Claim the warning of a class and push it, once while the claim stands.
     *
     * @param  Session  $session  The class, claimed already.
     * @return bool Whether it was pushed now.
     */
    private function warn(Session $session): bool
    {
        return $this->connections->connection()->transaction(function () use ($session): bool {
            $warned = $this->store->statement(
                WorkingTable::TeacherNeededAnnouncements,
                'UPDATE teacher_needed_announcements SET warned_at = ?::timestamptz WHERE session_id = ? AND warned_at IS NULL',
                [CarbonImmutable::instance($this->days->now())->utc()->format(self::MOMENT_FORMAT), $session->id],
            );
            if ($warned !== 1) {
                return false;
            }
            $this->jobs->dispatch(new SendTeacherNeededWarning($session->public_id));

            return true;
        });
    }
}
