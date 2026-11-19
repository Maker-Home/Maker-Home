<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventType;

/**
 * What the calendar is asked for (docs/design.md EVT-2, EVT-28, EVT-29): a span of days where the
 * organization is, and the filters, each optional (EVT-11 for who teaches, EVT-18 for a class that needs
 * a teacher).
 */
final readonly class CalendarFilter
{
    /**
     * @param  string  $from  The span's first day, `Y-m-d`.
     * @param  string  $until  Its last day, `Y-m-d`, not before the first.
     * @param  ?string  $categoryId  Only events that name this category; null for any.
     * @param  ?EventType  $type  Only events of this type; null for both.
     * @param  ?string  $courseId  Only classes of this course; null for any.
     * @param  ?bool  $free  Only events that are free, or only those that are not; null for both.
     * @param  ?EventRegistration  $registration  Only events a person comes to this way; null for any.
     * @param  bool  $comingOnly  Only events not over: with a meeting that ends after now.
     * @param  bool  $mine  Only events the caller holds a registration for that is not canceled: none for a caller nobody signed in.
     * @param  ?string  $instructorId  Only events the person with this public id teaches; null for any.
     * @param  ?bool  $needsTeacher  Only the classes that need a teacher, or only the events that do not; null for both (EVT-18).
     */
    public function __construct(
        public string $from,
        public string $until,
        public ?string $categoryId = null,
        public ?EventType $type = null,
        public ?string $courseId = null,
        public ?bool $free = null,
        public ?EventRegistration $registration = null,
        public bool $comingOnly = false,
        public bool $mine = false,
        public ?string $instructorId = null,
        public ?bool $needsTeacher = null,
    ) {}
}
