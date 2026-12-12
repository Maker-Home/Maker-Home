<?php

declare(strict_types=1);

namespace Tests\Support\Events;

use App\Models\Areas\Area;
use App\Models\Courses\Course;
use App\Models\Documents\Document;
use App\Services\Courses\Courses;
use App\Support\Courses\CourseChange;
use App\Support\Events\AreaDetails;
use App\Support\Events\CourseDetails;
use App\Support\Events\EventCategoryDetails;
use App\Support\Events\PricingLevelInput;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\CourseFixture;
use Database\Fixtures\EventCategoryFixture;
use Database\Fixtures\SignedAgreementFixture;

/**
 * The one way the events part's tests make the areas, categories and courses events name (section 3.3 of
 * the events plan): those are other parts' records, so this stands between the tests and those parts, and
 * makes each through that part's own fixture and service, as an operation would. Every name has a random
 * tail, so a test reads a name from the facts it was given and never types one.
 *
 * A test whose events ask agreements takes a copy that lists them ({@see listing()}): every area it makes sits
 * inside an area of the copy's own that lists them, so an event held there asks them (docs/design.md ACC-30,
 * AGR-4), and {@see relist()} changes what they all ask at once. That area sits inside one at the top that
 * lists nothing, so what the areas at the top list, which an event held elsewhere asks, does not grow with them.
 * A plain copy is made of nothing of the agreements part, which is handed in only to {@see listing()}: making
 * one builds none of the services a test swaps out after its base's setUp (the store of files reads the
 * plugins, and keeps those of the folders read when it was made).
 */
final readonly class SetUpForEvents
{
    /**
     * @param  AreaFixture  $areas  The areas.
     * @param  EventCategoryFixture  $categories  The categories.
     * @param  CourseFixture  $courseFixture  The courses' shapes.
     * @param  Courses  $courses  The courses part, which answers a course's facts and changes one.
     * @param  ?SignedAgreementFixture  $signedAgreements  Lists agreements on an area; null for a plain copy.
     * @param  ?AreaDetails  $inside  The area that lists the agreements, which every area made sits inside; null for a plain copy.
     */
    public function __construct(
        private AreaFixture $areas,
        private EventCategoryFixture $categories,
        private CourseFixture $courseFixture,
        private Courses $courses,
        private ?SignedAgreementFixture $signedAgreements = null,
        private ?AreaDetails $inside = null,
    ) {}

    /**
     * A copy every area of which asks some agreements, in order: each is made inside one area that lists them,
     * which sits inside one at the top that lists nothing.
     *
     * @param  SignedAgreementFixture  $signedAgreements  Lists the agreements on the area.
     * @param  Document  ...$agreements  The agreements, each signed and not retired.
     */
    public function listing(SignedAgreementFixture $signedAgreements, Document ...$agreements): self
    {
        $copy = new self($this->areas, $this->categories, $this->courseFixture, $this->courses, $signedAgreements, $this->areas->area('Building', $this->areas->area('Site')));
        $copy->relist(...$agreements);

        return $copy;
    }

    /**
     * Change what every area of a copy that lists agreements asks from now on, in order, in place of what it
     * asked.
     *
     * @param  Document  ...$agreements  The agreements, each signed and not retired; none to ask none.
     *
     * @throws \LogicException For a plain copy.
     */
    public function relist(Document ...$agreements): void
    {
        $inside = $this->inside ?? throw new \LogicException('A plain copy lists no agreements.');
        $signedAgreements = $this->signedAgreements ?? throw new \LogicException('A plain copy lists no agreements.');
        $signedAgreements->requireOn((new Area)->newQuery()->whereKey($inside->key)->firstOrFail(), ...$agreements);
    }

    /**
     * An area, inside the area that lists the agreements of a copy that lists some.
     *
     * @param  string  $name  The start of its name.
     * @param  bool  $retired  Whether it is retired.
     */
    public function area(string $name = 'Area one', bool $retired = false): AreaDetails
    {
        if ($this->inside === null) {
            return $retired ? $this->areas->retiredArea($name) : $this->areas->area($name);
        }
        $area = $this->areas->area($name, $this->inside);

        return $retired ? $this->areas->retire($area) : $area;
    }

    /**
     * A category.
     *
     * @param  string  $name  The start of its name.
     * @param  bool  $retired  Whether it is retired.
     */
    public function category(string $name = 'Sample category', bool $retired = false): EventCategoryDetails
    {
        return $retired ? $this->categories->retiredCategory($name) : $this->categories->category($name);
    }

    /**
     * A course for members that gives a sign-off: a member's price alone, two hours and few seats, and
     * closed to the youngest band.
     *
     * @param  Money  $memberPrice  The member's price, zero where it is free.
     * @param  int  $seats  Its seats.
     * @param  bool  $retired  Whether it is retired.
     */
    public function membersCourse(Money $memberPrice, int $seats = 6, bool $retired = false): CourseDetails
    {
        $course = $this->courseFixture->forMembers($seats, $memberPrice->amount);
        if ($retired) {
            $this->courses->retire($course);
        }

        return $this->getDetails($course);
    }

    /**
     * A course with two prices and a materials fee, three hours and twelve seats.
     *
     * @param  Money  $memberPrice  The member's price.
     * @param  Money  $nonmemberPrice  The nonmember's price.
     * @param  Money  $materialsFee  The materials fee.
     */
    public function twoPriceCourse(Money $memberPrice, Money $nonmemberPrice, Money $materialsFee): CourseDetails
    {
        return $this->getDetails($this->courseFixture->withTwoPrices($memberPrice->amount, $nonmemberPrice->amount, $materialsFee->amount));
    }

    /**
     * A course changed after classes of it were made: its description, its member's price and its seats,
     * through the courses part.
     *
     * @param  CourseDetails  $course  The course.
     * @param  string  $description  Its new description.
     * @param  ?Money  $memberPrice  Its new member's price.
     * @param  ?int  $seats  Its new seats.
     *
     * @throws \LogicException When the course is not on record, or the change is refused.
     */
    public function changeCourse(CourseDetails $course, string $description, ?Money $memberPrice, ?int $seats): CourseDetails
    {
        $record = $this->courses->record($course->id) ?? throw new \LogicException('The sample course is not on record.');
        $first = $course->pricingLevels[0];
        $changed = $this->courses->change($record, new CourseChange(null, $description, [new PricingLevelInput($first->id, $first->name, $first->description, $memberPrice, $first->nonmemberPrice, $first->materialsFee, $first->limit)], false, null, true, $seats, null));
        if ($changed instanceof Refusal) {
            throw new \LogicException("The change was refused: {$changed->code->value}, {$changed->devMessage}");
        }

        return $this->getDetails($changed);
    }

    /**
     * A course's facts, as the events part reads them.
     *
     * @param  Course  $course  The course.
     *
     * @throws \LogicException When the course is not on record.
     */
    private function getDetails(Course $course): CourseDetails
    {
        return $this->courses->find($course->public_id) ?? throw new \LogicException('The sample course is not on record.');
    }
}
