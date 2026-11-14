<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * One word of the calendar's filter, as a chip above the list sets it in the address (`?show=classes,free`).
 * A chip is a link that adds or drops its word, so the calendar is filtered with no form and no script.
 * An event is shown when it matches every word set; none set is everything.
 */
enum CalendarShow: string
{
    /** Events that teach a course. */
    case Classes = 'classes';

    /** Events that cost nothing. */
    case Free = 'free';

    /** The events the signed-in member is registered for. */
    case Mine = 'mine';

    /**
     * What the chip says.
     */
    public function label(): string
    {
        return match ($this) {
            self::Classes => 'Classes',
            self::Free => 'Free',
            self::Mine => 'Mine',
        };
    }

    /**
     * Whether the chip is offered only to a signed-in member.
     */
    public function forMembersOnly(): bool
    {
        return $this === self::Mine;
    }
}
