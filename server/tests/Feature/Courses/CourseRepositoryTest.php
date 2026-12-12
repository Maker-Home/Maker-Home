<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Contracts\Events\CourseRepository;
use App\Enums\Events\AgeLine;
use App\Services\Courses\Courses;
use App\Support\Events\CourseDetails;
use App\Support\Memberships\Money;

/**
 * The courses as another part reads them (docs/design.md EVT-1): by id and by row key, with each default
 * as the course holds it, null where it gives none, and a retired course still answered, since a class
 * made from it names it, though it is left out of the names in use. The fixture makes the two shapes of class run today.
 */
final class CourseRepositoryTest extends CoursesTestCase
{
    public function test_the_book_is_the_courses_part_bound_once(): void
    {
        $book = $this->app->make(CourseRepository::class);

        $this->assertInstanceOf(Courses::class, $book);
        $this->assertSame($book, $this->app->make(CourseRepository::class));
    }

    public function test_a_course_for_members_and_a_course_with_two_prices_are_read_with_their_facts(): void
    {
        $book = $this->app->make(CourseRepository::class);
        $members = $this->courses->forMembers(seats: 4);
        $twoPrices = $this->courses->withTwoPrices(memberPrice: 2000, nonmemberPrice: 3500, materialsFee: 1500);

        $forMembers = $book->find($members->public_id);
        $this->assertInstanceOf(CourseDetails::class, $forMembers);
        $this->assertSame([$members->id, $members->public_id, $members->name, false], [$forMembers->key, $forMembers->id, $forMembers->name, $forMembers->retired]);
        $this->assertEquals(new Money(0, self::CURRENCY), $forMembers->pricingLevels[0]->memberPrice);
        $this->assertSame([null, null, 4, 7200], [$forMembers->pricingLevels[0]->nonmemberPrice, $forMembers->pricingLevels[0]->materialsFee, $forMembers->seats, $forMembers->lengthSeconds]);
        $this->assertSame(AgeLine::NotAtAll, $forMembers->whoCanCome->ageLines->lineFor(0));
        $this->assertSame(AgeLine::Alone, $forMembers->whoCanCome->ageLines->lineFor(16));

        $byKeys = $book->getByKeys([$twoPrices->id, $members->id, $twoPrices->id]);
        $this->assertSame([$members->id, $twoPrices->id], array_keys($byKeys));
        $this->assertEquals([new Money(2000, self::CURRENCY), new Money(3500, self::CURRENCY), new Money(1500, self::CURRENCY)], [$byKeys[$twoPrices->id]->pricingLevels[0]->memberPrice, $byKeys[$twoPrices->id]->pricingLevels[0]->nonmemberPrice, $byKeys[$twoPrices->id]->pricingLevels[0]->materialsFee]);
        $this->assertSame([], $byKeys[$twoPrices->id]->whoCanCome->ageLines->all());
    }

    public function test_a_retired_course_is_still_answered_and_an_unknown_one_is_not(): void
    {
        $book = $this->app->make(CourseRepository::class);
        $course = $this->courses->forMembers();
        $this->app->make(Courses::class)->retire($course);

        $this->assertTrue($book->find($course->public_id)?->retired);
        $this->assertTrue($book->getByKeys([$course->id])[$course->id]->retired);
        $this->assertNull($book->find($this->unknownId()->value));
        $this->assertSame([], $book->getByKeys([]));
        $this->assertSame([], $book->getByKeys([-1]));
    }

    public function test_the_names_in_use_name_every_course_not_retired_by_its_id(): void
    {
        $book = $this->app->make(CourseRepository::class);
        $kept = $this->courses->forMembers();
        $retired = $this->courses->withTwoPrices();
        $this->app->make(Courses::class)->retire($retired);

        $names = $book->listNamesInUse();

        $this->assertSame($kept->name, $names[$kept->public_id] ?? null);
        $this->assertArrayNotHasKey($retired->public_id, $names);
    }
}
