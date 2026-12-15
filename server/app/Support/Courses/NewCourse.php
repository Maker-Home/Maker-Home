<?php

declare(strict_types=1);

namespace App\Support\Courses;

use App\Enums\Courses\RosterScope;
use App\Enums\Events\AgeLine;
use App\Enums\Events\EventAudience;
use App\Support\Events\PricingLevelInput;
use App\Support\Events\RosterTypes;
use App\Support\Events\StatedTerms;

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
     * @param  list<PricingLevelInput>  $pricingLevels  The pricing levels of every class of it, in order, one or more (EVT-43).
     * @param  ?int  $lengthSeconds  The default length of a meeting, in seconds; null for none.
     * @param  ?int  $seats  The default number of seats; null for none.
     * @param  list<array{fromAge: int, line: AgeLine}>  $ageLines  Its lines, each for the band that
     *                                                              starts at an age; a band left out reads alone.
     * @param  EventAudience  $audience  Who every class of it is for.
     * @param  list<string>  $categoryIds  The public ids of its categories, none to eight.
     * @param  string  $rosterType  The key of the roster type its classes' instructors use, one that is declared.
     * @param  RosterScope  $rosterScope  Whom its instructors see.
     * @param  ?int  $pricingLevelChangeHoursBefore  Until how many hours before a class's first meeting a person changes the pricing level of their own registration; null for the setting where a change is allowed (EVT-44).
     * @param  bool  $keepsMaterialsFee  Whether a person's cancel after the full-refund deadline keeps the materials fee (EVT-7).
     * @param  StatedTerms  $terms  The terms for registering and canceling a new class of it starts with, each null for the setting (EVT-1, EVT-7).
     * @param  ?bool  $classReviewsAsked  Whether its classes ask their attendees for a review (EVT-47); null for the setting classReviewsAsked.
     * @param  bool  $pricingLevelChangeAllowed  Whether a person changes the pricing level of their own registration at all; false with no hours (EVT-44).
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $pricingLevels,
        public ?int $lengthSeconds,
        public ?int $seats,
        public array $ageLines,
        public EventAudience $audience = EventAudience::Everyone,
        public array $categoryIds = [],
        public string $rosterType = RosterTypes::STANDARD,
        public RosterScope $rosterScope = RosterScope::Registered,
        public ?int $pricingLevelChangeHoursBefore = null,
        public bool $keepsMaterialsFee = false,
        public StatedTerms $terms = new StatedTerms,
        public ?bool $classReviewsAsked = null,
        public bool $pricingLevelChangeAllowed = true,
    ) {}
}
