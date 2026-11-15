<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

use App\Http\Resources\Memberships\Money;
use App\Support\PublicId;

/**
 * A course, as the API gives it (docs/design.md EVT-1, EVT-5, AGE-4): what every class of it shares. Each
 * default is null where the course gives none, and zero where it is free; a class made from the course
 * takes them as its own, and a later change of the course changes no class. Its lines are given for every
 * age band as the bands are set now.
 */
final readonly class Course
{
    /**
     * @param  PublicId  $id  The course's id.
     * @param  string  $name  What it is called.
     * @param  string  $description  Its description: plain text, every line ended by a line feed, shown as
     *                               text and never as markup.
     * @param  ?Money  $memberPrice  The default price for a member, before tax and any discount; null for
     *                               no default.
     * @param  ?Money  $nonmemberPrice  The default price for a nonmember, before tax and any discount; null
     *                                  for no default.
     * @param  ?Money  $materialsFee  The default materials fee; null for no default.
     * @param  ?int  $lengthSeconds  The default length of a meeting, in seconds; null for no default.
     * @param  ?int  $seats  The default number of seats, counting the people who attend and never an
     *                       instructor; null for no default.
     * @param  list<CourseAgeLine>  $ageLines  A line for every age band, youngest first.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired, and so offered to no new class; null
     *                                          while it is offered.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public string $description,
        public ?Money $memberPrice,
        public ?Money $nonmemberPrice,
        public ?Money $materialsFee,
        public ?int $lengthSeconds,
        public ?int $seats,
        public array $ageLines,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}
}
