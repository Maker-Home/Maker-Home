<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Events\EventAskKind;

/**
 * One thing an event asks of a person who comes, in the server's words (docs/design.md EVT-12, AGR-4,
 * AGE-4). It is stated here and checked at registration.
 */
final readonly class CalendarAsk
{
    /**
     * @param  EventAskKind  $kind  What kind of thing.
     * @param  string  $words  What it asks, as a person reads it.
     */
    public function __construct(
        public EventAskKind $kind,
        public string $words,
    ) {}
}
