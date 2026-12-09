<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Support\Events\PricingLevelFacts;

/**
 * What the events part knows of a course, what is taught (docs/design.md EVT-1, R570): its name, its
 * description and its categories, its rules, its pricing levels with their prices and the tax class each of
 * their lines is set apart in, the length of a meeting and its seats, which every class of it reads from here,
 * and what a class's registrations open, which a class takes when it is made. A value left out is null, and null is not zero: a class of a course with a
 * level with no member's price has none. A retired course stays on the events that name it and is offered to no new
 * event.
 */
final readonly class CourseFacts
{
    /**
     * @param  int  $key  The course's row key, which never leaves the server.
     * @param  string  $id  The course's public id.
     * @param  string  $name  The course's name.
     * @param  string  $description  The course's description, as plain text.
     * @param  list<PricingLevelFacts>  $pricingLevels  The pricing levels of every class of it, those offered first in their order, then the retired; one offered at least (EVT-43).
     * @param  ?int  $lengthSeconds  The length of a meeting of every class of it, in seconds, or null for none.
     * @param  ?int  $seats  The seats of every class of it, counting the people who attend and never an instructor, or null for no limit.
     * @param  WhoCanCome  $whoCanCome  Who can come to every class of it: who it is for and the line for each age band that has one (AGE-4, R570).
     * @param  bool  $agreementsAsked  Whether every class of it asks the agreements the place it is held in requires (the course's own documents are asked either way).
     * @param  list<int>  $categoryKeys  The row keys of its categories, in the order they were named.
     * @param  bool  $retired  Whether the course is retired.
     * @param  EventAccess  $access  What a class's registrations open, a usual arrangement a class takes when it is made (EVT-34, R392).
     * @param  ?string  $rosterType  The key of the roster type it stores, declared or not; null for a course read while the migration that adds it is pending.
     * @param  ?int  $pricingLevelChangeHoursBefore  Until how many hours before a class's first meeting a person changes the pricing level of their own registration; null where a person may not (EVT-44).
     * @param  bool  $keepsMaterialsFee  Whether a person's cancel of a class's registration after the time for changing the pricing level keeps the materials fee (EVT-7).
     * @param  StatedTerms  $terms  The terms for registering and canceling a new class of it starts with, each null for the setting (EVT-1, EVT-7).
     */
    public function __construct(
        public int $key,
        public string $id,
        public string $name,
        public string $description,
        public array $pricingLevels,
        public ?int $lengthSeconds,
        public ?int $seats,
        public WhoCanCome $whoCanCome,
        public bool $agreementsAsked,
        public array $categoryKeys,
        public bool $retired,
        public EventAccess $access,
        public ?string $rosterType = null,
        public ?int $pricingLevelChangeHoursBefore = null,
        public bool $keepsMaterialsFee = false,
        public StatedTerms $terms = new StatedTerms,
    ) {}
}
