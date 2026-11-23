<?php

declare(strict_types=1);

namespace App\Support\Courses;

use App\Enums\Courses\RosterScope;
use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventAudience;
use App\Support\Memberships\Money;

/**
 * A change of a course (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): only what was sent changes. A default
 * sent as null is taken away, so each default carries whether it was sent beside its value, and a default
 * not sent is kept as it is.
 */
final readonly class CourseChange
{
    /**
     * @param  ?string  $name  The new name; null where none was sent.
     * @param  ?string  $description  The new description; null where none was sent.
     * @param  bool  $memberPriceSent  Whether the member's price was sent.
     * @param  ?Money  $memberPrice  The member's price sent; null for no default.
     * @param  bool  $nonmemberPriceSent  Whether the nonmember's price was sent.
     * @param  ?Money  $nonmemberPrice  The nonmember's price sent; null for no default.
     * @param  bool  $materialsFeeSent  Whether the materials fee was sent.
     * @param  ?Money  $materialsFee  The materials fee sent; null for no default.
     * @param  bool  $lengthSecondsSent  Whether the length was sent.
     * @param  ?int  $lengthSeconds  The length sent, in seconds; null for no default.
     * @param  bool  $seatsSent  Whether the seats were sent.
     * @param  ?int  $seats  The seats sent; null for no default.
     * @param  ?list<array{fromAge: int, line: AgeLine}>  $ageLines  The lines that replace the course's
     *                                                               whole; null where none were sent.
     * @param  ?EventAudience  $audience  Who every class of it is for, sent with the lines as who can come; null where it was not sent.
     * @param  ?bool  $agreementsAsked  Whether every class of it asks the agreements the place it is held in requires (the course's own documents are asked either way); null where it was not sent.
     * @param  ?list<string>  $categoryIds  The public ids of the categories that replace its own; null where none were sent.
     * @param  ?string  $rosterType  The key of the roster type its classes' instructors use from now; null where it was not sent.
     * @param  ?RosterScope  $rosterScope  Whom its instructors see from now; null where it was not sent.
     */
    public function __construct(
        public ?string $name,
        public ?string $description,
        public bool $memberPriceSent,
        public ?Money $memberPrice,
        public bool $nonmemberPriceSent,
        public ?Money $nonmemberPrice,
        public bool $materialsFeeSent,
        public ?Money $materialsFee,
        public bool $lengthSecondsSent,
        public ?int $lengthSeconds,
        public bool $seatsSent,
        public ?int $seats,
        public ?array $ageLines,
        public ?EventAudience $audience = null,
        public ?bool $agreementsAsked = null,
        public ?array $categoryIds = null,
        public ?string $rosterType = null,
        public ?RosterScope $rosterScope = null,
    ) {}
}
