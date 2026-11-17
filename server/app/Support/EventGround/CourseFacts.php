<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Support\Memberships\Money;

/**
 * What the events part knows of a course, what is taught (docs/design.md EVT-1, R570): its name, its
 * description and its categories, its rules, which every class of it reads from here, and the usual
 * arrangements a class of it starts from, what its registrations open among them. A default left out is null, and null
 * is not zero: a class made from a course with no default member's price is given none. A retired course
 * stays on the events that name it and is offered to no new event.
 */
final readonly class CourseFacts
{
    /**
     * @param  int  $key  The course's row key, which never leaves the server.
     * @param  string  $id  The course's public id.
     * @param  string  $name  The course's name.
     * @param  string  $description  The course's description, as plain text.
     * @param  ?Money  $memberPrice  The default price a member pays, before tax and any discount, or null for no default.
     * @param  ?Money  $nonmemberPrice  The default price a nonmember pays, before tax and any discount, or null for no default.
     * @param  ?Money  $materialsFee  The default fee for materials, or null for no default.
     * @param  ?int  $lengthSeconds  The default length of a class, in seconds, or null for no default.
     * @param  ?int  $seats  The default number of seats, counting the people who attend and never an instructor, or null for no default.
     * @param  WhoCanCome  $whoCanCome  Who can come to every class of it: who it is for and the line for each age band that has one (AGE-4, R570).
     * @param  bool  $waiverAsked  Whether every class of it asks the liability waiver.
     * @param  list<int>  $categoryKeys  The row keys of its categories, in the order they were named.
     * @param  bool  $retired  Whether the course is retired.
     * @param  EventAccess  $access  What a class's registrations open, a usual arrangement a class takes when it is made (EVT-34, R392).
     */
    public function __construct(
        public int $key,
        public string $id,
        public string $name,
        public string $description,
        public ?Money $memberPrice,
        public ?Money $nonmemberPrice,
        public ?Money $materialsFee,
        public ?int $lengthSeconds,
        public ?int $seats,
        public WhoCanCome $whoCanCome,
        public bool $waiverAsked,
        public array $categoryKeys,
        public bool $retired,
        public EventAccess $access,
    ) {}
}
