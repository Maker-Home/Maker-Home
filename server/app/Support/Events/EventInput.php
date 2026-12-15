<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\WaitlistMode;

/**
 * What a caller sent of an event's facts (docs/design.md EVT-1, EVT-5, EVT-12, EVT-28, EVT-29), to make
 * one or to change one: each fact with whether it was sent at all, since a fact left out is filled from a
 * previous event where one is made, and left as it is where one is changed. A null that was
 * sent means none: no course, no seat limit.
 */
final readonly class EventInput
{
    /** The facts that can be sent, by the API's names. */
    public const array FIELDS = ['title', 'description', 'categoryIds', 'courseId', 'whoCanCome', 'private', 'note', 'registration', 'seats', 'pricingLevels', 'agreementsAsked', 'cancelHoursBefore', 'cancellationFeePercent', 'registrationClosesHoursBefore', 'guestLimit', 'waitlistMode', 'pricingLevelChangeHoursBefore', 'pricingLevelChangeAllowed', 'itemIds', 'keepsMaterialsFee'];

    /** The facts of a general event's own, which a class reads from its course and is never sent. */
    public const array COURSE_DETAILS = ['title', 'description', 'categoryIds', 'whoCanCome', 'agreementsAsked', 'seats', 'pricingLevels', 'pricingLevelChangeHoursBefore', 'pricingLevelChangeAllowed', 'itemIds', 'keepsMaterialsFee'];

    /**
     * @param  list<string>  $sent  The facts sent, each one of {@see FIELDS}.
     * @param  ?string  $title  What it is called, one line.
     * @param  ?string  $description  Plain text.
     * @param  ?list<string>  $categoryIds  The public ids of its categories, one to eight.
     * @param  ?string  $courseId  The public id of the course it teaches; null for none.
     * @param  ?EventAudience  $audience  Who it is for, sent in who can come.
     * @param  ?EventRegistration  $registration  How a person comes.
     * @param  ?int  $seats  How many people may attend; null for no limit.
     * @param  ?list<PricingLevelInput>  $pricingLevels  Its pricing levels, whole, one or more (EVT-43).
     * @param  ?bool  $agreementsAsked  Whether a general event asks the agreements required for classes and events and those the place it is held in requires; a class is never sent it.
     * @param  ?list<array{fromAge: int, line: AgeLine}>  $ageLines  A line for each band named, sent in who can come.
     * @param  ?bool  $private  Whether it is a private use of an area.
     * @param  ?string  $note  A word for this one event; null, sent, for none.
     * @param  ?int  $guestLimit  How many guests one registration may bring, 0 to 8.
     * @param  ?WaitlistMode  $waitlistMode  How its waiting list works; null, sent, for the organization's default.
     * @param  ?int  $cancelHoursBefore  The hours before its first meeting until which a cancel gives back everything; null, sent, for the setting.
     * @param  ?int  $cancellationFeePercent  The cancellation fee after that, in whole percent of what was paid; null, sent, for the setting.
     * @param  ?int  $registrationClosesHoursBefore  The hours before its first meeting at which registration closes; null, sent, for the setting.
     * @param  ?int  $pricingLevelChangeHoursBefore  Until how many hours before its first meeting a person changes the pricing level of their own registration; null, sent, for the setting (EVT-44).
     * @param  ?list<string>  $itemIds  The public ids of the Store items it lists, whole, in order (EVT-45).
     * @param  ?bool  $keepsMaterialsFee  Whether a person's cancel after the full-refund deadline keeps the materials fee (EVT-7).
     * @param  ?bool  $pricingLevelChangeAllowed  Whether a person changes the pricing level of their own registration at all; null where it was not sent (EVT-44).
     *
     * @throws \InvalidArgumentException When a fact named as sent is not one of {@see FIELDS}.
     */
    public function __construct(
        public array $sent,
        public ?string $title = null,
        public ?string $description = null,
        public ?array $categoryIds = null,
        public ?string $courseId = null,
        public ?EventAudience $audience = null,
        public ?EventRegistration $registration = null,
        public ?int $seats = null,
        public ?array $pricingLevels = null,
        public ?bool $agreementsAsked = null,
        public ?array $ageLines = null,
        public ?int $cancelHoursBefore = null,
        public ?int $cancellationFeePercent = null,
        public ?int $registrationClosesHoursBefore = null,
        public ?bool $private = null,
        public ?string $note = null,
        public ?int $guestLimit = null,
        public ?WaitlistMode $waitlistMode = null,
        public ?int $pricingLevelChangeHoursBefore = null,
        public ?array $itemIds = null,
        public ?bool $keepsMaterialsFee = null,
        public ?bool $pricingLevelChangeAllowed = null,
    ) {
        if (array_diff($sent, self::FIELDS) !== []) {
            throw new \InvalidArgumentException('Only the facts of an event are sent.');
        }
    }

    /**
     * The facts sent that a class reads from its course.
     *
     * @return list<string>
     */
    public function getCourseDetailsSent(): array
    {
        return array_values(array_intersect(self::COURSE_DETAILS, $this->sent));
    }

    /**
     * Whether no fact was sent at all, as for a change of what an event's registrations open alone.
     */
    public function hasNoDetail(): bool
    {
        return $this->sent === [];
    }

    /**
     * Whether a fact was sent.
     *
     * @param  string  $field  One of {@see FIELDS}.
     */
    public function has(string $field): bool
    {
        return in_array($field, $this->sent, true);
    }
}
