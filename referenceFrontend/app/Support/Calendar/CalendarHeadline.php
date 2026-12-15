<?php

declare(strict_types=1);

namespace App\Support\Calendar;

use App\ApiClient\Organization;

/**
 * The headline block over the calendar (<x-hero>) on the visitor's home and `/sessions`: the organization's
 * own headline and the line under it, as readOrganization answers them (docs/design.md OPS-9). Where the
 * headline is empty the organization's name stands in its place, and where the line is empty a sentence
 * of the system's own, true of any install. No sentence about the organization is written here.
 */
final readonly class CalendarHeadline
{
    /** The small line over the headline. */
    public const string EYEBROW = 'Classes and events';

    /** The line under the headline where the organization has written none. */
    public const string NO_LINE = 'Classes and events, and the way in for members.';

    /**
     * @param  string  $headline  The headline.
     * @param  string  $line  The line under it.
     */
    public function __construct(
        public string $headline,
        public string $line,
    ) {}

    /**
     * The block for the organization as the API answered it.
     *
     * @param  ?Organization  $organization  What readOrganization answered; null where it could not be read.
     * @param  string  $name  The organization's name, or the system's where the API does not say.
     */
    public static function of(?Organization $organization, string $name): self
    {
        $headline = trim($organization->headline ?? '');
        $line = trim($organization->introduction ?? '');

        return new self($headline !== '' ? $headline : $name, $line !== '' ? $line : self::NO_LINE);
    }
}
