<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Support\Memberships\Money;

/**
 * What the events part knows of a course, what is taught (docs/design.md EVT-1, R570): its name, its
 * description and its categories, its rules, its prices, its materials fee, the length of a meeting and its
 * seats, and the tax class each of its two lines is set apart in, which every class of it reads from here,
 * and what a class's registrations open, which a class takes when it is made. A value left out is null, and null is not zero: a class of a course with no
 * member's price has none. A retired course stays on the events that name it and is offered to no new
 * event.
 */
final readonly class CourseFacts
{
    /**
     * @param  int  $key  The course's row key, which never leaves the server.
     * @param  string  $id  The course's public id.
     * @param  string  $name  The course's name.
     * @param  string  $description  The course's description, as plain text.
     * @param  ?Money  $memberPrice  The price a member pays at every class of it, before tax and any discount, or null for none.
     * @param  ?Money  $nonmemberPrice  The price a nonmember pays at every class of it, before tax and any discount, or null for none.
     * @param  ?Money  $materialsFee  The fee for materials at every class of it, or null for none.
     * @param  ?int  $lengthSeconds  The length of a meeting of every class of it, in seconds, or null for none.
     * @param  ?int  $seats  The seats of every class of it, counting the people who attend and never an instructor, or null for no limit.
     * @param  WhoCanCome  $whoCanCome  Who can come to every class of it: who it is for and the line for each age band that has one (AGE-4, R570).
     * @param  bool  $agreementsAsked  Whether every class of it asks the agreements the place it is held in requires (the course's own documents are asked either way).
     * @param  list<int>  $categoryKeys  The row keys of its categories, in the order they were named.
     * @param  bool  $retired  Whether the course is retired.
     * @param  EventAccess  $access  What a class's registrations open, a usual arrangement a class takes when it is made (EVT-34, R392).
     * @param  ?string  $rosterType  The key of the roster type it stores, declared or not; null for a course read while the migration that adds it is pending.
     * @param  ?string  $seatTaxClassKey  The tax class the seat of every class of it is set apart in (PAY-67); null for the class of its type.
     * @param  ?string  $materialsFeeTaxClassKey  The tax class the materials fee of every class of it is set apart in; null for the class of its type.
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
        public bool $agreementsAsked,
        public array $categoryKeys,
        public bool $retired,
        public EventAccess $access,
        public ?string $rosterType = null,
        public ?string $seatTaxClassKey = null,
        public ?string $materialsFeeTaxClassKey = null,
    ) {}
}
