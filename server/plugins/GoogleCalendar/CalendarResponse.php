<?php

declare(strict_types=1);

namespace Plugins\GoogleCalendar;

/**
 * One answer of the Google Calendar API, as the plugin reads it: its status, its body when that is JSON,
 * and the reason Google names for an error, only where it is of a name's form. Nothing else of an error's
 * body is read, so nothing else of it can reach a refusal, a fault or the log.
 */
final readonly class CalendarResponse
{
    /**
     * @param  int  $status  The HTTP status.
     * @param  array<array-key, mixed>  $body  The body; empty for an error, and for an answer with no body.
     * @param  ?string  $reason  The reason of `error.errors[0].reason`, of a name's form; null where there is none.
     */
    public function __construct(
        public int $status,
        public array $body,
        public ?string $reason,
    ) {}

    /**
     * Whether Google did what was asked.
     */
    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
