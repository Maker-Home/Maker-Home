<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\WorkingTable;
use App\Jobs\TeachingOffers\SendTeacherNeededWarning;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Services\Audit\WorkingStore;
use App\Services\Events\EventDays;
use App\Support\TeachingOffers\TeachingOfferSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Tells of each course and each class that begins to need a teacher, once while that lasts (docs/design.md
 * EVT-18, W-51): `course.teacherNeeded` or `event.teacherNeeded` is announced, and the notifications part
 * tells each of the course's instructors by that hook ({@see InstructorsOfTeacherNeeded}). A class that
 * still has no instructor within the setting `teacherNeededWarningDays` of its first start is told to the
 * events role once ({@see TeacherNeededWarning}).
 *
 * What was announced is working state, kept in `teacher_needed_announcements`: a claim names the course or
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
     * @param  EventDays  $days  The moment now.
     * @param  TeachingOfferTables  $tables  Whether the claims are kept yet, made with the offers.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private TeacherNeeds $needs,
        private WorkingStore $store,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private SettingsReader $settings,
        private EventDays $days,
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
        $courseKeys = array_map(static fn (array $needing): int => $needing['course']->id, $this->needs->courses());
        $this->release($courseKeys);
        $announced = 0;
        foreach ($courseKeys as $courseKey) {
            $announced += $this->claim('course_id', $courseKey) ? 1 : 0;
        }
        $warnBefore = CarbonImmutable::instance($this->days->now())->addDays($this->settings->integer(TeachingOfferSettings::WARNING_DAYS))->utc()->format(self::MOMENT_FORMAT);
        $soon = array_map(intval(...), $this->needs->classes()->where('first_meetings.first_start', '<=', $warnBefore)->pluck('events.id')->all());
        foreach ($this->needs->classes()->select('events.*')->orderBy('events.id')->get()->all() as $event) {
            $announced += $this->claim('event_id', $event->id, $event) ? 1 : 0;
            if (in_array($event->id, $soon, true)) {
                $announced += $this->warn($event) ? 1 : 0;
            }
        }

        return $announced;
    }

    /**
     * Remove the claims of the courses and the classes that need no teacher now.
     *
     * @param  list<int>  $courseKeys  The row keys of the courses that need one.
     */
    private function release(array $courseKeys): void
    {
        $needing = $this->needs->classes()->select('events.id')->toBase();
        $this->store->write(WorkingTable::TeacherNeededAnnouncements, function () use ($courseKeys, $needing): int {
            return $this->store->table(WorkingTable::TeacherNeededAnnouncements)
                ->where(static function (QueryBuilder $ended) use ($courseKeys, $needing): void {
                    $ended->where(static function (QueryBuilder $courses) use ($courseKeys): void {
                        $courses->whereNotNull('course_id')->whereNotIn('course_id', $courseKeys);
                    })->orWhere(static function (QueryBuilder $classes) use ($needing): void {
                        $classes->whereNotNull('event_id')->whereNotIn('event_id', $needing);
                    });
                })->delete();
        });
    }

    /**
     * Claim a course or a class and announce it, once while the claim stands.
     *
     * @param  'course_id'|'event_id'  $column  What is claimed.
     * @param  int  $key  Its row key.
     * @param  ?Event  $event  The class, for a class.
     * @return bool Whether it was announced now; false where it was before.
     */
    private function claim(string $column, int $key, ?Event $event = null): bool
    {
        return $this->connections->connection()->transaction(function () use ($column, $key, $event): bool {
            $claimed = $this->store->statement(
                WorkingTable::TeacherNeededAnnouncements,
                "INSERT INTO teacher_needed_announcements ({$column}, announced_at, warned_at) VALUES (?, ?::timestamptz, NULL) ON CONFLICT DO NOTHING",
                [$key, CarbonImmutable::instance($this->days->now())->utc()->format(self::MOMENT_FORMAT)],
            );
            if ($claimed !== 1) {
                return false;
            }
            if ($event === null) {
                $this->hooks->announce(HookName::CourseTeacherNeeded, ['courseId' => (string) Course::query()->whereKey($key)->value('public_id')]);
            } else {
                $this->hooks->announce(HookName::EventTeacherNeeded, ['eventId' => $event->public_id, 'courseId' => (string) Course::query()->whereKey((int) $event->course_id)->value('public_id')]);
            }

            return true;
        });
    }

    /**
     * Claim the warning of a class and push it, once while the claim stands.
     *
     * @param  Event  $event  The class, claimed already.
     * @return bool Whether it was pushed now.
     */
    private function warn(Event $event): bool
    {
        return $this->connections->connection()->transaction(function () use ($event): bool {
            $warned = $this->store->statement(
                WorkingTable::TeacherNeededAnnouncements,
                'UPDATE teacher_needed_announcements SET warned_at = ?::timestamptz WHERE event_id = ? AND warned_at IS NULL',
                [CarbonImmutable::instance($this->days->now())->utc()->format(self::MOMENT_FORMAT), $event->id],
            );
            if ($warned !== 1) {
                return false;
            }
            $this->jobs->dispatch(new SendTeacherNeededWarning($event->public_id));

            return true;
        });
    }
}
