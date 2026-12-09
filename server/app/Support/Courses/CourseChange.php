<?php

declare(strict_types=1);

namespace App\Support\Courses;

use App\Enums\Courses\RosterScope;
use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventAudience;
use App\Support\EventGround\StatedTerms;
use App\Support\Events\PricingLevelInput;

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
     * @param  ?list<PricingLevelInput>  $pricingLevels  The pricing levels of every class of it from now, whole; null where they were not sent (EVT-43).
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
     * @param  bool  $pricingLevelChangeHoursBeforeSent  Whether until when a person changes their pricing level was sent.
     * @param  ?int  $pricingLevelChangeHoursBefore  Until how many hours before a class's first meeting a person changes the pricing level of their own registration; null where a person may not (EVT-44).
     * @param  bool  $keepsMaterialsFeeSent  Whether keeping the materials fee was sent.
     * @param  bool  $keepsMaterialsFee  Whether a person's cancel after that time keeps the materials fee (EVT-7).
     * @param  ?bool  $classReviewsAsked  Whether its classes ask their attendees for a review from now (EVT-47); null where it was not sent.
     * @param  StatedTerms  $terms  The terms a new class of it starts with, those sent, each null for the setting (EVT-1, EVT-7).
     */
    public function __construct(
        public ?string $name,
        public ?string $description,
        public ?array $pricingLevels,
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
        public bool $pricingLevelChangeHoursBeforeSent = false,
        public ?int $pricingLevelChangeHoursBefore = null,
        public bool $keepsMaterialsFeeSent = false,
        public bool $keepsMaterialsFee = false,
        public ?bool $classReviewsAsked = null,
        public StatedTerms $terms = new StatedTerms(sent: []),
    ) {}
}
