<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\EventGround\CourseBook;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Courses\Course;
use App\Models\Courses\CourseAgeLine;
use App\Services\EventGround\AgeLineCheck;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Courses\CourseChange;
use App\Support\Courses\NewCourse;
use App\Support\EventGround\AgeLines;
use App\Support\EventGround\CourseFacts;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * Courses (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): the one place a course and its lines for the age
 * bands are made, changed, retired, found and listed. Who may do which is the permission function's; each
 * change, of a line as of the course, is audited.
 *
 * A default is null where the course gives none, and zero is free: nothing here turns one into the other.
 * Every price is in the organization's currency, or the call is refused. A line names its band by the age
 * the band starts at, as the bands are set at the moment it is given ({@see AgeLineCheck}); the lines sent
 * replace the course's whole, and a band left out has no row and reads alone. A change takes the course's
 * row for update, so two changes of one course take turns. A course is retired, never deleted, and a
 * retired one is still answered by {@see find()} and {@see byKeys()}, since a class made from it names it.
 * Nothing here reaches an event: an event takes a course's facts when it is made, and a later change of
 * the course changes no event.
 */
final readonly class Courses implements CourseBook
{
    /** The price fields, each by its column's stem, as a refusal names it. */
    private const array PRICE_FIELDS = ['member_price' => 'memberPrice', 'nonmember_price' => 'nonmemberPrice', 'materials_fee' => 'materialsFee'];

    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  AgeLineCheck  $ageLines  Checks each line against the bands as set now.
     * @param  ClockInterface  $clock  The moment a course is retired.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private SettingsReader $settings,
        private AgeLineCheck $ageLines,
        private ClockInterface $clock,
    ) {}

    /**
     * Make a course with its lines.
     *
     * @param  NewCourse  $course  Its facts.
     * @return Course|Refusal A refusal: `currencyRefused` naming the price that is in another currency than
     *                        the organization's; `ageBandUnknown` for a line of an age that starts no band.
     */
    public function create(NewCourse $course): Course|Refusal
    {
        $refusal = $this->pricesRefusal(['member_price' => $course->memberPrice, 'nonmember_price' => $course->nonmemberPrice, 'materials_fee' => $course->materialsFee]);
        if ($refusal !== null) {
            return $refusal;
        }
        $lines = $this->ageLines->check($course->ageLines);
        if ($lines instanceof Refusal) {
            return $lines;
        }

        return $this->database->transaction(function () use ($course, $lines): Course {
            $record = new Course([
                'name' => $course->name,
                'description' => $course->description,
                ...self::priceColumns('member_price', $course->memberPrice),
                ...self::priceColumns('nonmember_price', $course->nonmemberPrice),
                ...self::priceColumns('materials_fee', $course->materialsFee),
                'length_seconds' => $course->lengthSeconds,
                'seats' => $course->seats,
            ]);
            $record->save();
            $this->setLines($record, $lines);

            return $record;
        });
    }

    /**
     * Change a course: each fact sent, and nothing else. A change that changes nothing writes nothing.
     *
     * @param  Course  $course  The course, retired or not; it is given the stored values after the change.
     * @param  CourseChange  $change  What changes.
     * @return Course|Refusal A refusal: `currencyRefused` naming the price that is in another currency than
     *                        the organization's; `ageBandUnknown` for a line of an age that starts no band.
     */
    public function change(Course $course, CourseChange $change): Course|Refusal
    {
        $prices = [];
        if ($change->memberPriceSent) {
            $prices['member_price'] = $change->memberPrice;
        }
        if ($change->nonmemberPriceSent) {
            $prices['nonmember_price'] = $change->nonmemberPrice;
        }
        if ($change->materialsFeeSent) {
            $prices['materials_fee'] = $change->materialsFee;
        }
        $refusal = $this->pricesRefusal($prices);
        if ($refusal !== null) {
            return $refusal;
        }
        $lines = $change->ageLines === null ? null : $this->ageLines->check($change->ageLines);
        if ($lines instanceof Refusal) {
            return $lines;
        }

        return $this->database->transaction(function () use ($course, $change, $prices, $lines): Course {
            $stored = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $columns = array_filter(['name' => $change->name, 'description' => $change->description], static fn (?string $value): bool => $value !== null);
            foreach ($prices as $stem => $price) {
                $columns = [...$columns, ...self::priceColumns($stem, $price)];
            }
            if ($change->lengthSecondsSent) {
                $columns['length_seconds'] = $change->lengthSeconds;
            }
            if ($change->seatsSent) {
                $columns['seats'] = $change->seats;
            }
            $stored->fill($columns);
            if ($stored->isDirty()) {
                $stored->save();
            }
            if ($lines !== null) {
                $this->setLines($stored, $lines);
            }
            $course->setRawAttributes($stored->getAttributes(), true);

            return $course;
        });
    }

    /**
     * Retire a course: it is offered to no new event and listed no more, and is kept for the events that
     * name it. A course retired already is left as it is.
     *
     * @param  Course  $course  The course; it is given the stored values after.
     */
    public function retire(Course $course): Course
    {
        return $this->database->transaction(function () use ($course): Course {
            $stored = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            if ($stored->retired_at === null) {
                $stored->retired_at = CarbonImmutable::instance($this->clock->now());
                $stored->save();
            }
            $course->setRawAttributes($stored->getAttributes(), true);

            return $course;
        });
    }

    /**
     * A course's record by its public id, retired or not, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function record(string $publicId): ?Course
    {
        return Course::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of the courses not retired, by name.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Course>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Course::query()->whereNull('retired_at')->orderBy('name')->orderBy('id');

        /** @var Page<Course>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The lines set on each course.
     *
     * @param  list<Course>  $courses  The courses.
     * @return array<int, AgeLines> By the courses' row keys; a course with no line has an empty set.
     */
    public function linesOf(array $courses): array
    {
        $lines = [];
        foreach ($courses as $course) {
            $lines[$course->id] = [];
        }
        if ($lines === []) {
            return [];
        }
        foreach (CourseAgeLine::query()->whereIn('course_id', array_keys($lines))->orderBy('from_age')->get()->all() as $row) {
            $lines[$row->course_id][$row->from_age] = $row->line;
        }

        return array_map(static fn (array $set): AgeLines => new AgeLines($set), $lines);
    }

    /**
     * The course an id names, retired or not; null only for an id that names no course.
     *
     * @param  string  $courseId  The public id.
     */
    #[\Override]
    public function find(string $courseId): ?CourseFacts
    {
        $course = $this->record($courseId);

        return $course === null ? null : $this->facts([$course])[$course->id];
    }

    /**
     * The courses of the row keys given, retired ones included, by key.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, CourseFacts>
     */
    #[\Override]
    public function byKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        return $this->facts(array_values(Course::query()->whereKey(array_values(array_unique($keys)))->orderBy('id')->get()->all()));
    }

    /**
     * What each course holds, as another part reads it.
     *
     * @param  list<Course>  $courses  The courses.
     * @return array<int, CourseFacts> By row key.
     */
    private function facts(array $courses): array
    {
        $lines = $this->linesOf($courses);
        $facts = [];
        foreach ($courses as $course) {
            $facts[$course->id] = new CourseFacts(
                $course->id,
                $course->public_id,
                $course->name,
                $course->description,
                $course->memberPrice(),
                $course->nonmemberPrice(),
                $course->materialsFee(),
                $course->length_seconds,
                $course->seats,
                $lines[$course->id],
                $course->retired_at !== null,
            );
        }

        return $facts;
    }

    /**
     * Set a course's lines whole: each band given its line, and each other band's row removed, so that it
     * reads alone. A line that does not change is not written.
     *
     * @param  Course  $course  The course, saved.
     * @param  AgeLines  $lines  The lines it has from now.
     */
    private function setLines(Course $course, AgeLines $lines): void
    {
        $given = $lines->all();
        foreach (CourseAgeLine::query()->where('course_id', $course->id)->lockForUpdate()->get()->all() as $row) {
            $line = $given[$row->from_age] ?? null;
            unset($given[$row->from_age]);
            if ($line === null) {
                $row->delete();

                continue;
            }
            $row->line = $line;
            if ($row->isDirty()) {
                $row->save();
            }
        }
        foreach ($given as $fromAge => $line) {
            (new CourseAgeLine(['course_id' => $course->id, 'from_age' => $fromAge, 'line' => $line]))->save();
        }
    }

    /**
     * The refusal of a price in another currency than the organization's, if one is.
     *
     * @param  array<string, ?Money>  $prices  The prices given, by their column's stem; null for no default.
     */
    private function pricesRefusal(array $prices): ?Refusal
    {
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        foreach ($prices as $stem => $price) {
            if ($price !== null && $price->currency !== $currency) {
                $field = self::PRICE_FIELDS[$stem];

                return new Refusal(RefusalCode::CurrencyRefused, 'This is not in the currency the organization charges in.', "The {$field} is in {$price->currency}, and the organization charges in {$currency}.", [$field => "A price in {$currency}."]);
            }
        }

        return null;
    }

    /**
     * The two columns of a price: both null for no default.
     *
     * @param  string  $stem  The columns' stem.
     * @param  ?Money  $price  The price; null for none.
     * @return array<string, int|string|null>
     */
    private static function priceColumns(string $stem, ?Money $price): array
    {
        return ["{$stem}_amount" => $price?->amount, "{$stem}_currency" => $price?->currency];
    }
}
