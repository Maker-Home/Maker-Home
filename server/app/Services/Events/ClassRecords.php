<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Events\CourseRepository;
use App\Models\Events\Event;
use App\Models\Events\EventAgeLine;
use App\Models\Events\EventCategoryLink;
use App\Support\Events\CourseDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The record of what a class ran at (docs/design.md EVT-1, P6, P7): the one writer of it. A class follows
 * its course until it is over, when its last meeting has ended, or until it is canceled. Then its course's
 * name, description, categories, who can attend with the age lines, whether the agreements of its place are asked, the
 * duration of a meeting and the seats are written once onto the class, each as the course gives it at that moment, with the moment they were
 * recorded. From then on they never change, and {@see EventRules} answers them in place of the course's, so
 * a report on a past class shows it as it ran. Its pricing levels are recorded too, as copies of its
 * course's that are its own, and its registrations, the seats its purchases hold and its places waiting move
 * onto the copies ({@see PricingLevels::recordOnClass()}), so a later change of the course's levels reaches
 * none of it (EVT-43, P6).
 *
 * It records in three places: a cancel, in its transaction ({@see EventRepository::cancel()}); a change of a
 * course, which first records every class of it that is over ({@see recordOverOf()}), so that a change
 * never reaches one; and the scheduled job, a batch at a time ({@see recordSomeOver()}). A class recorded
 * already is left as it is, so each is safe to run again. A general event has no course and no record: it
 * states its own.
 */
final readonly class ClassRecords
{
    /** How many classes one batch of the job records. */
    public const int BATCH = 100;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a batch runs in. Its default connection is asked at each call.
     * @param  EventDays  $days  The time now, the moment recorded.
     * @param  PricingLevels  $levels  Copies its course's pricing levels onto it.
     */
    public function __construct(private ConnectionResolverInterface $connections, private EventDays $days, private PricingLevels $levels) {}

    /**
     * Record every class of a course that is over or canceled and has no record yet, from the course as it
     * stands, in the open transaction: before the course changes.
     *
     * @param  CourseDetails  $course  The course, as it stands before the change.
     * @return int How many classes were recorded.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function recordOverOf(CourseDetails $course): int
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A class is recorded inside a transaction.');
        }
        $recorded = 0;
        foreach ($this->unrecordedOver()->where('course_id', $course->key)->orderBy('id')->lockForUpdate()->get()->all() as $class) {
            $recorded += $this->record($class, $course) ? 1 : 0;
        }

        return $recorded;
    }

    /**
     * Record one batch of the classes that are over or canceled and have no record yet, each from its
     * course as it stands, in a transaction of its own.
     *
     * @param  CourseRepository  $courses  The classes' courses.
     * @return int How many classes were recorded; zero when none was left, or none of those found was over
     *             once its lock was taken.
     */
    public function recordSomeOver(CourseRepository $courses): int
    {
        return $this->connections->connection()->transaction(function () use ($courses): int {
            $classes = $this->unrecordedOver()->orderBy('id')->limit(self::BATCH)->lockForUpdate()->get()->all();
            $details = $courses->getByKeys(array_values(array_unique(array_map(static fn (Event $class): int => (int) $class->course_id, $classes))));
            $recorded = 0;
            foreach ($classes as $class) {
                $recorded += $this->record($class, $details[(int) $class->course_id] ?? throw new \LogicException('A class names a course that is not on record.')) ? 1 : 0;
            }

            return $recorded;
        });
    }

    /**
     * Record one class from its course, in the open transaction, and save it with whatever else it holds
     * unsaved: a cancel's moment and reason. A class recorded already is only saved, and so is one that,
     * its meetings read again now that its lock is held, is neither canceled nor over: a meeting may have
     * been added while a caller waited on the lock, after it had found the class over.
     *
     * @param  Event  $class  The class, locked.
     * @param  CourseDetails  $course  Its course, as it stands.
     * @return bool Whether it was recorded now.
     *
     * @throws \LogicException When the event is no class of that course, or no transaction is open.
     */
    public function record(Event $class, CourseDetails $course): bool
    {
        if ($class->course_id !== $course->key || $this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A class is recorded from its own course, inside a transaction.');
        }
        if ($class->recorded_at !== null || ($class->canceled_at === null && ! $this->over($class))) {
            if ($class->isDirty()) {
                $class->save();
            }

            return false;
        }
        $class->fill([
            'title' => $course->name,
            'description' => $course->description,
            'audience' => $course->whoCanCome->audience,
            'agreements_asked' => $course->agreementsAsked,
            'length_seconds' => $course->lengthSeconds,
            'seat_limit' => $course->seats,
            'recorded_at' => CarbonImmutable::instance($this->days->now()),
        ]);
        $class->save();
        $this->levels->recordOnClass($class->id, $course->pricingLevels);
        foreach ($course->categoryKeys as $key) {
            (new EventCategoryLink(['event_id' => $class->id, 'event_category_id' => $key]))->save();
        }
        foreach ($course->whoCanCome->ageLines->all() as $fromAge => $line) {
            (new EventAgeLine(['event_id' => $class->id, 'from_age' => $fromAge, 'line' => $line]))->save();
        }

        return true;
    }

    /**
     * Whether a class has meetings and every one of them has ended, read afresh.
     *
     * @param  Event  $class  The class, locked.
     */
    private function over(Event $class): bool
    {
        $now = CarbonImmutable::instance($this->days->now())->format('Y-m-d H:i:s.uP');
        $meetings = $this->connections->connection()->table('event_meetings')->where('event_id', $class->id);

        return (clone $meetings)->exists() && ! $meetings->where('ends_at', '>', $now)->exists();
    }

    /**
     * The classes with no record yet that are canceled, or whose every meeting has ended.
     *
     * @return Builder<Event>
     */
    private function unrecordedOver(): Builder
    {
        $now = CarbonImmutable::instance($this->days->now())->format('Y-m-d H:i:s.uP');

        return Event::query()->whereNotNull('course_id')->whereNull('recorded_at')
            ->where(static fn (Builder $over): Builder => $over->whereNotNull('canceled_at')
                ->orWhere(static fn (Builder $ended): Builder => $ended
                    ->whereExists(static fn (QueryBuilder $meetings): QueryBuilder => $meetings->from('event_meetings')->whereColumn('event_meetings.event_id', 'events.id'))
                    ->whereNotExists(static fn (QueryBuilder $meetings): QueryBuilder => $meetings->from('event_meetings')->whereColumn('event_meetings.event_id', 'events.id')->where('event_meetings.ends_at', '>', $now))));
    }
}
