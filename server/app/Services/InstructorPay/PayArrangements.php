<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\InstructorPay\CoursePayArrangement;
use App\Models\InstructorPay\EventPayArrangement;
use App\Models\InstructorPay\EventPayShare;
use App\Models\People\Person;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Support\Api\StandardRefusals;
use App\Support\InstructorPay\PayTerms;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionInterface;

/**
 * How the instructors of a class are paid (docs/design.md INS-3): the one writer of the arrangements of
 * courses and classes and of a class's shares. A course's arrangement holds for every class of it that
 * states none of its own. A class's own arrangement is set with its shares, which name exactly the people
 * who teach it now, each a whole percent, totaling 100; shares left out are equal parts. Clearing a class's
 * arrangement takes its shares with it, so it follows its course again with equal parts.
 *
 * A class's arrangement is changed no more once its attendance is submitted, unless none was set until
 * then; nor once it is canceled. Each act on a class holds the class's lock, as submitting its attendance
 * does, so a change and a submission never cross. Nothing is rewritten when an instructor is added or
 * taken off: the shares stored are then no longer in force, and equal parts are. Each change goes through
 * the audit path with what stood before.
 */
final readonly class PayArrangements
{
    /**
     * @param  ConnectionInterface  $database  The transaction each act runs in.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  EventInstructors  $instructors  Who teaches a class.
     * @param  PayArrangementReader  $reader  The arrangement in force for a class.
     */
    public function __construct(
        private ConnectionInterface $database,
        private SettingsReader $settings,
        private EventInstructors $instructors,
        private PayArrangementReader $reader,
    ) {}

    /**
     * Set the arrangement of a course, in place of any it had.
     *
     * @param  Course  $course  The course.
     * @param  PayTerms  $terms  The arrangement.
     * @return true|Refusal A refusal: `currencyRefused` for an amount in another currency than the organization's.
     */
    public function setForCourse(Course $course, PayTerms $terms): true|Refusal
    {
        $refused = $this->currencyRefusal($terms);
        if ($refused instanceof Refusal) {
            return $refused;
        }

        return $this->database->transaction(static function () use ($course, $terms): true {
            Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $row = CoursePayArrangement::query()->where('course_id', $course->id)->first() ?? new CoursePayArrangement(['course_id' => $course->id]);
            $row->keep($terms);
            $row->save();

            return true;
        });
    }

    /**
     * Set a class's own arrangement and its shares, in place of any it had.
     *
     * @param  Event  $event  The class.
     * @param  PayTerms  $terms  The arrangement.
     * @param  ?list<array{personId: string, percent: int}>  $shares  Each instructor's percent, as sent; null for equal parts.
     * @return true|Refusal A refusal: `currencyRefused`; `eventCanceled`; `attendanceSubmitted` where an
     *                      arrangement was set when it was submitted; `unknownReference` naming the share
     *                      of a person who does not teach the class; `malformed` naming `shares` where they
     *                      do not name everyone who teaches it.
     */
    public function setForEvent(Event $event, PayTerms $terms, ?array $shares): true|Refusal
    {
        $refused = $this->currencyRefusal($terms);
        if ($refused instanceof Refusal) {
            return $refused;
        }

        return $this->database->transaction(function () use ($event, $terms, $shares): true|Refusal {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $refused = $this->changeRefusal($locked);
            if ($refused instanceof Refusal) {
                return $refused;
            }
            $percents = $shares === null ? [] : $this->sharesOf($locked, $shares);
            if ($percents instanceof Refusal) {
                return $percents;
            }
            $row = EventPayArrangement::query()->where('event_id', $locked->id)->first() ?? new EventPayArrangement(['event_id' => $locked->id]);
            $row->keep($terms);
            $row->save();
            $this->keepShares($locked, $percents);

            return true;
        });
    }

    /**
     * Clear a class's own arrangement and its shares, so it follows its course again with equal parts.
     * A class with none of its own is left as it is.
     *
     * @param  Event  $event  The class.
     * @return true|Refusal A refusal: `eventCanceled`; `attendanceSubmitted` where an arrangement was set when it was submitted.
     */
    public function clearForEvent(Event $event): true|Refusal
    {
        return $this->database->transaction(function () use ($event): true|Refusal {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $refused = $this->changeRefusal($locked);
            if ($refused instanceof Refusal) {
                return $refused;
            }
            EventPayArrangement::query()->where('event_id', $locked->id)->first()?->delete();
            $this->keepShares($locked, []);

            return true;
        });
    }

    /**
     * Why a class's arrangement is not changed now; null where it is.
     *
     * @param  Event  $event  The class, locked.
     */
    private function changeRefusal(Event $event): ?Refusal
    {
        if ($event->canceled_at !== null) {
            return EventBook::canceled();
        }
        if ($event->attendance_submitted_at !== null && $this->reader->termsInForce($event) !== null) {
            return new Refusal(RefusalCode::AttendanceSubmitted, 'Attendance for this class is submitted, so how its instructors are paid is changed no more.', 'The event\'s attendance is submitted, and a pay arrangement was in force then.');
        }

        return null;
    }

    /**
     * The shares sent, held to the people who teach the class now.
     *
     * @param  Event  $event  The class, locked.
     * @param  list<array{personId: string, percent: int}>  $shares  The shares sent, each person once, totaling 100.
     * @return array<int, int>|Refusal Each percent by the person's row key.
     */
    private function sharesOf(Event $event, array $shares): array|Refusal
    {
        $teaching = [];
        foreach ($this->instructors->of([$event])[$event->id] ?? [] as $person) {
            $teaching[$person->publicId()->value] = $person;
        }
        $percents = [];
        foreach ($shares as $index => $share) {
            $person = $teaching[$share['personId']] ?? null;
            if (! $person instanceof Person) {
                return EventBook::unknown("shares.{$index}.personId", 'It names nobody who teaches this class.');
            }
            $percents[$person->id] = $share['percent'];
        }
        if (count($percents) !== count($shares) || count($percents) !== count($teaching)) {
            return StandardRefusals::malformed(['shares' => 'The shares name each person who teaches this class, once.']);
        }

        return $percents;
    }

    /**
     * Keep a class's shares, in place of those it had: each changed, made or removed through the audit path.
     *
     * @param  Event  $event  The class.
     * @param  array<int, int>  $percents  Each percent by the person's row key; empty for none.
     */
    private function keepShares(Event $event, array $percents): void
    {
        $kept = [];
        foreach (EventPayShare::query()->where('event_id', $event->id)->orderBy('id')->get()->all() as $row) {
            if (! isset($percents[$row->person_id])) {
                $row->delete();

                continue;
            }
            $row->percent = $percents[$row->person_id];
            $row->save();
            $kept[] = $row->person_id;
        }
        foreach ($percents as $personKey => $percent) {
            if (! in_array($personKey, $kept, true)) {
                new EventPayShare(['event_id' => $event->id, 'person_id' => $personKey, 'percent' => $percent])->save();
            }
        }
    }

    /**
     * The refusal of an amount in another currency than the organization's, if it is.
     *
     * @param  PayTerms  $terms  The arrangement.
     */
    private function currencyRefusal(PayTerms $terms): ?Refusal
    {
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        if ($terms->amount === null || $terms->amount->currency === $currency) {
            return null;
        }

        return new Refusal(RefusalCode::CurrencyRefused, 'This is not in the currency the organization pays in.', "The amount is in {$terms->amount->currency}, and the organization pays in {$currency}.", ['amount' => "An amount in {$currency}."]);
    }
}
