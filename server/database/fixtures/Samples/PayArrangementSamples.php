<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Enums\InstructorPay\FlatPayPer;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\InstructorPay\CoursePayArrangement;
use App\Services\InstructorPay\PayArrangements;
use App\Support\Events\CourseDetails;
use App\Support\InstructorPay\PayTerms;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\System\SystemSettings;

/**
 * How the sample courses pay their instructors (docs/design.md INS-2, INS-3): every course a flat fee for
 * the class, as the organization pays today, set through the part's own service as an admin sets it. The
 * course of the past class whose attendance the attendance chapter submits ({@see AttendanceSamples}),
 * which the time entries chapter gives its instructor's times ({@see TimeEntrySamples}), is paid by the
 * hour by the hours really taught instead, so a timed class is there to be seen. It runs before the
 * attendance chapter, so that class keeps its course's arrangement as its attendance is submitted. A course
 * that has an arrangement already is left as it is, so a second load adds nothing.
 */
final readonly class PayArrangementSamples implements SampleChapter
{
    /** The roster number of the sample member who teaches the class whose attendance is submitted. */
    private const int TEACHER = 0;

    /** The flat fee for a class, in minor units. */
    private const int FLAT_FEE = 5000;

    /** The amount for each hour taught, in minor units. */
    private const int HOURLY = 2500;

    /**
     * @param  PayArrangements  $arrangements  Sets each course's arrangement.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  AttendanceSamples  $attendance  The class whose attendance is to be submitted.
     */
    public function __construct(
        private PayArrangements $arrangements,
        private SettingsReader $settings,
        private AttendanceSamples $attendance,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'payArrangements';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'how each course pays its instructors';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Set each course that has no arrangement yet: by the hour for the course of the class whose
     * attendance is submitted, a flat fee for every other.
     *
     * @param  SampleContext  $context  The load.
     *
     * @throws \LogicException When the service refuses one.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $keys = array_values(array_map(static fn (CourseDetails $details): int => $details->key, $context->courses));
        if ($keys === []) {
            return 0;
        }
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $timed = $this->timedCourse($context, $keys);
        $set = array_map(intval(...), (new CoursePayArrangement)->newQuery()->whereIn('course_id', $keys)->pluck('course_id')->all());
        $made = 0;
        foreach ((new Course)->newQuery()->whereKey($keys)->orderBy('id')->get()->all() as $course) {
            if (in_array($course->id, $set, true)) {
                continue;
            }
            $terms = $course->id === $timed
                ? new PayTerms(PayArrangementType::Hourly, new Money(self::HOURLY, $currency), hours: PaidHours::Taught)
                : new PayTerms(PayArrangementType::Flat, new Money(self::FLAT_FEE, $currency), per: FlatPayPer::WholeClass);
            $done = $this->arrangements->setForCourse($course, $terms);
            if ($done instanceof Refusal) {
                throw new \LogicException("The course {$course->name} was not given its pay arrangement: {$done->devMessage}");
            }
            $made++;
        }

        return $made;
    }

    /**
     * The course of the latest class of the set whose attendance is submitted and which the sample
     * teacher teaches, or else of the class whose attendance the attendance chapter is to submit; null
     * where there is neither.
     *
     * @param  SampleContext  $context  The load.
     * @param  list<int>  $keys  The set's courses' row keys.
     */
    private function timedCourse(SampleContext $context, array $keys): ?int
    {
        $teacher = $context->people[self::TEACHER] ?? null;
        if ($teacher === null) {
            return null;
        }
        $taught = (new EventInstructor)->newQuery()->where('person_id', $teacher->id)->select('event_id');
        $class = (new Event)->newQuery()->whereIn('id', $taught)->whereIn('course_id', $keys)->whereNotNull('attendance_submitted_at')->orderByDesc('id')->first();

        $course = $class instanceof Event ? $class->course_id : $this->attendance->classToTake($context)?->course_id;

        return in_array($course, $keys, true) ? $course : null;
    }
}
