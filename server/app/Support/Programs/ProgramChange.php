<?php

declare(strict_types=1);

namespace App\Support\Programs;

use App\Enums\Programs\RosterScope;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionRegistration;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\StatedTerms;

/**
 * A change of a program (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): only what was sent changes. A default
 * sent as null is taken away, so each default carries whether it was sent beside its value, and a default
 * not sent is kept as it is.
 */
final readonly class ProgramChange
{
    /**
     * @param  ?string  $name  The new name; null where none was sent.
     * @param  ?string  $description  The new description; null where none was sent.
     * @param  ?list<PricingLevelInput>  $pricingLevels  The pricing levels of every session of it from now, whole; null where they were not sent (EVT-43).
     * @param  bool  $lengthSecondsSent  Whether the length was sent.
     * @param  ?int  $lengthSeconds  The length sent, in seconds; null for no default.
     * @param  bool  $seatsSent  Whether the seats were sent.
     * @param  ?int  $seats  The seats sent; null for no default.
     * @param  ?list<array{fromAge: int, line: AgeLine}>  $ageLines  The lines that replace the program's
     *                                                               whole; null where none were sent.
     * @param  ?ProgramAudience  $audience  Who every session of it is for, sent with the lines as who can come; null where it was not sent.
     * @param  ?list<string>  $categoryIds  The public ids of the categories that replace its own; null where none were sent.
     * @param  ?string  $rosterType  The key of the roster type its classes' instructors use from now; null where it was not sent.
     * @param  ?RosterScope  $rosterScope  Whom its instructors see from now; null where it was not sent.
     * @param  bool  $pricingLevelChangeHoursBeforeSent  Whether until when a person changes their pricing level was sent.
     * @param  ?int  $pricingLevelChangeHoursBefore  Until how many hours before a session starts a person changes the pricing level of their own registration; null for the setting where a change is allowed (EVT-44).
     * @param  bool  $keepsMaterialsFeeSent  Whether keeping the materials fee was sent, as a yes, a no or null.
     * @param  ?bool  $keepsMaterialsFee  Whether a person's cancel after the full-refund deadline keeps the materials fee from now (EVT-7); null for the setting sessionKeepsMaterialsFee where it was sent.
     * @param  ?bool  $reviewsAsked  Whether its classes ask their attendees for a review from now (EVT-47); null for the setting reviewsAsked where it was sent.
     * @param  StatedTerms  $terms  The terms a new session of it starts with, those sent, each null for the setting (EVT-1, EVT-7).
     * @param  ?bool  $pricingLevelChangeAllowed  Whether a person changes the pricing level of their own registration at all from now (EVT-44); null where it was not sent.
     * @param  bool  $reviewsAskedSent  Whether asking for reviews was sent, as a yes, a no or null.
     * @param  ?bool  $agreementsAsked  Whether its sessions ask the agreements from now; null where it was not sent.
     * @param  ?SessionRegistration  $registration  How a person comes to every session of it from now (EVT-28); null where it was not sent.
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
        public ?ProgramAudience $audience = null,
        public ?array $categoryIds = null,
        public ?string $rosterType = null,
        public ?RosterScope $rosterScope = null,
        public bool $pricingLevelChangeHoursBeforeSent = false,
        public ?int $pricingLevelChangeHoursBefore = null,
        public bool $keepsMaterialsFeeSent = false,
        public ?bool $keepsMaterialsFee = null,
        public ?bool $reviewsAsked = null,
        public StatedTerms $terms = new StatedTerms(sent: []),
        public ?bool $pricingLevelChangeAllowed = null,
        public bool $reviewsAskedSent = false,
        public ?bool $agreementsAsked = null,
        public ?SessionRegistration $registration = null,
    ) {}
}
