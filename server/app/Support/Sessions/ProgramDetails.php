<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionRegistration;

/**
 * What the events part knows of a program, what is taught (docs/design.md EVT-1, R570): its name, its
 * description and its categories, its rules, how a person comes to its sessions, its pricing levels with their prices and the tax class each of
 * their lines is set apart in, the length of a class and its seats, which every session of it reads from here,
 * and what a session's registrations open, which a class takes when it is made. A value left out is null, and null is not zero: a session of a program with a
 * level with no member's price has none. A retired program stays on the sessions that name it and is offered to no new
 * session.
 */
final readonly class ProgramDetails
{
    /**
     * @param  int  $key  The program's row key, which never leaves the server.
     * @param  string  $id  The program's public id.
     * @param  string  $name  The program's name.
     * @param  string  $description  The program's description, as plain text.
     * @param  list<PricingLevelDetails>  $pricingLevels  The pricing levels of every session of it, those offered first in their order, then the retired; one offered at least (EVT-43).
     * @param  ?int  $lengthSeconds  The length of every session of it, in seconds, or null for none.
     * @param  ?int  $seats  The seats of every session of it, counting the people who attend and never an instructor, or null for no limit.
     * @param  WhoCanCome  $whoCanCome  Who can come to every session of it: who it is for and the line for each age band that has one (AGE-4, R570).
     * @param  list<int>  $categoryKeys  The row keys of its categories, in the order they were named.
     * @param  bool  $retired  Whether the program is retired.
     * @param  SessionAccess  $access  What a session's registrations open, a usual arrangement a class takes when it is made (EVT-34, R392).
     * @param  ProgramType  $type  Whether it is a class or an event.
     * @param  ?string  $rosterType  The key of the roster type it stores, declared or not; null for a program read while the migration that adds it is pending.
     * @param  ?int  $pricingLevelChangeHoursBefore  Until how many hours before a session starts a person changes the pricing level of their own registration, as the program states it; null for the setting where a change is allowed (EVT-44).
     * @param  bool  $keepsMaterialsFee  Whether a person's cancel of a session's registration after the full-refund deadline keeps the materials fee, in force: the program's own, or the setting sessionKeepsMaterialsFee's where it states none (EVT-7).
     * @param  StatedTerms  $terms  The terms for registering and canceling a new session of it starts with, each null for the setting (EVT-1, EVT-7).
     * @param  bool  $pricingLevelChangeAllowed  Whether a person changes the pricing level of their own registration to a session of it at all (EVT-44).
     * @param  bool  $agreementsAsked  Whether its sessions ask the agreements required for classes and events and those of their place; always for a class (EVT-1).
     * @param  SessionRegistration  $registration  How a person comes to every session of it, which each session answers as its own (EVT-28).
     * @param  bool  $reviewsAsked  Whether its sessions ask the people checked in for a review once attendance is handed in, in force: the program's own, or the setting reviewsAsked's where it states none; never for an event (EVT-47).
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
        public array $categoryKeys,
        public bool $retired,
        public SessionAccess $access,
        public ProgramType $type,
        public ?string $rosterType = null,
        public ?int $pricingLevelChangeHoursBefore = null,
        public bool $keepsMaterialsFee = false,
        public StatedTerms $terms = new StatedTerms,
        public bool $pricingLevelChangeAllowed = true,
        public bool $agreementsAsked = true,
        public SessionRegistration $registration = SessionRegistration::Here,
        public bool $reviewsAsked = false,
    ) {}

    /**
     * Whether it is a class, which alone has instructors, a pay arrangement, certifications and reviews.
     */
    public function isClass(): bool
    {
        return $this->type === ProgramType::ClassProgram;
    }
}
