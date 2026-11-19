<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * The way to step from a record to its neighbors in the list it was opened from, as the stepping part
 * draws it (docs/design.md ADM-1, <x-stepping>): the way back to the list, the address as it stands; the
 * record before and after, each with its link and its name, or none at either end; the place, as "12 of
 * 143", where the list answers one; and whether the record is still in the list. A record's page opened
 * any other way has the way back alone ({@see self::backAlone()}), to the list with nothing set.
 */
final readonly class Steps
{
    /**
     * @param  string  $back  The list's address, its page included.
     * @param  ?string  $previous  The link to the record before; null at the start.
     * @param  ?string  $previousName  Its name, as the list shows it.
     * @param  ?string  $next  The link to the record after; null at the end.
     * @param  ?string  $nextName  Its name, as the list shows it.
     * @param  ?string  $place  Where the record stands, as "12 of 143"; null where the list answers no place.
     * @param  bool  $inList  Whether the record is still in the list.
     * @param  bool  $fromList  Whether the page was opened from the list, which draws Previous, the place and Next.
     */
    public function __construct(
        public string $back,
        public ?string $previous,
        public ?string $previousName,
        public ?string $next,
        public ?string $nextName,
        public ?string $place,
        public bool $inList,
        public bool $fromList = true,
    ) {}

    /**
     * The way back alone, for a record's page that was not opened from its list.
     *
     * @param  string  $back  The list's address with nothing set.
     */
    public static function backAlone(string $back): self
    {
        return new self($back, null, null, null, null, null, true, false);
    }
}
