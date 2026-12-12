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
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\InstructorPay\SubmittedPayShare;
use App\Models\People\Person;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRepository;
use App\Support\Api\StandardRefusals;
use App\Support\InstructorPay\PayTerms;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * How the instructors of a class are paid (docs/design.md INS-3): the one writer of the arrangements of
 * courses and classes and of a class's shares. A course's arrangement holds for every class of it that
 * states none of its own. A class's own arrangement is set with its shares, which name exactly the people
 * who teach it now, each a whole percent, totaling 100; shares left out are equal parts. Clearing a class's
 * arrangement takes its shares with it, so it follows its course again with equal parts.
 *
 * A class's arrangement is changed no more once its attendance is submitted, since it keeps then what was
 * in force ({@see PayAtSubmission}), and it is never cleared after. A class submitted with none set may be
 * set once afterwards, so its instructors can still be paid: the one set writes its terms into what it
 * keeps, and percents sent for the people it kept take the place of the equal parts it kept; a further set
 * is refused. A class
 * submitted before anything was kept may still be set, and cleared, where none was set until then. Nor is
 * a class's arrangement changed once it is canceled. Each act on a class holds the class's lock, as
 * submitting its attendance does, so a change and a submission never cross, and of two sets at once of a
 * class kept with none set one is taken. Nothing is rewritten when an instructor is added or
 * taken off: the shares stored are then no longer in force, and equal parts are. Each change goes through
 * the audit path with what stood before.
 */
final readonly class PayArrangements
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each act runs in. Its default connection is asked at each call.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  EventInstructors  $instructors  Who teaches a class.
     * @param  PayArrangementReader  $reader  The arrangement in force for a class.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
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

        return $this->connections->connection()->transaction(static function () use ($course, $terms): true {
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
     * @return true|Refusal A refusal: `currencyRefused`; `eventCanceled`; `attendanceSubmitted` once it is
     *                      submitted, but for the one set of a class submitted with none set, and for a
     *                      class submitted before anything was kept with none set; `invalidArgument` naming
     *                      `shares` where that one set's shares do not name exactly the people kept; `unknownReference` naming the share
     *                      of a person who does not teach the class; `invalidArgument` naming `shares` where they
     *                      do not name everyone who teaches it.
     */
    public function setForEvent(Event $event, PayTerms $terms, ?array $shares): true|Refusal
    {
        $refused = $this->currencyRefusal($terms);
        if ($refused instanceof Refusal) {
            return $refused;
        }

        return $this->connections->connection()->transaction(function () use ($event, $terms, $shares): true|Refusal {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $refused = $this->changeRefusal($locked, true);
            if ($refused instanceof Refusal) {
                return $refused;
            }
            $kept = $locked->attendance_submitted_at === null ? null : ($this->reader->keptOf([$locked])[$locked->id] ?? null);
            if ($kept instanceof SubmittedPayArrangement) {
                return $this->keepOnce($locked, $kept, $terms, $shares);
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
     * @return true|Refusal A refusal: `eventCanceled`; `attendanceSubmitted` as setting one is.
     */
    public function clearForEvent(Event $event): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event): true|Refusal {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $refused = $this->changeRefusal($locked, false);
            if ($refused instanceof Refusal) {
                return $refused;
            }
            EventPayArrangement::query()->where('event_id', $locked->id)->first()?->delete();
            $this->keepShares($locked, []);

            return true;
        });
    }

    /**
     * Why a class's arrangement is not set, or cleared, now; null where it is. Once its attendance is
     * submitted, a class that kept none set may be set once and never cleared, one that kept terms is
     * changed no more, and one submitted before anything was kept may be changed while none is in force.
     *
     * @param  Event  $event  The class, locked.
     * @param  bool  $setting  Whether it is to be set; false for cleared.
     */
    private function changeRefusal(Event $event, bool $setting): ?Refusal
    {
        if ($event->canceled_at !== null) {
            return EventRepository::canceled();
        }
        if ($event->attendance_submitted_at === null) {
            return null;
        }
        $kept = $this->reader->keptOf([$event])[$event->id] ?? null;
        $refused = $kept instanceof SubmittedPayArrangement ? ! $setting || $kept->keptTerms() !== null : $this->reader->termsInForce($event) !== null;
        if ($refused) {
            return new Refusal(RefusalCode::AttendanceSubmitted, 'You can\'t change how the instructors of this class are paid once its attendance is submitted.', 'The event\'s attendance is submitted, and it keeps what was in force then.');
        }

        return null;
    }

    /**
     * The one set of a class submitted with none set: its terms written into what it keeps, through the
     * audit path, and changed no more. Shares sent name exactly the people it kept at the submission, each
     * once, and their percents take the place of the equal parts it kept; with none sent, the percents kept
     * stand. A person kept twice, after a merge, is given the percent on their first share and nothing on
     * the others, so their shares still add up to it.
     *
     * @param  Event  $event  The class, locked.
     * @param  SubmittedPayArrangement  $kept  What it kept, none set.
     * @param  PayTerms  $terms  The arrangement.
     * @param  ?list<array{personId: string, percent: int}>  $shares  Each percent sent; null for those kept.
     * @return true|Refusal A refusal: `invalidArgument` naming `shares` where they name a person not kept, or do
     *                      not name each person kept once.
     */
    private function keepOnce(Event $event, SubmittedPayArrangement $kept, PayTerms $terms, ?array $shares): true|Refusal
    {
        $rows = SubmittedPayShare::query()->where('event_id', $event->id)->orderBy('id')->get()->all();
        if ($shares === null) {
            $kept->fillOnce($terms, $kept->shares_equal);

            return true;
        }
        $people = [];
        foreach (Person::query()->whereKey(array_values(array_unique(array_map(static fn (SubmittedPayShare $row): int => $row->person_id, $rows))))->get()->all() as $person) {
            $people[$person->publicId()->value] = $person->id;
        }
        $percents = [];
        foreach ($shares as $share) {
            $key = $people[$share['personId']] ?? null;
            if ($key === null) {
                return StandardRefusals::invalidArgument(['shares' => 'Shares can only name the instructors this class had when its attendance was submitted.']);
            }
            if (isset($percents[$key])) {
                return self::notTheKept();
            }
            $percents[$key] = $share['percent'];
        }
        if (count($percents) !== count($people)) {
            return self::notTheKept();
        }
        $kept->fillOnce($terms, false);
        $given = [];
        foreach ($rows as $row) {
            $row->replaceOnce(isset($given[$row->person_id]) ? 0 : $percents[$row->person_id]);
            $given[$row->person_id] = true;
        }

        return true;
    }

    /**
     * The refusal of shares that do not name exactly the people a class kept at its submission.
     */
    private static function notTheKept(): Refusal
    {
        return StandardRefusals::invalidArgument(['shares' => 'The shares name each person who taught this class when its attendance was submitted, once.']);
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
                return EventRepository::unknown("shares.{$index}.personId", 'It names nobody who teaches this class.');
            }
            $percents[$person->id] = $share['percent'];
        }
        if (count($percents) !== count($shares) || count($percents) !== count($teaching)) {
            return StandardRefusals::invalidArgument(['shares' => 'The shares name each person who teaches this class, once.']);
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
