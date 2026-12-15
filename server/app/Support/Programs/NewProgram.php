<?php

declare(strict_types=1);

namespace App\Support\Programs;

use App\Enums\Programs\RosterScope;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionRegistration;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\RosterTypes;
use App\Support\Sessions\StatedTerms;

/**
 * A program to make (docs/design.md EVT-1, EVT-5, AGE-4, R570): its name, its description, its categories,
 * who can come, how a person comes to its sessions and whether the agreements of its place are asked, its roster type and its roster scope, and each default it gives, null for none
 * and never read as zero.
 */
final readonly class NewProgram
{
    /**
     * @param  string  $name  What it is called.
     * @param  string  $description  Its description, plain text.
     * @param  list<PricingLevelInput>  $pricingLevels  The pricing levels of every session of it, in order, one or more (EVT-43).
     * @param  ?int  $lengthSeconds  The default length of a new class, in seconds; null for none.
     * @param  ?int  $seats  The default number of seats; null for none.
     * @param  list<array{fromAge: int, line: AgeLine}>  $ageLines  Its lines, each for the band that
     *                                                              starts at an age; a band left out reads alone.
     * @param  ProgramType  $type  Whether it is a class or an event, for good.
     * @param  ProgramAudience  $audience  Who every session of it is for.
     * @param  list<string>  $categoryIds  The public ids of its categories, none to eight.
     * @param  string  $rosterType  The key of the roster type its classes' instructors use, one that is declared.
     * @param  RosterScope  $rosterScope  Whom its instructors see.
     * @param  ?int  $pricingLevelChangeHoursBefore  Until how many hours before a session starts a person changes the pricing level of their own registration; null for the setting where a change is allowed (EVT-44).
     * @param  ?bool  $keepsMaterialsFee  Whether a person's cancel after the full-refund deadline keeps the materials fee (EVT-7); null for the setting sessionKeepsMaterialsFee.
     * @param  StatedTerms  $terms  The terms for registering and canceling a new session of it starts with, each null for the setting (EVT-1, EVT-7).
     * @param  ?bool  $reviewsAsked  Whether its classes ask their attendees for a review (EVT-47); null for the setting reviewsAsked.
     * @param  bool  $pricingLevelChangeAllowed  Whether a person changes the pricing level of their own registration at all; false with no hours (EVT-44).
     * @param  bool  $agreementsAsked  Whether its sessions ask the agreements required for classes and events and those of their place; a class always asks them.
     * @param  SessionRegistration  $registration  How a person comes to every session of it (EVT-28).
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $pricingLevels,
        public ?int $lengthSeconds,
        public ?int $seats,
        public array $ageLines,
        public ProgramType $type,
        public ProgramAudience $audience = ProgramAudience::Everyone,
        public array $categoryIds = [],
        public string $rosterType = RosterTypes::STANDARD,
        public RosterScope $rosterScope = RosterScope::Registered,
        public ?int $pricingLevelChangeHoursBefore = null,
        public ?bool $keepsMaterialsFee = null,
        public StatedTerms $terms = new StatedTerms,
        public ?bool $reviewsAsked = null,
        public bool $pricingLevelChangeAllowed = true,
        public bool $agreementsAsked = true,
        public SessionRegistration $registration = SessionRegistration::Here,
    ) {}
}
