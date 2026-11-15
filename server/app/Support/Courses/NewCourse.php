<?php

declare(strict_types=1);

namespace App\Support\Courses;

use App\Enums\EventGround\AgeLine;
use App\Support\Memberships\Money;

/**
 * A course to make (docs/design.md EVT-1, EVT-5, AGE-4): its name, its description, and each default it
 * gives, null for none and never read as zero.
 */
final readonly class NewCourse
{
    /**
     * @param  string  $name  What it is called.
     * @param  string  $description  Its description, plain text.
     * @param  ?Money  $memberPrice  The default price for a member; null for none.
     * @param  ?Money  $nonmemberPrice  The default price for a nonmember; null for none.
     * @param  ?Money  $materialsFee  The default materials fee; null for none.
     * @param  ?int  $lengthSeconds  The default length of a meeting, in seconds; null for none.
     * @param  ?int  $seats  The default number of seats; null for none.
     * @param  list<array{fromAge: int, line: AgeLine}>  $ageLines  Its lines, each for the band that
     *                                                              starts at an age; a band left out reads alone.
     */
    public function __construct(
        public string $name,
        public string $description,
        public ?Money $memberPrice,
        public ?Money $nonmemberPrice,
        public ?Money $materialsFee,
        public ?int $lengthSeconds,
        public ?int $seats,
        public array $ageLines,
    ) {}
}
