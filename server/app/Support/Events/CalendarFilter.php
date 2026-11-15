<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventKind;
use App\Enums\Events\EventRegistration;

/**
 * What the calendar is asked for (docs/design.md EVT-2, EVT-28, EVT-29): a span of days where the
 * organization is, and the filters, each optional.
 */
final readonly class CalendarFilter
{
    /**
     * @param  string  $from  The span's first day, `Y-m-d`.
     * @param  string  $until  Its last day, `Y-m-d`, not before the first.
     * @param  ?string  $categoryId  Only events that name this category; null for any.
     * @param  ?EventKind  $kind  Only events of this kind; null for both.
     * @param  ?string  $courseId  Only classes of this course; null for any.
     * @param  ?bool  $free  Only events that are free, or only those that are not; null for both.
     * @param  ?EventRegistration  $registration  Only events a person comes to this way; null for any.
     * @param  bool  $comingOnly  Only events not over: with a meeting that ends after now.
     * @param  bool  $mine  Only events the caller holds a registration for that is not canceled: none for a caller nobody signed in.
     */
    public function __construct(
        public string $from,
        public string $until,
        public ?string $categoryId = null,
        public ?EventKind $kind = null,
        public ?string $courseId = null,
        public ?bool $free = null,
        public ?EventRegistration $registration = null,
        public bool $comingOnly = false,
        public bool $mine = false,
    ) {}
}
