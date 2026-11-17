<?php

/*
 * A class's prices, materials fee, length and seats are its course's, and are kept there alone
 * (docs/design.md EVT-1, EVT-2, EVT-6, P6). Until now a class copied them from its course when it was made
 * and they were then its own. From now every class reads them from its course, so a class states none.
 *
 * The classes on file are brought to their courses once, here. Where a course states no value that a class
 * of it states (no price, no fee, no length, no limit), the course first takes the value of its most recent
 * class, not canceled, that states one: a price, a fee or a limit from a class people register for here,
 * the length from any class. Dropping it would otherwise leave a published class with no price. Then the
 * course's value stands for every class of it. A class whose own value differed from what it now reads from
 * its course is logged with both values, and the upgrade prints how many there were. The zeros and nulls of
 * a class nobody registers for here, of a class for members and of a private class are no difference: they
 * are read the same from the course. Then each class's eight columns are emptied, and a constraint holds a
 * class to none. A general event keeps its own. What a person paid is untouched: a registration keeps its
 * own amount and its invoice, and a purchase its lines. Each row is written through its own audit path, as
 * the system's doing. A fresh install has no course and no event when this runs, and changes nothing but
 * the schema.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\ConsoleOutput;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:classPricesAndSeatsOnCourse';

    /** Each of the five as the events table and the courses table name it: the amount's column, then the currency's, or null. */
    private const array FIELDS = [
        'memberPrice' => ['member_price_amount', 'member_price_amount', 'member_price_currency'],
        'nonmemberPrice' => ['nonmember_price_amount', 'nonmember_price_amount', 'nonmember_price_currency'],
        'materialsFee' => ['materials_fee_amount', 'materials_fee_amount', 'materials_fee_currency'],
        'lengthSeconds' => ['length_seconds', 'length_seconds', null],
        'seats' => ['seat_limit', 'seats', null],
    ];

    /** The eight columns a class no longer states. */
    private const array COLUMNS = ['seat_limit', 'member_price_amount', 'member_price_currency', 'nonmember_price_amount', 'nonmember_price_currency', 'materials_fee_amount', 'materials_fee_currency', 'length_seconds'];

    /**
     * Fill each course from its classes where it states nothing, log each class that differed, empty each
     * class's columns, and hold the new shape with a constraint.
     */
    public function up(): void
    {
        $differed = 0;
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function () use (&$differed): void {
            foreach ((new Course)->newQuery()->orderBy('id')->get() as $course) {
                $this->fillCourse($course);
                $differed += $this->logDifferences($course);
            }
            foreach ((new Event)->newQuery()->whereNotNull('course_id')->orderBy('id')->get() as $event) {
                $event->fill(array_fill_keys(self::COLUMNS, null));
                if ($event->isDirty()) {
                    $event->save();
                }
            }
        });
        app(LoggerInterface::class)->info('Classes now read their prices, materials fee, length and seats from their course', ['classesThatDiffered' => $differed]);
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            (new ConsoleOutput)->writeln("  Classes whose price, materials fee, length or seats differed from their course's: {$differed}. Each now follows its course.");
        }

        $empty = implode(' AND ', array_map(static fn (string $column): string => "{$column} IS NULL", self::COLUMNS));
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_prices_and_seats_of_a_general_event_alone CHECK (course_id IS NULL OR ({$empty}))");
    }

    /**
     * Give a course each value it states none of, from its most recent class, not canceled, that states
     * one: a price, the fee or the limit from a class people register for here, the length from any.
     *
     * @param  Course  $course  The course.
     */
    private function fillCourse(Course $course): void
    {
        foreach (self::FIELDS as $field => [$eventColumn, $courseColumn, $currencyColumn]) {
            if ($course->getAttribute($courseColumn) !== null) {
                continue;
            }
            $query = DB::table('events')->where('course_id', $course->id)->whereNull('canceled_at')->whereNotNull($eventColumn);
            if ($field !== 'lengthSeconds') {
                $query->where('registration', 'here');
            }
            $latest = $query->orderByDesc('created_at')->orderByDesc('id')->first();
            if ($latest === null) {
                continue;
            }
            /** @var object{member_price_amount: ?int, member_price_currency: ?string, nonmember_price_amount: ?int, nonmember_price_currency: ?string, materials_fee_amount: ?int, materials_fee_currency: ?string, length_seconds: ?int, seat_limit: ?int} $latest */
            $course->setAttribute($courseColumn, (int) $latest->{$eventColumn});
            if ($currencyColumn !== null) {
                $course->setAttribute($currencyColumn, $latest->{$currencyColumn});
            }
        }
        if ($course->isDirty()) {
            $course->save();
        }
    }

    /**
     * Log each class of a course, not canceled, whose own value differs from what it reads from its course
     * now, with both values.
     *
     * @param  Course  $course  The course, filled.
     * @return int How many classes differed.
     */
    private function logDifferences(Course $course): int
    {
        $differed = 0;
        $log = app(LoggerInterface::class);
        foreach (DB::table('events')->where('course_id', $course->id)->whereNull('canceled_at')->orderBy('id')->get() as $row) {
            /** @var object{public_id: string, registration: string, private: bool, member_price_amount: ?int, nonmember_price_amount: ?int, materials_fee_amount: ?int, length_seconds: ?int, seat_limit: ?int} $row */
            $differences = [];
            foreach (self::FIELDS as $field => [$eventColumn, $courseColumn]) {
                $own = $row->{$eventColumn} === null ? null : (int) $row->{$eventColumn};
                $stated = $course->getAttribute($courseColumn);
                $read = $this->readFromCourse($field, is_int($stated) ? $stated : null, (string) $row->registration, (bool) $row->private, $course->audience->value);
                if ($own !== $read) {
                    $differences[$field] = ['class' => $own, 'course' => $read];
                }
            }
            if ($differences !== []) {
                $differed++;
                $log->warning('A class had a price, a materials fee, a length or seats of its own that differed from its course, and now follows its course', ['eventId' => $row->public_id, 'courseId' => $course->public_id, 'differences' => $differences]);
            }
        }

        return $differed;
    }

    /**
     * One of the five as a class reads it from its course: a class nobody registers for here costs nothing
     * and has no materials fee and no limit, one a person signs up for elsewhere states none, and one for
     * members or a private one has no nonmember's price. The length is the course's for every class.
     *
     * @param  string  $field  Which of the five.
     * @param  ?int  $value  The course's value; null for none.
     * @param  string  $registration  How a person comes to the class, as stored.
     * @param  bool  $private  Whether the class is private.
     * @param  string  $audience  Who the course is for, as stored.
     */
    private function readFromCourse(string $field, ?int $value, string $registration, bool $private, string $audience): ?int
    {
        if ($field === 'lengthSeconds') {
            return $value;
        }
        if ($field === 'nonmemberPrice' && ($audience !== 'everyone' || $private)) {
            return null;
        }
        if ($registration === 'none') {
            return in_array($field, ['memberPrice', 'nonmemberPrice'], true) ? 0 : null;
        }

        return $registration === 'here' ? $value : null;
    }
};
