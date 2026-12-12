<?php

declare(strict_types=1);

namespace Tests\Support\Events;

use App\Contracts\Events\CourseRepository;
use App\Enums\Events\EventAudience;
use App\Support\Events\AgeLines;
use App\Support\Events\CourseDetails;
use App\Support\Events\EventAccess;
use App\Support\Events\PricingLevelDetails;
use App\Support\Events\WhoCanCome;
use App\Support\Memberships\Money;
use App\Support\PublicId;

/**
 * The courses a test adds, for a test of a part that reads courses through their contract alone. Each
 * course is given the next row key and a random public id, as the courses part gives them. A default
 * left out is null, as a course's is.
 */
final class FakeCourseRepository implements CourseRepository
{
    /** @var array<int, CourseDetails> Each course added, by its row key. */
    private array $courses = [];

    /**
     * Add a course, its facts in the order the facts take them.
     *
     * @param  string  $name  Its name: a placeholder, never a real course's.
     * @param  string  $description  Its description, as plain text.
     * @param  ?Money  $memberPrice  Its default member's price, or null for none.
     * @param  ?Money  $nonmemberPrice  Its default nonmember's price, or null for none.
     * @param  ?Money  $materialsFee  Its default materials fee, or null for none.
     * @param  ?int  $lengthSeconds  Its default length in seconds, or null for none.
     * @param  ?int  $seats  Its default number of seats, or null for none.
     * @param  AgeLines  $ageLines  Its lines; none, so every band reads alone, where left out.
     * @param  bool  $retired  Whether it is retired.
     * @param  EventAudience  $audience  Who every class of it is for.
     * @param  bool  $agreementsAsked  Whether every class of it asks the agreements of its place.
     * @param  list<int>  $categoryKeys  Its categories' row keys.
     * @return CourseDetails The course added.
     */
    public function add(
        string $name = 'Safety class one',
        string $description = 'A sample course.',
        ?Money $memberPrice = null,
        ?Money $nonmemberPrice = null,
        ?Money $materialsFee = null,
        ?int $lengthSeconds = null,
        ?int $seats = null,
        AgeLines $ageLines = new AgeLines([]),
        bool $retired = false,
        EventAudience $audience = EventAudience::Everyone,
        bool $agreementsAsked = true,
        array $categoryKeys = [],
    ): CourseDetails {
        $course = new CourseDetails(
            count($this->courses) + 1,
            PublicId::fromBits(random_bytes(16))->value,
            $name,
            $description,
            [new PricingLevelDetails((count($this->courses) + 1) * 10, PublicId::fromBits(random_bytes(16))->value, 0, null, null, $memberPrice, $nonmemberPrice, $materialsFee, null, false)],
            $lengthSeconds,
            $seats,
            new WhoCanCome($audience, $ageLines),
            $agreementsAsked,
            $categoryKeys,
            $retired,
            EventAccess::starting(),
        );
        $this->courses[$course->key] = $course;

        return $course;
    }

    /**
     * The course a public id names, retired or not.
     *
     * @param  string  $courseId  The course's public id.
     */
    #[\Override]
    public function find(string $courseId): ?CourseDetails
    {
        foreach ($this->courses as $course) {
            if ($course->id === $courseId) {
                return $course;
            }
        }

        return null;
    }

    /**
     * The courses that row keys name, retired ones included.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, CourseDetails>
     */
    #[\Override]
    public function getByKeys(array $keys): array
    {
        return array_intersect_key($this->courses, array_flip($keys));
    }

    /**
     * The name of every course added that is not retired, by its public id.
     *
     * @return array<string, string>
     */
    #[\Override]
    public function listNamesInUse(): array
    {
        $names = [];
        foreach ($this->courses as $course) {
            if (! $course->retired) {
                $names[$course->id] = $course->name;
            }
        }

        return $names;
    }
}
