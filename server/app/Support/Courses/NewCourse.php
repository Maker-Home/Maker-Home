<?php

declare(strict_types=1);

namespace App\Support\Courses;

use App\Enums\Courses\RosterScope;
use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventAudience;
use App\Support\Events\RosterTypes;
use App\Support\Memberships\Money;

/**
 * A course to make (docs/design.md EVT-1, EVT-5, AGE-4, R570): its name, its description, its categories,
 * who can come and whether the agreements of its place are asked, its roster type and its roster scope, and each default it gives, null for none
 * and never read as zero.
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
     * @param  EventAudience  $audience  Who every class of it is for.
     * @param  bool  $agreementsAsked  Whether every class of it asks the agreements the place it is held in requires (the course's own documents are asked either way).
     * @param  list<string>  $categoryIds  The public ids of its categories, none to eight.
     * @param  string  $rosterType  The key of the roster type its classes' instructors use, one that is declared.
     * @param  RosterScope  $rosterScope  Whom its instructors see.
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
        public EventAudience $audience = EventAudience::Everyone,
        public bool $agreementsAsked = true,
        public array $categoryIds = [],
        public string $rosterType = RosterTypes::STANDARD,
        public RosterScope $rosterScope = RosterScope::Registered,
    ) {}
}
